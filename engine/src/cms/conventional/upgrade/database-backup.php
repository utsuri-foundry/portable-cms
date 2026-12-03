<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Upgrade;

use PDO;
use Utsuri\PortableCms\Conventional\Database\TablePrefix;
use Utsuri\PortableCms\Conventional\HostIo;

/**
 * Exact PHP-only backup of one installation's CMS table set, including binary
 * credentials. Tables and schemas are recorded under their canonical names, so a
 * backup restores into any table prefix; other table sets in the database are ignored.
 *
 * Capture and restore work in primary-key pages with a checkpoint after each, so a library at
 * the 0.16.0 export tier is backed up and restored by repeating the same bounded invocation.
 * The fingerprint is unchanged from the first format: one SHA-256 over every canonical schema
 * and every encoded row in key order, which are also the bytes of the backup files.
 */
final readonly class DatabaseBackup
{
    /**
     * Rows and encoded bytes of one table set: the export tier (10,000 records, 110,000 revisions
     * once an upgrade adds one to each record, 100,000 relationship projections, 20,000 media and
     * 80,000 derivatives) with its jobs, audit history, sequence and slug rows, with room to spare.
     */
    public const MAX_ROWS = 2_000_000;
    public const MAX_BYTES = 3_221_225_472;
    private const MAX_ROW_BYTES = 8_388_608;
    private const PAGE_ROWS = 512;
    private const INSERT_ROWS = 256;
    private const INSERT_BYTES = 1_048_576;
    private const INSERT_VALUES = 16_384;
    /** Request/session diagnostics and live previews; the durable fingerprint leaves them out. */
    private const DIAGNOSTIC_TABLES = ['cms_sessions', 'cms_login_throttles', 'cms_audit_events', 'cms_live_previews', 'cms_preview_share_files', 'cms_preview_follow_files', 'cms_editor_preview_files'];

    private TablePrefix $prefix;

    public function __construct(private PDO $pdo)
    {
        $this->prefix = TablePrefix::of($pdo);
        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
    }

    public function identity(): string
    {
        $identity = $this->pdo->query('SELECT @@hostname AS host, @@port AS port, DATABASE() AS db')->fetch(PDO::FETCH_ASSOC);
        if (!$this->prefix->isCanonical() && is_array($identity)) {
            $identity['tablePrefix'] = $this->prefix->value;
        }
        return UpgradeFiles::digest($identity);
    }

    /** @return array<string, string> Canonical table schemas, with changing auto-increment counters excluded. */
    public function schemas(): array
    {
        $rows = [];
        foreach ($this->pdo->query('SELECT TABLE_NAME, TABLE_TYPE, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $canonical = $this->prefix->canonicalName((string) $row['TABLE_NAME']);
            if ($canonical !== null) {
                $rows[$canonical] = $row;
            }
        }
        if (count($rows) > 128 || (int) $this->pdo->query('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()')->fetchColumn() !== 0
            || (int) $this->pdo->query('SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()')->fetchColumn() !== 0
            || (int) $this->pdo->query('SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE()')->fetchColumn() !== 0) {
            throw new UpgradeFailure('unsupported_database_objects');
        }
        $schemas = [];
        foreach ($rows as $name => $row) {
            if ($row['TABLE_TYPE'] !== 'BASE TABLE' || $row['ENGINE'] !== 'InnoDB' || preg_match('/\Acms_[a-z0-9_]+\z/', $name) !== 1) {
                throw new UpgradeFailure('upgrade_requires_dedicated_innodb_database');
            }
            $create = $this->pdo->query('SHOW CREATE TABLE ' . self::identifier($name))->fetch(PDO::FETCH_NUM);
            $schemas[$name] = preg_replace('/ AUTO_INCREMENT=[0-9]+/', '', $this->prefix->canonicalSchema((string) $create[1])) ?? throw new UpgradeFailure('database_schema_invalid');
        }
        return $schemas;
    }

    /** @return array{database: int, tableSet: int} Stored bytes of the whole database and of this table set. */
    public function bytes(): array
    {
        $database = 0;
        $tableSet = 0;
        foreach ($this->pdo->query('SELECT TABLE_NAME, DATA_LENGTH + INDEX_LENGTH AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $database += (int) $row['bytes'];
            if ($this->prefix->canonicalName((string) $row['TABLE_NAME']) !== null) {
                $tableSet += (int) $row['bytes'];
            }
        }
        return ['database' => $database, 'tableSet' => $tableSet];
    }

    /** Removes every table of this table set; other table sets in the database are untouched. */
    public function drop(): void
    {
        $tables = array_keys($this->schemas());
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($tables as $table) {
                $this->pdo->exec('DROP TABLE ' . self::identifier($table));
            }
        } finally {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /** @param list<string>|null $only */
    public function fingerprint(?array $only = null): string
    {
        $context = hash_init('sha256');
        $total = 0;
        $count = 0;
        foreach ($this->schemas() as $table => $schema) {
            if ($only !== null && !in_array($table, $only, true)) {
                continue;
            }
            hash_update($context, $table . "\0" . $schema . "\n");
            $this->rows($table, null, null, static function (string $line) use ($context, &$total, &$count): void {
                self::limit($line, $total, $count);
                hash_update($context, $line);
            });
        }
        return hash_final($context);
    }

    /** Excludes request/session diagnostics and live previews; includes accounts, revisions, media, jobs and publication. */
    public function durableFingerprint(): string
    {
        return $this->fingerprint(array_values(array_diff(array_keys($this->schemas()), self::DIAGNOSTIC_TABLES)));
    }

    /**
     * One bounded step of the backup: canonical schemas first, then rows in primary-key pages with
     * a checkpoint after each. Returns true once `database.json` is written. Pages read in separate
     * invocations come from separate moments, so the caller compares the completed backup with the
     * live tables (see {@see fingerprint()}) before relying on it as one state.
     */
    public function capture(string $directory, ?UpgradeBudget $budget = null): bool
    {
        $budget ??= UpgradeBudget::unlimited();
        $progressPath = $directory . '/capture.json';
        if (is_file($directory . '/database.json') && !is_file($progressPath)) {
            return true;
        }
        if (!is_dir($directory)) {
            if (file_exists($directory) || is_link($directory)) {
                throw new UpgradeFailure('backup_destination_exists');
            }
            HostIo::required(fn() => mkdir($directory, 0700, true));
        }
        if (!is_file($progressPath)) {
            $schemas = $this->schemas();
            foreach ($schemas as $table => $sql) {
                foreach (['.sql' => $sql, '.jsonl' => ''] as $extension => $bytes) {
                    $path = UpgradeFiles::path($directory, $table . $extension);
                    if (is_file($path)) {
                        HostIo::required(fn() => unlink($path));
                    }
                    HostIo::createPrivateFile($path, $bytes);
                }
            }
            UpgradeFiles::writeJson($progressPath, ['formatVersion' => 1, 'identity' => $this->identity(), 'schemaSha256' => UpgradeFiles::digest($schemas),
                'tables' => array_keys($schemas), 'table' => 0, 'after' => null, 'fileBytes' => 0, 'rows' => 0, 'bytes' => 0]);
        }
        $progress = UpgradeFiles::json($progressPath);
        $tables = $progress['tables'] ?? null;
        if (!is_array($tables) || $tables === [] || count($tables) > 128 || ($progress['identity'] ?? null) !== $this->identity()) {
            throw new UpgradeFailure('database_backup_invalid');
        }
        if (($progress['schemaSha256'] ?? null) !== UpgradeFiles::digest($this->schemas())) {
            throw new UpgradeFailure('backup_source_changed_create_new_backup');
        }
        while ($progress['table'] < count($tables)) {
            $progress = $this->capturePage($directory, (string) $tables[$progress['table']], $progress);
            UpgradeFiles::writeJson($progressPath, $progress);
            if ($budget->exhausted() && $progress['table'] < count($tables)) {
                return false;
            }
        }
        [$fingerprint, $durable] = self::fileFingerprints($directory, $tables);
        UpgradeFiles::writeJson($directory . '/database.json', ['formatVersion' => 1, 'identity' => $progress['identity'], 'fingerprint' => $fingerprint, 'durableFingerprint' => $durable,
            'schemaSha256' => $progress['schemaSha256'], 'tables' => $tables, 'rows' => $progress['rows'], 'bytes' => $progress['bytes']]);
        HostIo::required(fn() => unlink($progressPath));
        return true;
    }

    /**
     * Restores only to an explicitly owned empty table set, or replaces a journaled in-place or
     * rollback destination. The checkpoint marks the point where the schema is rebuilt but empty.
     * Rows are inserted in committed batches; with a progress path each batch is recorded there and
     * an interrupted or budget-limited restore continues from it. The table set matches the backup's
     * exact fingerprint before this returns true; until then it must not serve.
     * @param \Closure(string): void|null $checkpoint
     */
    public function restore(string $directory, bool $replace = false, ?\Closure $checkpoint = null, ?UpgradeBudget $budget = null, ?string $progressPath = null): bool
    {
        // Without a place to record progress, a restore always runs to completion.
        $budget = $progressPath === null ? UpgradeBudget::unlimited() : ($budget ?? UpgradeBudget::unlimited());
        $document = UpgradeFiles::json($directory . '/database.json');
        $tables = $document['tables'] ?? null;
        if (!is_array($tables) || count($tables) > 128 || $tables === [] || !is_string($document['fingerprint'] ?? null)) {
            throw new UpgradeFailure('database_backup_invalid');
        }
        foreach ($tables as $table) {
            if (!is_string($table)) {
                throw new UpgradeFailure('database_backup_invalid');
            }
            self::identifier($table);
        }
        $target = $this->identity();
        $progress = $progressPath !== null && is_file($progressPath) ? UpgradeFiles::json($progressPath) : null;
        if ($progress !== null && (($progress['fingerprint'] ?? null) !== $document['fingerprint'] || ($progress['identity'] ?? null) !== $target)) {
            $progress = null;
        }
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            if ($progress === null) {
                $existing = $this->schemas();
                if (!$replace && $existing !== []) {
                    throw new UpgradeFailure('standby_database_must_be_empty');
                }
                foreach (array_keys($existing) as $table) {
                    $this->pdo->exec('DROP TABLE ' . self::identifier($table));
                }
                foreach ($tables as $table) {
                    $sql = HostIo::attempt(fn() => file_get_contents(UpgradeFiles::path($directory, $table . '.sql')))->value;
                    if (!is_string($sql) || !str_starts_with($sql, 'CREATE TABLE `' . $table . '`')) {
                        throw new UpgradeFailure('database_backup_invalid');
                    }
                    $this->pdo->exec($sql);
                }
                $progress = ['formatVersion' => 1, 'fingerprint' => $document['fingerprint'], 'identity' => $target, 'table' => 0, 'offset' => 0, 'rows' => 0];
                $this->saveRestore($progressPath, $progress);
                if ($checkpoint !== null) {
                    $checkpoint('restore-schema');
                }
            }
            while ($progress['table'] < count($tables)) {
                $progress = $this->restoreTable($directory, $tables[$progress['table']], $progress, $progressPath, $budget);
                if ($budget->exhausted()) {
                    return false;
                }
            }
            // The full verification read starts with at least a quarter of an invocation left.
            if (!$budget->left(0.25)) {
                return false;
            }
            if ($this->fingerprint() !== $document['fingerprint']) {
                $this->saveRestore($progressPath, null);
                throw new UpgradeFailure('database_restore_verification_failed');
            }
            $this->saveRestore($progressPath, null);
            return true;
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        } finally {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /**
     * One page of a table's rows appended after the last checkpoint's key.
     * @param array<string, mixed> $progress
     * @return array<string, mixed>
     */
    private function capturePage(string $directory, string $table, array $progress): array
    {
        $stream = HostIo::attempt(fn() => fopen(UpgradeFiles::path($directory, $table . '.jsonl'), 'c+b'))->value;
        if (!is_resource($stream)) {
            throw new UpgradeFailure('database_backup_write_failed');
        }
        try {
            // Lines written after the last checkpoint are written again from the same key.
            HostIo::required(fn() => ftruncate($stream, (int) $progress['fileBytes']));
            HostIo::required(fn() => fseek($stream, 0, SEEK_END) === 0);
            $rows = (int) $progress['rows'];
            $bytes = (int) $progress['bytes'];
            $after = $progress['after'] === null ? null : array_map(static fn(string $value): string => (string) base64_decode($value, true), $progress['after']);
            $read = $this->rows($table, $after, self::PAGE_ROWS, static function (string $line) use ($stream, &$rows, &$bytes): void {
                self::limit($line, $bytes, $rows);
                if (HostIo::attempt(fn() => fwrite($stream, $line))->value !== strlen($line)) {
                    throw new UpgradeFailure('database_backup_write_failed');
                }
            });
            HostIo::required(fn() => fflush($stream));
            $progress = [...$progress, 'rows' => $rows, 'bytes' => $bytes, 'fileBytes' => (int) ftell($stream),
                'after' => $read['last'] === null ? $progress['after'] : array_map(base64_encode(...), $read['last'])];
            return $read['count'] < self::PAGE_ROWS ? [...$progress, 'table' => $progress['table'] + 1, 'after' => null, 'fileBytes' => 0] : $progress;
        } finally {
            HostIo::required(fn() => fclose($stream));
        }
    }

    /**
     * Inserts one table's remaining rows in committed multi-row batches until done or out of budget.
     * Rows already present beyond the checkpoint (a batch committed just before an interruption) are skipped.
     * @param array<string, mixed> $progress
     * @return array<string, mixed>
     */
    private function restoreTable(string $directory, string $table, array $progress, ?string $progressPath, UpgradeBudget $budget): array
    {
        $stream = HostIo::attempt(fn() => fopen(UpgradeFiles::path($directory, $table . '.jsonl'), 'rb'))->value;
        if (!is_resource($stream)) {
            throw new UpgradeFailure('database_backup_invalid');
        }
        try {
            HostIo::required(fn() => fseek($stream, (int) $progress['offset']) === 0);
            $present = (int) $this->pdo->query('SELECT COUNT(*) FROM ' . self::identifier($table))->fetchColumn();
            if ($present < (int) $progress['rows']) {
                throw new UpgradeFailure('database_restore_progress_invalid');
            }
            for ($skip = $present - (int) $progress['rows']; $skip > 0; --$skip) {
                if (fgets($stream, self::MAX_ROW_BYTES + 2) === false) {
                    throw new UpgradeFailure('database_restore_progress_invalid');
                }
            }
            $progress = [...$progress, 'rows' => $present, 'offset' => (int) ftell($stream)];
            while (($batch = $this->batch($stream)) !== null) {
                [$columns, $rows] = $batch;
                $tuple = '(' . implode(',', array_fill(0, count($columns), '?')) . ')';
                $statement = $this->pdo->prepare('INSERT INTO ' . self::identifier($table) . ' (' . implode(',', array_map(self::identifier(...), $columns)) . ') VALUES ' . implode(',', array_fill(0, count($rows), $tuple)));
                $index = 0;
                foreach ($rows as $values) {
                    foreach ($values as $value) {
                        $statement->bindValue(++$index, $value, $value === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                    }
                }
                $this->pdo->beginTransaction();
                $statement->execute();
                $this->pdo->commit();
                $progress = [...$progress, 'rows' => $progress['rows'] + count($rows), 'offset' => (int) ftell($stream)];
                $this->saveRestore($progressPath, $progress);
                if ($budget->exhausted()) {
                    return $progress;
                }
            }
        } finally {
            HostIo::required(fn() => fclose($stream));
        }
        $progress = [...$progress, 'table' => $progress['table'] + 1, 'offset' => 0, 'rows' => 0];
        $this->saveRestore($progressPath, $progress);
        return $progress;
    }

    /**
     * The next rows that share one column list, bounded in rows, bytes and bound values.
     * @param resource $stream
     * @return array{list<string>, list<list<string|null>>}|null
     */
    private function batch($stream): ?array
    {
        $rows = [];
        $columns = null;
        $bytes = 0;
        while (count($rows) < self::INSERT_ROWS && $bytes < self::INSERT_BYTES) {
            $position = (int) ftell($stream);
            $line = fgets($stream, self::MAX_ROW_BYTES + 2);
            if ($line === false) {
                break;
            }
            $row = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($row) || $row === [] || array_is_list($row)) {
                throw new UpgradeFailure('database_backup_invalid');
            }
            $names = array_keys($row);
            if ($columns !== null && ($names !== $columns || (count($rows) + 1) * count($names) > self::INSERT_VALUES)) {
                // A row that cannot join this statement starts the next one.
                HostIo::required(fn() => fseek($stream, $position) === 0);
                break;
            }
            $columns = array_map(strval(...), $names);
            $rows[] = array_map(static function ($value): ?string {
                if ($value === null) {
                    return null;
                }
                $decoded = is_string($value) ? base64_decode($value, true) : false;
                return is_string($decoded) ? $decoded : throw new UpgradeFailure('database_backup_invalid');
            }, array_values($row));
            $bytes += strlen($line);
        }
        return $columns === null ? null : [$columns, $rows];
    }

    /** @param array<string, mixed>|null $progress */
    private function saveRestore(?string $path, ?array $progress): void
    {
        if ($path === null) {
            return;
        }
        if ($progress !== null) {
            UpgradeFiles::writeJson($path, $progress);
        } elseif (is_file($path)) {
            HostIo::required(fn() => unlink($path));
        }
    }

    /**
     * The fingerprint and durable fingerprint of a completed backup, from its files alone.
     * @param list<mixed> $tables
     * @return array{string, string}
     */
    private static function fileFingerprints(string $directory, array $tables): array
    {
        $all = hash_init('sha256');
        $durable = hash_init('sha256');
        foreach ($tables as $table) {
            $contexts = in_array($table, self::DIAGNOSTIC_TABLES, true) ? [$all] : [$all, $durable];
            $schema = HostIo::attempt(fn() => file_get_contents(UpgradeFiles::path($directory, $table . '.sql')))->value;
            $stream = HostIo::attempt(fn() => fopen(UpgradeFiles::path($directory, $table . '.jsonl'), 'rb'))->value;
            if (!is_string($schema) || !is_resource($stream)) {
                throw new UpgradeFailure('database_backup_invalid');
            }
            try {
                foreach ($contexts as $context) {
                    hash_update($context, $table . "\0" . $schema . "\n");
                }
                while (!feof($stream)) {
                    $chunk = (string) fread($stream, 1_048_576);
                    foreach ($contexts as $context) {
                        hash_update($context, $chunk);
                    }
                }
            } finally {
                HostIo::required(fn() => fclose($stream));
            }
        }
        return [hash_final($all), hash_final($durable)];
    }

    private static function identifier(string $value): string
    {
        if (preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]{0,159}\z/', $value) !== 1) {
            throw new UpgradeFailure('sql_identifier_invalid');
        }
        return '`' . $value . '`';
    }

    /**
     * Streams a table's rows in primary-key order: all of them, or one page after a key.
     * @param list<string>|null $after Raw primary-key values of the last row already read.
     * @param \Closure(string): void $consume
     * @return array{count: int, last: list<string>|null}
     */
    private function rows(string $table, ?array $after, ?int $page, \Closure $consume): array
    {
        $keys = $this->pdo->query('SHOW KEYS FROM ' . self::identifier($table) . " WHERE Key_name = 'PRIMARY'")->fetchAll(PDO::FETCH_ASSOC);
        if ($keys === []) {
            throw new UpgradeFailure('database_primary_key_required');
        }
        usort($keys, static fn(array $a, array $b): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);
        $keyColumns = array_map(static fn(array $key): string => (string) $key['Column_name'], $keys);
        $order = implode(',', array_map(self::identifier(...), $keyColumns));
        // Generated columns are recomputed by SQL; inserting their captured values is invalid.
        $columns = $this->pdo->query('SHOW COLUMNS FROM ' . self::identifier($table))->fetchAll(PDO::FETCH_ASSOC);
        $stored = array_filter($columns, static fn(array $column): bool => !str_contains((string) $column['Extra'], 'GENERATED'));
        $projection = implode(',', array_map(static fn(array $column): string => self::identifier((string) $column['Field']), $stored));
        [$where, $parameters] = $after === null ? ['', []] : self::seek($keyColumns, $after);
        $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $statement = null;
        $count = 0;
        $last = null;
        try {
            $statement = $this->pdo->prepare('SELECT ' . $projection . ' FROM ' . self::identifier($table) . $where . ' ORDER BY ' . $order . ' LIMIT ' . ($page ?? self::MAX_ROWS + 1));
            $statement->execute($parameters);
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                ++$count;
                $values = array_map(static fn($value): ?string => $value === null ? null : base64_encode((string) $value), $row);
                $consume(json_encode($values, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
                if ($page !== null) {
                    $last = array_map(static fn(string $column): string => (string) $row[$column], $keyColumns);
                }
            }
        } finally {
            $statement?->closeCursor();
            $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
        return ['count' => $count, 'last' => $last];
    }

    /**
     * A range on the primary key after the given values that MariaDB seeks in its index:
     * `a > ? OR (a = ? AND (b > ? OR (b = ? AND c > ?)))`, not a row-constructor comparison.
     * @param list<string> $columns
     * @param list<string> $after
     * @return array{string, list<string>}
     */
    private static function seek(array $columns, array $after): array
    {
        if (count($columns) !== count($after)) {
            throw new UpgradeFailure('database_backup_invalid');
        }
        $condition = '';
        $parameters = [];
        foreach (array_reverse(array_keys($columns)) as $index) {
            $column = self::identifier($columns[$index]);
            if ($condition === '') {
                $condition = $column . ' > ?';
                $parameters = [$after[$index]];
                continue;
            }
            $condition = $column . ' > ? OR (' . $column . ' = ? AND (' . $condition . '))';
            $parameters = [$after[$index], $after[$index], ...$parameters];
        }
        return [' WHERE ' . $condition, $parameters];
    }

    private static function limit(string $line, int &$bytes, int &$rows): void
    {
        if (strlen($line) > self::MAX_ROW_BYTES || ($bytes += strlen($line)) > self::MAX_BYTES || ++$rows > self::MAX_ROWS) {
            throw new UpgradeFailure('database_backup_limit');
        }
    }
}

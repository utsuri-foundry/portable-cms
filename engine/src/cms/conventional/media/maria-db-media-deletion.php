<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Media;

use PDO;

/**
 * The queries behind MediaDeletionRepository, shared with record deletion, which removes a deleted
 * record's own files in its transaction. Row removal never touches files: callers remove those
 * after commit, so a failure leaves at worst an unreferenced private file, never a row without bytes.
 */
final readonly class MariaDbMediaDeletion
{
    public function __construct(private PDO $pdo) {}

    /**
     * @param list<string> $ids
     * @return array<string, list<MediaUse>>
     */
    public function uses(array $ids, ?string $exceptRecordId = null): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn(string $id): bool => preg_match('/\A[a-f0-9]{32}\z/', $id) === 1)));
        $uses = array_fill_keys($ids, []);
        foreach (array_chunk($ids, 50) as $chunk) {
            // The pattern narrows the scan; the structured walk below decides, so an identity inside text never counts.
            $statement = $this->pdo->prepare('SELECT r.id, r.type_id, v.id AS revision_id, r.current_revision_id, v.body_json FROM cms_records r'
                . ' JOIN cms_record_revisions v ON v.record_id = r.id AND (v.id = r.current_revision_id OR v.id = r.published_revision_id)'
                . ' WHERE (' . implode(' OR ', array_fill(0, count($chunk), 'v.body_json LIKE ?')) . ')' . ($exceptRecordId === null ? '' : ' AND r.id <> ?')
                . ' ORDER BY r.id, v.id = r.current_revision_id DESC');
            $statement->execute([...array_map(static fn(string $id): string => '%' . $id . '%', $chunk), ...($exceptRecordId === null ? [] : [$exceptRecordId])]);
            $seen = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $body = json_decode((string) $row['body_json'], true, 64, JSON_THROW_ON_ERROR);
                if (!is_array($body)) {
                    continue;
                }
                $current = $row['revision_id'] === $row['current_revision_id'];
                foreach ($body as $field => $value) {
                    foreach ($chunk as $id) {
                        $key = $id . '/' . $row['id'] . '/' . $field;
                        if (!isset($seen[$key]) && self::contains($value, $id)) {
                            $seen[$key] = true;
                            $uses[$id][] = MediaUse::record((string) $row['id'], (string) $row['type_id'], (string) $field, !$current);
                        }
                    }
                }
            }
        }
        foreach ($this->pdo->query('SELECT document_json FROM cms_website_publication ORDER BY profile_id')->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $document = json_decode((string) $json, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($document)) {
                continue;
            }
            // An icon kept when the website's own pages stopped carrying it is still restored with the site.
            $previous = array_map(static fn(mixed $entry): mixed => is_array($entry) ? ($entry['iconMediaId'] ?? null) : null, $document['identityUpgrade']['previous'] ?? []);
            foreach (['icon' => [$document['iconMediaId'] ?? null, ...$previous], 'logo' => [$document['administrationBranding']['logoMediaId'] ?? null], 'dark_logo' => [$document['administrationBranding']['darkLogoMediaId'] ?? null]] as $setting => $selected) {
                foreach (array_unique(array_filter($selected, 'is_string')) as $id) {
                    if (isset($uses[$id])) {
                        $uses[$id][] = MediaUse::website($setting);
                    }
                }
            }
        }
        return $uses;
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    public function busy(array $ids, \DateTimeImmutable $now): array
    {
        $busy = [];
        $time = $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        $job = $this->pdo->prepare("SELECT 1 FROM cms_jobs WHERE job_type IN ('media_derivatives', 'media_image_width') AND status = 'running' AND lease_expires_at > :time AND JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.mediaId')) = :id LIMIT 1");
        $preview = $this->pdo->prepare("SELECT 1 FROM cms_previews WHERE status IN ('queued', 'building') AND snapshot_json LIKE :pattern LIMIT 1");
        foreach (array_values(array_unique($ids)) as $id) {
            $job->execute(['time' => $time, 'id' => $id]);
            $preview->execute(['pattern' => '%' . $id . '%']);
            if ($job->fetchColumn() !== false || $preview->fetchColumn() !== false) {
                $busy[] = $id;
            }
        }
        return $busy;
    }

    /**
     * Locks what a deletion depends on, in the order record saves and Website settings take them:
     * the site sequence every revision write holds, then the settings, then the files themselves.
     * @param list<string> $ids
     * @return array<string, array<string, mixed>> The rows that still exist, by identity.
     */
    public function lock(array $ids): array
    {
        $this->pdo->query('SELECT current_sequence FROM cms_site_sequence WHERE singleton_id = 1 FOR UPDATE')->fetchAll();
        $this->pdo->query('SELECT profile_id FROM cms_website_publication FOR UPDATE')->fetchAll();
        $rows = [];
        $statement = $this->pdo->prepare('SELECT id, owner_record_id, original_name, declared_type, status, checksum, original_key FROM cms_media WHERE id = :id FOR UPDATE');
        foreach ($ids as $id) {
            $statement->execute(['id' => $id]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $rows[$id] = $row;
            }
        }
        return $rows;
    }

    /**
     * Deletes the rows of locked, unused files inside the caller's transaction.
     * @param array<string, array<string, mixed>> $rows From lock().
     * @return list<RemovedMedia>
     */
    public function removeRows(array $rows, \DateTimeImmutable $now): array
    {
        $removed = [];
        $sessions = $this->pdo->prepare('SELECT id FROM cms_media_upload_sessions WHERE media_id = :id ORDER BY id');
        foreach ($rows as $id => $row) {
            $sessions->execute(['id' => $id]);
            $sessionIds = array_map('strval', $sessions->fetchAll(PDO::FETCH_COLUMN));
            // Found without a scan-wide lock, then removed by key; a worker claiming one waits for this commit.
            $jobs = $this->pdo->prepare("SELECT id FROM cms_jobs WHERE job_type IN ('media_derivatives', 'media_image_width') AND JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.mediaId')) = :id");
            $jobs->execute(['id' => $id]);
            $jobIds = array_map('strval', $jobs->fetchAll(PDO::FETCH_COLUMN));
            // Receipts name the preparation job, so they go first; parts and derivatives follow by cascade.
            $this->pdo->prepare('DELETE FROM cms_media_upload_sessions WHERE media_id = :id')->execute(['id' => $id]);
            $deleteJob = $this->pdo->prepare("DELETE FROM cms_jobs WHERE id = :id AND NOT (status = 'running' AND lease_expires_at > :time)");
            foreach ($jobIds as $jobId) {
                $deleteJob->execute(['id' => $jobId, 'time' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')]);
                if ($deleteJob->rowCount() !== 1) {
                    throw new MediaDeletionBusy();
                }
            }
            $this->pdo->prepare("DELETE FROM cms_restore_authorship WHERE entity_kind = 'media' AND entity_id = :id")->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM cms_media WHERE id = :id')->execute(['id' => $id]);
            $removed[] = new RemovedMedia($id, (string) $row['original_key'], $sessionIds);
        }
        return $removed;
    }

    /** @param array<string, mixed> $row */
    public function audit(string $auditId, string $actorId, array $row, ?string $deletedRecordId, \DateTimeImmutable $now): void
    {
        $this->pdo->prepare('INSERT INTO cms_audit_events (id, actor_user_id, event_type, metadata_json, occurred_at) VALUES (:id, :actor, :event, :metadata, :at)')->execute([
            'id' => $auditId, 'actor' => $actorId, 'event' => 'media_deleted',
            'metadata' => json_encode(['mediaId' => (string) $row['id'], 'name' => (string) $row['original_name'], 'sha256' => (string) $row['checksum'], 'ownerRecordId' => $row['owner_record_id'], ...($deletedRecordId === null ? [] : ['withRecordId' => $deletedRecordId])], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'at' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
        ]);
    }

    /**
     * @param list<string> $ids
     * @param \Closure(): string $auditId
     */
    public function delete(array $ids, string $actorId, \Closure $auditId, \DateTimeImmutable $now): MediaDeletionResult
    {
        $ids = array_values(array_unique(array_filter($ids, static fn(string $id): bool => preg_match('/\A[a-f0-9]{32}\z/', $id) === 1)));
        $this->pdo->beginTransaction();
        try {
            $rows = $this->lock($ids);
            $kept = array_fill_keys(array_values(array_diff($ids, array_keys($rows))), 'missing');
            foreach ($this->uses(array_keys($rows)) as $id => $uses) {
                if ($uses !== []) {
                    $kept[$id] = 'used';
                }
            }
            foreach ($this->busy(array_keys($rows), $now) as $id) {
                $kept[$id] ??= 'busy';
            }
            $rows = array_diff_key($rows, $kept);
            foreach ($rows as $row) {
                $this->audit($auditId(), $actorId, $row, null, $now);
            }
            $removed = $this->removeRows($rows, $now);
            $this->pdo->commit();
            return new MediaDeletionResult($removed, $kept);
        } catch (MediaDeletionBusy) {
            $this->pdo->rollBack();
            return new MediaDeletionResult([], array_fill_keys($ids, 'busy'));
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    public static function contains(mixed $value, string $id): bool
    {
        if ($value === $id) {
            return true;
        }
        if (is_array($value)) {
            foreach ($value as $child) {
                if (self::contains($child, $id)) {
                    return true;
                }
            }
        }
        return false;
    }
}

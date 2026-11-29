<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Upgrade;

/**
 * Why an apply was refused, as the private journal, the private error log and the operator see it:
 * the step, a stable code, the exception class, where it was thrown in the runtime and identifiers
 * that locate the cause. Messages are kept only when the engine wrote them and they read as plain
 * words; database messages, quoted values, paths and secrets never enter it.
 */
final readonly class UpgradeFailureCause
{
    public const STEPS = ['stage_bundle', 'restore_database', 'migrate_schema', 'migrate_content', 'check_candidate', 'check_public_release', 'switch_release'];

    /**
     * @param array<string, mixed> $context
     * @param list<array{exception: string, source: ?string}> $causedBy
     */
    public function __construct(
        public string $step,
        public string $code,
        public string $exception,
        public ?string $message,
        public ?string $source,
        public array $context = [],
        public array $causedBy = [],
    ) {
        if (!in_array($step, self::STEPS, true)) {
            throw new \InvalidArgumentException('Upgrade step is unknown');
        }
    }

    public static function from(\Throwable $error, string $step, ?string $runtimeRoot = null): self
    {
        $runtimeRoot ??= dirname(__DIR__, 5);
        $context = $error instanceof UpgradeFailure ? $error->context : [];
        $code = match (true) {
            $error instanceof UpgradeFailure => $error->codeName,
            $error instanceof \PDOException => 'database_error',
            $error instanceof \JsonException => 'json_invalid',
            default => 'upgrade_preparation_failed',
        };
        if ($error instanceof \PDOException) {
            $context['sqlState'] = is_string($error->errorInfo[0] ?? null) ? $error->errorInfo[0] : (string) $error->getCode();
            $context['driverCode'] = is_int($error->errorInfo[1] ?? null) ? $error->errorInfo[1] : null;
        }
        $causedBy = [];
        for ($previous = $error->getPrevious(), $depth = 0; $previous !== null && $depth < 4; $previous = $previous->getPrevious(), ++$depth) {
            $causedBy[] = ['exception' => $previous::class, 'source' => self::source($previous, $runtimeRoot)];
        }
        return new self($step, $code, $error::class, self::message($error, $runtimeRoot), self::source($error, $runtimeRoot), $context, $causedBy);
    }

    /** @return array<string, mixed> */
    public function document(): array
    {
        return ['step' => $this->step, 'code' => $this->code, 'exception' => $this->exception, 'message' => $this->message,
            'source' => $this->source, 'context' => $this->context, 'causedBy' => $this->causedBy];
    }

    /** Where the runtime threw it, relative to the runtime; a file outside it is named only by its base name. */
    private static function source(\Throwable $error, string $runtimeRoot): ?string
    {
        $file = $error->getFile();
        if ($file === '') {
            return null;
        }
        $relative = str_starts_with($file, $runtimeRoot . '/') ? substr($file, strlen($runtimeRoot) + 1) : basename($file);
        return $relative . ':' . $error->getLine();
    }

    /** A short message of plain words, or null: quotes, paths, addresses and other values never pass. */
    public static function plainMessage(string $message): ?string
    {
        return strlen($message) <= 160 && preg_match('/\A[A-Za-z][A-Za-z0-9 ,.;:()_-]*\z/', $message) === 1 ? $message : null;
    }

    private static function message(\Throwable $error, string $runtimeRoot): ?string
    {
        if ($error instanceof UpgradeFailure || $error instanceof \PDOException || !str_starts_with($error->getFile(), $runtimeRoot . '/engine/src/')) {
            return null;
        }
        return self::plainMessage($error->getMessage());
    }
}

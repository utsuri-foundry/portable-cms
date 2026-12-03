<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Upgrade;

/**
 * The time one operator invocation may spend on resumable work: a backup, a restore of the verified
 * backup and the full verification steps stop at a checkpoint once it is spent, and the identical
 * command continues from there. Without a limit, the operation runs to completion in one invocation.
 */
final readonly class UpgradeBudget
{
    private float $deadline;

    /** @param \Closure(): float|null $clock Monotonic seconds; the system's by default. */
    public function __construct(public ?int $seconds = null, private ?\Closure $clock = null)
    {
        if ($seconds !== null && ($seconds < 1 || $seconds > 600)) {
            throw new UpgradeFailure('upgrade_budget_invalid');
        }
        $this->deadline = $seconds === null ? INF : $this->elapsed() + $seconds;
    }

    public static function unlimited(): self
    {
        return new self();
    }

    public function exhausted(): bool
    {
        return $this->elapsed() >= $this->deadline;
    }

    /** Whether at least this share of the invocation's budget remains, for steps that must not start late. */
    public function left(float $share): bool
    {
        return $this->seconds === null || $this->deadline - $this->elapsed() >= $this->seconds * $share;
    }

    private function elapsed(): float
    {
        return $this->clock === null ? hrtime(true) / 1e9 : ($this->clock)();
    }
}

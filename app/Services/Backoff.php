<?php

declare(strict_types=1);

namespace App\Services;

class Backoff
{
    /**
     * Delay after the given failed attempt (1-based), using the configured
     * schedule with +/- jitter percent.
     */
    public function delay(int $failedAttempt, string $direction): int
    {
        $steps = config("webhook-hub.{$direction}.backoff", []);
        $steps = is_array($steps) ? array_values(array_map('intval', $steps)) : [];

        if ($steps === []) {
            return 1;
        }

        $index = max(0, $failedAttempt - 1);
        $base = $steps[$index] ?? $steps[count($steps) - 1];
        $base = max(0, (int) $base);

        $jitterPercent = max(0, (int) config('webhook-hub.backoff_jitter_percent', 20));

        if ($jitterPercent === 0 || $base === 0) {
            return $base;
        }

        $jitter = random_int(-$jitterPercent, $jitterPercent);
        $delay = (int) round($base * (100 + $jitter) / 100);

        return max(1, $delay);
    }

    public function maxAttempts(string $direction): int
    {
        return max(1, (int) config("webhook-hub.{$direction}.max_attempts", 5));
    }

    public function shouldRetry(int $failedAttempt, string $direction): bool
    {
        return $failedAttempt < $this->maxAttempts($direction);
    }
}

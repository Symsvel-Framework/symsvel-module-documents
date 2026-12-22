<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/** @internal Fresh Darwin CLI child only, before reading any image. */
final class DarwinAddressSpace
{
    public static function install(int $budget): int
    {
        if (PHP_OS_FAMILY !== 'Darwin' || PHP_SAPI !== 'cli' || PHP_INT_SIZE !== 8 || $budget < 1) {
            throw self::unavailable();
        }
        $prior = posix_getrlimit(POSIX_RLIMIT_AS);
        if (!is_array($prior) || count($prior) !== 2) throw self::unavailable();
        $max = 1 << 44;
        foreach ($prior as $bound) {
            if ($bound === 'unlimited') continue;
            if (!is_int($bound) || $bound <= 0) throw self::unavailable();
            $max = min($max, $bound);
        }
        // XNU rejects a ceiling below the existing map with EINVAL. Search
        // the initial map using only the soft limit, never above the inherited cap.
        $low = 0;
        $high = $max;
        $step = 65536;
        while ($high - $low > $step) {
            $mid = $low + intdiv($high - $low, 2);
            if (@posix_setrlimit(POSIX_RLIMIT_AS, $mid, $max)) {
                $high = $mid;
            } elseif (posix_get_last_error() === 22) {
                $low = $mid;
            } else {
                throw self::unavailable();
            }
        }
        if ($high === $max || $low === 0 || $budget > PHP_INT_MAX - $low) throw self::unavailable();
        $cap = min($max, $low + $budget);
        if (!@posix_setrlimit(POSIX_RLIMIT_AS, $cap, $cap)
            || posix_getrlimit(POSIX_RLIMIT_AS) !== [$cap, $cap]) throw self::unavailable();
        return $cap;
    }

    private static function unavailable(): \RuntimeException
    {
        return new \RuntimeException('documents.upload.image_worker_limits_unavailable');
    }
}

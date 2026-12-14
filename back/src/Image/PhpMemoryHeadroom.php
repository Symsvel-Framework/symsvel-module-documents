<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/** PHP-accounted memory only; native allocations may not be reflected here. */
final class PhpMemoryHeadroom
{
    /** Null denotes an explicitly unlimited PHP memory_limit, never an unlimited technical budget. */
    public static function current(): ?int
    {
        $limit = ini_get('memory_limit');
        if ($limit === false) {
            throw new \RuntimeException('documents.upload.image_memory_unavailable');
        }

        return self::fromLimit($limit, memory_get_usage(true));
    }

    /** Parse supported PHP INI quantities without silent coercion or integer overflow. */
    public static function fromLimit(string $limit, int $allocatedBytes): ?int
    {
        $limit = trim($limit);
        if ($allocatedBytes < 0) {
            throw new \RuntimeException('documents.upload.image_memory_unavailable');
        }
        if ($limit === '-1') {
            return null;
        }
        if (preg_match('/\A(0|[1-9][0-9]*)([KMG]?)\z/iD', $limit, $matches) !== 1) {
            throw new \RuntimeException('documents.upload.image_memory_unavailable');
        }
        $multiplier = match (strtoupper($matches[2])) {
            'K' => 1024,
            'M' => 1024 * 1024,
            'G' => 1024 * 1024 * 1024,
            default => 1,
        };
        $maximum = (string) intdiv(PHP_INT_MAX, $multiplier);
        $digits = $matches[1];
        if (strlen($digits) > strlen($maximum)
            || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
            throw new \RuntimeException('documents.upload.image_memory_unavailable');
        }
        $bytes = (int) $digits * $multiplier;
        return max(0, $bytes - $allocatedBytes);
    }
}

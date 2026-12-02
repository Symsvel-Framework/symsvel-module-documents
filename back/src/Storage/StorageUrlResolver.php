<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Storage;

/** @internal */
final class StorageUrlResolver
{
    private readonly string $base;

    public function __construct(
        string $publicBaseUrl,
        private readonly StoragePathResolver $paths = new StoragePathResolver(),
    ) {
        $parts = parse_url($publicBaseUrl);
        if (false === $parts || false === filter_var($publicBaseUrl, FILTER_VALIDATE_URL)
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || array_key_exists('query', $parts) || array_key_exists('fragment', $parts)
            || str_contains($publicBaseUrl, '\\')
            || 1 === preg_match('/[\x00-\x20\x7f]/', $publicBaseUrl)) {
            throw new \InvalidArgumentException('documents.storage.invalid_public_url');
        }

        $this->base = rtrim($publicBaseUrl, '/');
    }

    public function publicUrl(string $key): string
    {
        return $this->base.'/'.$this->paths->validateKey($key);
    }
}

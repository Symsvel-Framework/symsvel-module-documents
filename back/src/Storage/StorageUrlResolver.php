<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Storage;

/** @internal */
final class StorageUrlResolver
{
    /** HTTP alias to the public storage directory, never to its parent. */
    public const DEFAULT_PUBLIC_PATH = '/media';

    private readonly string $base;

    public function __construct(
        string $publicBaseUrl,
        private readonly StoragePathResolver $paths = new StoragePathResolver(),
        string $backendOrigin = '',
    ) {
        if ('' === $publicBaseUrl) {
            $this->validateBase($backendOrigin);
            $originPath = parse_url($backendOrigin, PHP_URL_PATH);
            if (null !== $originPath && '/' !== $originPath && '' !== $originPath) {
                throw new \InvalidArgumentException('documents.storage.invalid_public_url');
            }
            $publicBaseUrl = rtrim($backendOrigin, '/').self::DEFAULT_PUBLIC_PATH;
        }
        $this->validateBase($publicBaseUrl);
        $this->base = rtrim($publicBaseUrl, '/');
    }

    private function validateBase(string $publicBaseUrl): void
    {
        $parts = parse_url($publicBaseUrl);
        if (false === $parts || false === filter_var($publicBaseUrl, FILTER_VALIDATE_URL)
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || array_key_exists('query', $parts) || array_key_exists('fragment', $parts)
            || str_contains($publicBaseUrl, '\\')
            || 1 === preg_match('/[\x00-\x20\x7f]/', $publicBaseUrl)) {
            throw new \InvalidArgumentException('documents.storage.invalid_public_url');
        }
    }

    public function publicUrl(string $key): string
    {
        return $this->base.'/'.$this->paths->validateKey($key);
    }
}

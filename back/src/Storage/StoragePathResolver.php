<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Storage;

/**
 * Portable relative storage keys; no normalization of untrusted input.
 *
 * @internal
 */
final class StoragePathResolver
{
    /** @param array<string, int|string> $variables */
    public function resolve(string $template, array $variables = []): string
    {
        if ('' === $template) {
            return '';
        }

        $resolved = preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/',
            function (array $match) use ($variables): string {
                $value = $variables[$match[1]] ?? null;
                if (!is_string($value) && !is_int($value)) {
                    throw new \InvalidArgumentException('documents.storage.invalid_variable');
                }

                $segment = (string) $value;
                $this->validateSegment($segment);

                return $segment;
            },
            $template,
        );

        return $this->validateKey($resolved ?? '');
    }

    public function join(string ...$parts): string
    {
        $parts = array_values(array_filter($parts, static fn (string $part): bool => '' !== $part));

        return $this->validateKey(implode('/', $parts));
    }

    public function validateKey(string $key): string
    {
        if ('' === $key || strlen($key) > 1024) {
            throw new \InvalidArgumentException('documents.storage.invalid_path');
        }

        foreach (explode('/', $key) as $segment) {
            $this->validateSegment($segment);
        }

        return $key;
    }

    private function validateSegment(string $segment): void
    {
        // ASCII keys only; names displayed to users are separate metadata.
        // Reject Windows device aliases and trailing dots on every OS.
        if (1 !== preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}\z/D', $segment)
            || str_ends_with($segment, '.')
            || str_contains($segment, '..')
            || 1 === preg_match('/\A(?:CON|PRN|AUX|NUL|COM[0-9]|LPT[0-9])(?:\.|\z)/i', $segment)
        ) {
            throw new \InvalidArgumentException('documents.storage.invalid_path');
        }
    }
}

<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents;

/**
 * Business-defined allowlist: detected MIME type => canonical storage extension.
 * A policy is supplied by trusted server code, never by the client.
 */
final readonly class UploadPolicy
{
    /** @param array<string, string> $allowedTypes */
    public function __construct(
        public int $maxBytes,
        public array $allowedTypes,
    ) {
        if ($maxBytes < 1 || [] === $allowedTypes) {
            throw new \InvalidArgumentException('documents.upload.invalid_policy');
        }

        foreach ($allowedTypes as $mime => $extension) {
            if (!is_string($mime) || strlen($mime) > 127
                || 1 !== preg_match('~\A[a-z0-9][a-z0-9!#$&^_.+-]*/[a-z0-9][a-z0-9!#$&^_.+-]*\z~D', $mime)
                || !is_string($extension) || 1 !== preg_match('/\A[a-z0-9]{1,12}\z/D', $extension)
            ) {
                throw new \InvalidArgumentException('documents.upload.invalid_policy');
            }
        }
    }

    public function extensionFor(string $detectedMime): string
    {
        return $this->allowedTypes[$detectedMime]
            ?? throw new \InvalidArgumentException('documents.upload.disallowed_type');
    }
}

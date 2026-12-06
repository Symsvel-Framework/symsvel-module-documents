<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents;

/**
 * An attempted creation may have committed metadata and/or bytes.
 * Preserve the ID for internal reconciliation, never retry blindly.
 */
final class DocumentCreationException extends \RuntimeException
{
    public function __construct(public readonly string $documentId, \Throwable $previous)
    {
        parent::__construct('documents.lifecycle.incomplete', 0, $previous);
    }
}

<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents;

/** A deletion attempt may have committed; reconcile before retrying. */
final class DocumentDeletionException extends \RuntimeException
{
    public function __construct(public readonly string $documentId, \Throwable $previous)
    {
        parent::__construct('documents.lifecycle.deletion_incomplete', 0, $previous);
    }
}

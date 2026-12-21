<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/** @internal A reservation or physical write may have committed; reconcile the ID. */
final class ImageGenerationCreationException extends \RuntimeException
{
    public function __construct(public readonly string $generationId, \Throwable $previous)
    {
        parent::__construct('documents.lifecycle.incomplete',0,$previous);
    }
}

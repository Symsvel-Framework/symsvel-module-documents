<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/** @internal A validated functional worker refusal, never a successful result. */
final class ImageWorkerRejected extends \RuntimeException
{
    public function __construct(public readonly ImageWorkerRejection $reason)
    {
        parent::__construct($reason->value);
    }
}

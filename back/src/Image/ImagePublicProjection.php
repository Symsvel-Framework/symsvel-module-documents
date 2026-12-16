<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\DocumentVisibility;

/**
 * @internal Immutable public copy of an exact generated private rendition.
 * Original-reference and disabled slots are deliberately not projectable
 * here. They need a separately qualified sanitized representation first.
 */
final readonly class ImagePublicProjection
{
    public Document $source;

    public function __construct(
        public ImageGeneration $generation,
        public string $slot,
        public Document $document,
    ) {
        $source = $generation->outputs[$slot] ?? null;
        if ($source === null || $document->visibility !== DocumentVisibility::PUBLIC
            || $document->id === $source->id || $document->id === $generation->original->id
            || $document->mimeType !== $source->mimeType || $document->size !== $source->size
            || !hash_equals($source->sha256,$document->sha256)
            || $document->storageKey !== self::key($document->id,$source->mimeType)
            || $document->originalName !== 'image.'.substr($source->mimeType,6)) {
            throw new \InvalidArgumentException('documents.metadata.invalid');
        }
        $this->source = $source;
    }

    /** ID is an opaque, server-retained publication attempt, never reused. */
    public static function prepare(ImageGeneration $generation,string $slot,string $id): self
    {
        $source = $generation->outputs[$slot] ?? throw new \InvalidArgumentException('documents.metadata.invalid');
        return new self($generation,$slot,new Document(
            $id,'image.'.substr($source->mimeType,6),self::key($id,$source->mimeType),
            $source->mimeType,$source->size,$source->sha256,DocumentVisibility::PUBLIC,
            new \DateTimeImmutable('now',new \DateTimeZone('UTC')),
        ));
    }

    /** Exact namespace for the public deletion journal, never an arbitrary key. */
    public static function matchesPublicKey(string $id,string $key): bool
    {
        return preg_match('/\A[a-f0-9]{32}\z/D',$id) === 1
            && preg_match('~\Aimage-projections/'.$id.'\.(?:jpeg|png|webp|avif)\z~D',$key) === 1;
    }

    private static function key(string $id,string $mime): string
    {
        // Public keys contain no source ID, private path, content title or
        // original filename. Never overwrite or reuse an exposed key.
        return 'image-projections/'.$id.'.'.substr($mime,6);
    }
}

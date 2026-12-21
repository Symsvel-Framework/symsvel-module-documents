<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Upload\PreparedUpload;

/**
 * @internal Immutable public representation of an exact private generation.
 * Generated slots copy qualified derivatives. Original-reference slots share
 * one freshly encoded representation, never a raw private original copy.
 */
final readonly class ImagePublicProjection
{
    public Document $source;
    public bool $reencodedOriginal;

    public function __construct(
        public ImageGeneration $generation,
        public string $slot,
        public Document $document,
    ) {
        $canonical = self::canonicalSlot($generation,$slot);
        $source = $generation->document($slot);
        $original = $generation->plan->variants[$slot]['mode'] === 'original';
        $mime = $original ? ImageWorkerManifest::outputMime($generation->original->mimeType) : $source?->mimeType;
        if ($canonical !== $slot || $source === null || $document->visibility !== DocumentVisibility::PUBLIC
            || $document->id === $source->id || $document->id === $generation->original->id
            || $document->mimeType !== $mime || $document->size < 1 || $document->size > 256*1024*1024
            || (!$original && ($document->size !== $source->size || !hash_equals($source->sha256,$document->sha256)))
            || $document->storageKey !== self::key($document->id,$document->mimeType)
            || $document->originalName !== 'image.'.substr($document->mimeType,6)) {
            throw new \InvalidArgumentException('documents.metadata.invalid');
        }
        $this->source = $source;
        $this->reencodedOriginal = $original;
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

    /** All original-reference slots share the first original slot's identity. */
    public static function canonicalSlot(ImageGeneration $generation,string $slot): string
    {
        $mode = $generation->plan->variants[$slot]['mode'] ?? null;
        return match ($mode) {
            'generate'=>$slot,
            'original'=>array_key_first($generation->plan->publicOriginalRepresentation($generation->confirmed)->variants),
            default=>throw new \InvalidArgumentException('documents.metadata.invalid'),
        };
    }

    /** @internal Only a snapshot returned by the qualified original worker. */
    public static function prepareReencodedOriginal(ImageGeneration $generation,string $id,PreparedUpload $snapshot): self
    {
        $slot = array_key_first($generation->plan->publicOriginalRepresentation($generation->confirmed)->variants);
        $mime = ImageWorkerManifest::outputMime($generation->original->mimeType);
        if ($snapshot->mimeType !== $mime || $snapshot->extension !== substr($mime,6)) {
            throw new \InvalidArgumentException('documents.metadata.invalid');
        }
        return new self($generation,$slot,new Document(
            $id,'image.'.substr($mime,6),self::key($id,$mime),
            $mime,$snapshot->size,$snapshot->sha256,DocumentVisibility::PUBLIC,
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

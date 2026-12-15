<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/** @internal Closed list of functional failures from image admission/generation. */
enum ImageWorkerRejection: string
{
    case InvalidImage = 'documents.upload.invalid_image';
    case DisallowedType = 'documents.upload.disallowed_type';
    case TooLarge = 'documents.upload.too_large';
    case Dimensions = 'documents.upload.image_dimensions';
    case Pixels = 'documents.upload.image_pixels';
    case Memory = 'documents.upload.image_memory';
    case Orientation = 'documents.upload.invalid_image_orientation';
    case Animated = 'documents.upload.image_animation';
    case AnimationIndeterminate = 'documents.upload.image_animation_indeterminate';
    case ConfirmationRequired = 'documents.upload.image_confirmation_required';
    case VariantTooLarge = 'documents.upload.image_variant_too_large';
    case PreflightChanged = 'documents.upload.image_preflight_changed';

    /** Only call at the admission/generation boundary, not on arbitrary failures. */
    public static function fromFailure(\Throwable $error): ?self
    {
        if (!$error instanceof \InvalidArgumentException
            && !$error instanceof \DomainException
            && !$error instanceof \RuntimeException) {
            return null;
        }
        return self::tryFrom($error->getMessage());
    }
}

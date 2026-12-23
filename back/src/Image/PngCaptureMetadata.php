<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/**
 * @internal Recognize the bounded orientation-neutral capture metadata profile.
 * This is deliberately not a generic TIFF or XML parser. Unrecognized layouts
 * (including explicit orientations) must continue to fail closed.
 */
final class PngCaptureMetadata
{
    public const MAX_BYTES = 4096;

    public static function isNeutral(string $type, string $payload, int $width, int $height): bool
    {
        if (strlen($payload) > self::MAX_BYTES || $width < 1 || $height < 1) {
            return false;
        }
        return match ($type) {
            'eXIf' => self::exif($payload, $width, $height),
            'iTXt' => self::xmp($payload, $width, $height),
            default => false,
        };
    }

    private static function exif(string $payload, int $width, int $height): bool
    {
        // Big-endian TIFF, IFD0 consists solely of the EXIF sub-IFD pointer.
        // EXIF sub-IFD contains only ASCII UserComment and X/Y dimensions.
        // Both next-IFD pointers are zero; comment is the sole out-of-line
        // value and consumes the entire tail. No unchecked offsets, extra
        // tags, thumbnail IFD or orientation field may be present.
        if (strlen($payload) < 76) {
            return false;
        }
        $comment = substr($payload, 68);
        if (!str_starts_with($comment, "ASCII\0\0\0")
            || preg_match('/\A[\x20-\x7e]*\z/D', substr($comment, 8)) !== 1) {
            return false;
        }

        $expected = "MM".pack('nNn', 42, 8, 1)
            .pack('nnNNN', 0x8769, 4, 1, 26, 0)
            .pack('n', 3)
            .pack('nnNN', 0x9286, 7, strlen($comment), 68)
            .pack('nnNN', 0xa002, 4, 1, $width)
            .pack('nnNNN', 0xa003, 4, 1, $height, 0)
            .$comment;

        return $payload === $expected;
    }

    private static function xmp(string $payload, int $width, int $height): bool
    {
        // Only uncompressed iTXt with the exact XMP keyword, no language or
        // translated keyword. Match the complete known metadata grammar;
        // never parse arbitrary XML, expand entities or decompress text.
        $prefix = "XML:com.adobe.xmp\0\0\0\0\0";
        if (!str_starts_with($payload, $prefix)) {
            return false;
        }
        $body = substr($payload, strlen($prefix));
        $pattern = '~\A[ \t\r\n]*'
            .'<x:xmpmeta xmlns:x="adobe:ns:meta/" x:xmptk="XMP Core [0-9.]{1,32}">[ \t\r\n]*'
            .'<rdf:RDF xmlns:rdf="http://www\.w3\.org/1999/02/22-rdf-syntax-ns\#">[ \t\r\n]*'
            .'<rdf:Description rdf:about=""[ \t\r\n]+xmlns:exif="http://ns\.adobe\.com/exif/1\.0/">[ \t\r\n]*'
            .'<exif:PixelYDimension>'.$height.'</exif:PixelYDimension>[ \t\r\n]*'
            .'<exif:PixelXDimension>'.$width.'</exif:PixelXDimension>[ \t\r\n]*'
            .'<exif:UserComment>[\x20-\x25\x27-\x3b\x3d\x3f-\x7e]{0,256}</exif:UserComment>[ \t\r\n]*'
            .'</rdf:Description>[ \t\r\n]*</rdf:RDF>[ \t\r\n]*</x:xmpmeta>[ \t\r\n]*\z~D';

        return preg_match($pattern, $body) === 1;
    }
}

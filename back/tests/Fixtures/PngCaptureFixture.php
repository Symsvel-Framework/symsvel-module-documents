<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Fixtures;

/** Synthetic capture metadata; no user image or private metadata is retained. */
final class PngCaptureFixture
{
    public static function exif(int $width, int $height, string $comment): string
    {
        $tail = "ASCII\0\0\0".$comment;
        $header = hex2bin('4d4d002a00000008000187690004000000010000001a000000000003928600070000001200000044a00200040000000100000343a003000400000001000001fa00000000');
        $header = substr_replace($header, pack('N', strlen($tail)), 32, 4);
        $header = substr_replace($header, pack('N', $width), 48, 4);
        $header = substr_replace($header, pack('N', $height), 60, 4);
        return $header.$tail;
    }

    public static function xmp(int $width, int $height, string $comment): string
    {
        return "XML:com.adobe.xmp\0\0\0\0\0".<<<XML
<x:xmpmeta xmlns:x="adobe:ns:meta/" x:xmptk="XMP Core 6.0.0">
   <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">
      <rdf:Description rdf:about=""
            xmlns:exif="http://ns.adobe.com/exif/1.0/">
         <exif:PixelYDimension>$height</exif:PixelYDimension>
         <exif:PixelXDimension>$width</exif:PixelXDimension>
         <exif:UserComment>$comment</exif:UserComment>
      </rdf:Description>
   </rdf:RDF>
</x:xmpmeta>
XML;
    }

    public static function chunk(string $type, string $payload): string
    {
        return pack('N', strlen($payload)).$type.$payload.hash('crc32b', $type.$payload, true);
    }
}

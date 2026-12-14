<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\GdCapabilities;
use SymSvel\Module\Documents\Image\GdImageVariantGenerator;
use SymSvel\Module\Documents\Image\ImageDecodeBudget;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\ImageUsage;
use SymSvel\Module\Documents\Upload\PreparedUpload;
use SymSvel\Module\Documents\Upload\UploadPreparer;
use SymSvel\Module\Documents\UploadPolicy;

final class GdImageVariantGeneratorTest extends TestCase
{
    public static function codecs(): iterable
    {
        foreach (['jpeg','png','gif','webp','avif'] as $codec) {
            yield $codec => [$codec];
        }
    }

    #[DataProvider('codecs')]
    public function testActualVariantsFollowPlanAndKeepOriginalBytes(string $codec): void
    {
        $source = $this->fixture($codec);
        $original = stream_get_contents($source->stream());
        $result = (new GdImageVariantGenerator())->generate($source, $this->policy(), $this->budget(), 1024*1024, true);
        try {
            self::assertSame(['thumbnail','list'], array_keys($result['outputs']));
            self::assertSame(['mode'=>'generate','width'=>20,'height'=>15], $result['plan']->variants['thumbnail']);
            self::assertSame(['mode'=>'generate','width'=>32,'height'=>24], $result['plan']->variants['list']);
            self::assertSame(['mode'=>'original','width'=>64,'height'=>48], $result['plan']->variants['cover']);
            self::assertSame(['mode'=>'disabled','width'=>0,'height'=>0], $result['plan']->variants['modal']);
            self::assertSame([], $result['plan']->insufficient);
            foreach ($result['outputs'] as $preset => $output) {
                $bytes = stream_get_contents($output->stream());
                self::assertSame(hash('sha256', $bytes), $output->sha256);
                self::assertSame('image/'.($codec === 'gif' ? 'png' : $codec), $output->mimeType);
                $raster = imagecreatefromstring($bytes);
                self::assertInstanceOf(\GdImage::class, $raster);
                self::assertSame($result['plan']->variants[$preset]['width'], imagesx($raster));
                self::assertSame($result['plan']->variants[$preset]['height'], imagesy($raster));
                if (in_array($codec, ['png','webp','avif'], true)) {
                    $pixel = imagecolorsforindex($raster, imagecolorat($raster, 0, 0));
                    self::assertGreaterThan(0, $pixel['alpha']);
                    self::assertLessThan(127, $pixel['alpha']);
                }
                if ($codec === 'gif') {
                    self::assertSame(127, imagecolorsforindex($raster, imagecolorat($raster, 0, 0))['alpha']);
                    self::assertSame(0, imagecolorsforindex($raster, imagecolorat($raster, imagesx($raster)-1, imagesy($raster)-1))['alpha']);
                }
            }
            self::assertSame($original, stream_get_contents($source->stream()));
        } finally {
            foreach ($result['outputs'] as $output) {
                $output->close();
            }
            $source->close();
        }
    }

    public function testSameOriginalCanBeGeneratedForBothUsages(): void
    {
        $source = $this->fixture('png');
        $generator = new GdImageVariantGenerator();
        $policy = new ImagePolicy(presets: $this->policy()->presets, coverMaxWidth: 40);
        $gallery = $generator->generate($source, $policy, $this->budget(), 1024*1024, false);
        try {
            $cover = $generator->generate($source, $policy, $this->budget(), 1024*1024, false, usage: ImageUsage::Cover);
            try {
                self::assertSame(['thumbnail','list'], array_keys($gallery['outputs']));
                self::assertSame(ImageUsage::Gallery, $gallery['plan']->usage);
                self::assertSame(ImageUsage::Cover, $cover['plan']->usage);
                self::assertSame(['cover'], array_keys($cover['outputs']));
                $bytes = stream_get_contents($cover['outputs']['cover']->stream());
                self::assertSame([40,30], array_slice(getimagesizefromstring($bytes), 0, 2));
                $small = $generator->generate($source, new ImagePolicy(), $this->budget(), 1024*1024, false, usage: ImageUsage::Cover);
                self::assertSame([], $small['outputs']);
                self::assertSame('original', $small['plan']->variants['cover']['mode']);
                self::assertSame($source->sha256, hash('sha256', stream_get_contents($source->stream())));
            } finally {
                foreach ($cover['outputs'] as $output) {
                    $output->close();
                }
            }
        } finally {
            foreach ($gallery['outputs'] as $output) {
                $output->close();
            }
            $source->close();
        }
    }

    public function testConfirmationAndTechnicalLimitsAreIndependent(): void
    {
        $source = $this->fixture('png');
        $generator = new GdImageVariantGenerator();
        try {
            $this->reject(fn () => $generator->generate($source, new ImagePolicy(), $this->budget(), 1024*1024, false),
                'documents.upload.image_confirmation_required');
            $result = $generator->generate($source, new ImagePolicy(), $this->budget(), 1024*1024, true);
            self::assertSame(ImagePolicy::PRESETS, $result['plan']->insufficient);
            self::assertSame([], $result['outputs']);
            $this->reject(fn () => $generator->generate($source, $this->policy(), new ImageDecodeBudget(1,64*1024*1024), 1024*1024, true),
                'documents.upload.image_pixels');
            $this->reject(fn () => $generator->generate($source, $this->policy(), $this->budget(), 1, true),
                'documents.upload.image_variant_too_large');
            self::assertSame($source->sha256, hash('sha256', stream_get_contents($source->stream())));
        } finally {
            $source->close();
        }
    }

    public function testJpegOrientationAndMetadataAreNotCopiedIntoGeneratedBytes(): void
    {
        $source = $this->fixture('jpeg');
        $bytes = stream_get_contents($source->stream());
        $source->close();
        // Native IFD0 orientation 6, plus a distinctive private comment.
        $tiff = 'II'.pack('vV',42,8).pack('v',1).pack('vvVvv',0x0112,3,1,6,0).pack('V',0);
        $exif = "Exif\0\0".$tiff;
        $comment = 'private-fixture-metadata-should-not-be-copied';
        $bytes = substr($bytes,0,2)."\xFF\xE1".pack('n',strlen($exif)+2).$exif
            ."\xFF\xFE".pack('n',strlen($comment)+2).$comment.substr($bytes,2);
        $source = $this->prepare($bytes,'jpeg');
        $result = (new GdImageVariantGenerator())->generate($source, $this->policy(), $this->budget(), 1024*1024, true);
        try {
            self::assertSame(['mode'=>'generate','width'=>15,'height'=>20], $result['plan']->variants['thumbnail']);
            foreach ($result['outputs'] as $output) {
                $encoded = stream_get_contents($output->stream());
                self::assertStringNotContainsString($comment, $encoded);
                self::assertStringNotContainsString("Exif\0\0", $encoded);
            }
            self::assertSame($bytes, stream_get_contents($source->stream()));
        } finally {
            foreach ($result['outputs'] as $output) {
                $output->close();
            }
            $source->close();
        }
    }

    private function fixture(string $codec): PreparedUpload
    {
        $capability = (new GdCapabilities())->inventory()['image/'.$codec];
        if (!$capability['decode'] || !$capability['encode']) {
            if ($codec !== 'avif' && getenv('SYMSVEL_DOCUMENTS_QUALIFY_GD') === '1') {
                self::fail('Required GD codec missing.');
            }
            self::markTestSkipped('GD codec unavailable.');
        }
        if ($codec === 'gif') {
            $image = imagecreate(64,48);
            $transparent = imagecolorallocate($image,0,0,0);
            imagecolortransparent($image,$transparent);
            $opaque = imagecolorallocate($image,40,100,200);
            imagefilledrectangle($image,32,0,63,47,$opaque);
        } else {
            $image = imagecreatetruecolor(64,48);
            imagealphablending($image,false);
            imagesavealpha($image,true);
            imagefill($image,0,0,imagecolorallocatealpha($image,40,100,200,$codec === 'jpeg' ? 0 : 80));
        }
        $encoder = 'image'.$codec;
        ob_start();
        try {
            self::assertTrue($encoder($image));
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertIsString($bytes);
        return $this->prepare($bytes,$codec);
    }

    private function prepare(string $bytes, string $codec): PreparedUpload
    {
        $stream = fopen('php://temp','w+b');
        fwrite($stream,$bytes);
        rewind($stream);
        try {
            return (new UploadPreparer())->prepareStream($stream,'fixture.'.$codec,new UploadPolicy(1024*1024,['image/'.$codec=>$codec]));
        } finally {
            fclose($stream);
        }
    }

    private function policy(): ImagePolicy
    {
        return new ImagePolicy(presets:[
            'thumbnail'=>['width'=>20,'height'=>20,'active'=>true],
            'list'=>['width'=>32,'height'=>24,'active'=>true],
            'cover'=>['width'=>64,'height'=>48,'active'=>true],
            'modal'=>['width'=>1920,'height'=>1080,'active'=>false],
        ]);
    }

    private function budget(): ImageDecodeBudget
    {
        return new ImageDecodeBudget(100000,64*1024*1024);
    }

    private function reject(callable $work, string $key): void
    {
        try {
            $work();
            self::fail('Expected generator rejection.');
        } catch (\RuntimeException | \InvalidArgumentException | \DomainException $error) {
            self::assertSame($key,$error->getMessage());
        }
    }
}

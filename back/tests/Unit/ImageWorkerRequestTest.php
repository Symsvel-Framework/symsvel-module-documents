<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\ImagePolicyCodec;
use SymSvel\Module\Documents\Image\ImageUsage;
use SymSvel\Module\Documents\Image\ImageWorkerRequest;

final class ImageWorkerRequestTest extends TestCase
{
    public function testStrictRequestAndExplicitBudgets(): void
    {
        $data = [
            'policy'=>ImagePolicyCodec::encode(new ImagePolicy()),'usage'=>'cover','revision'=>str_repeat('a',64),
            'mode'=>'preflight','confirmed'=>false,'fingerprint'=>'-',
            'sourceMime'=>'image/jpeg','sourceSize'=>1024,'sourceSha256'=>str_repeat('b',64),
            'maxPixels'=>4_000_000,'maxWorkingBytes'=>128*1024*1024,'businessMaxBytes'=>2048,
            'maxOutputBytes'=>1048576,'addressSpaceBytes'=>768*1024*1024,'cpuSeconds'=>15,
            'wallSeconds'=>25,'fileBytes'=>16*1024*1024,
        ];
        $request = ImageWorkerRequest::decode(json_encode($data, JSON_THROW_ON_ERROR));
        self::assertSame(ImageUsage::Cover,$request->usage);
        self::assertSame(2048,$request->sourcePolicy()->maxBytes);
        self::assertSame(['image/jpeg'=>'jpeg'],$request->sourcePolicy()->allowedTypes);
        foreach ([
            ['mode'=>'other'], ['confirmed'=>true], ['sourceMime'=>'image/svg+xml'],
            ['sourceSize'=>2049], ['sourceSize'=>'1024'], ['maxPixels'=>0],
            ['fileBytes'=>1], ['maxWorkingBytes'=>PHP_INT_MAX], ['fingerprint'=>str_repeat('c',64)],
            ['unexpected'=>1], ['businessMaxBytes'=>false],
        ] as $changes) {
            $this->reject(json_encode(array_replace($data,$changes),JSON_THROW_ON_ERROR));
        }
        $public = array_replace($data,['mode'=>'public_original','fingerprint'=>str_repeat('c',64)]);
        self::assertSame('public_original',ImageWorkerRequest::decode(json_encode($public,JSON_THROW_ON_ERROR))->mode);
        $this->reject(json_encode(array_replace($public,['fingerprint'=>'-']),JSON_THROW_ON_ERROR));
        $this->reject(json_encode($data,JSON_THROW_ON_ERROR).' ');
        $this->reject(str_replace('"confirmed":false','"confirmed":false,"confirmed":false',json_encode($data,JSON_THROW_ON_ERROR)));
        unset($data['cpuSeconds']);
        $this->reject(json_encode($data,JSON_THROW_ON_ERROR));
    }

    private function reject(string $json): void
    {
        try {
            ImageWorkerRequest::decode($json);
            self::fail('Expected invalid worker request.');
        } catch (\RuntimeException $error) {
            self::assertSame('documents.upload.image_worker_failed',$error->getMessage());
        }
    }
}

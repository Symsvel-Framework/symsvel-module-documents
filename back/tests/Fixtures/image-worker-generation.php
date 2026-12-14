<?php

declare(strict_types=1);

// End-to-end Linux QA entry point. Not a production worker or HTTP endpoint.
use SymSvel\Module\Documents\Image\GdImageVariantGenerator;
use SymSvel\Module\Documents\Image\ImageDecodeBudget;
use SymSvel\Module\Documents\Image\ImagePolicyCodec;
use SymSvel\Module\Documents\Image\ImageProcessingLock;
use SymSvel\Module\Documents\Image\ImageUsage;
use SymSvel\Module\Documents\Image\ImageWorkerSupervisor;
use SymSvel\Module\Documents\Image\LinuxImageWorkerLimits;
use SymSvel\Module\Documents\Upload\UploadPreparer;
use SymSvel\Module\Documents\UploadPolicy;

require dirname(__DIR__, 3).'/vendor/autoload.php';

if ($argc !== 9) {
    exit(90);
}
[$script, $id, $root, $directory, $configuration, $usage, $confirmation, $digest, $outputLimit] = $argv;
// Fixed QA ceilings, not production defaults. Install before file parsing.
(new LinuxImageWorkerLimits(768*1024*1024, 15, 25, 16*1024*1024))->install();
umask(0077);

try {
    (new ImageProcessingLock($root))->run(static function () use ($root, $directory, $configuration, $usage, $confirmation, $digest, $outputLimit): void {
        if (dirname($directory) !== realpath($root).'/system'
            || !preg_match('/\Adocuments-image-work-[a-f0-9]{32}\z/D', basename($directory))
            || realpath($directory) !== $directory
            || !in_array($confirmation, ['0','1'], true)
            || !preg_match('/\A[a-f0-9]{64}\z/D', $digest)
            || !in_array($outputLimit, ['1','1048576'], true)) {
            throw new RuntimeException('Invalid QA job');
        }
        $policy = ImagePolicyCodec::decode($configuration);
        $sourcePath = $directory.'/source.bin';
        $node = lstat($sourcePath);
        if ($node === false || ($node['mode'] & 0170000) !== 0100000
            || $node['nlink'] !== 1 || ($node['mode'] & 0077) !== 0) {
            throw new RuntimeException('Invalid QA source');
        }
        $stream = fopen($sourcePath, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Cannot open QA source');
        }
        try {
            $source = (new UploadPreparer())->prepareStream($stream, 'fixture.png', new UploadPolicy($policy->maxBytes, ['image/png'=>'png']));
        } finally {
            fclose($stream);
        }
        try {
            if (!hash_equals($digest, $source->sha256)) {
                throw new RuntimeException('QA source digest mismatch');
            }
            $result = (new GdImageVariantGenerator())->generate(
                $source, $policy, new ImageDecodeBudget(4_000_000, 128*1024*1024),
                (int) $outputLimit, $confirmation === '1', usage: ImageUsage::from($usage),
            );
            try {
                $report = [
                    'usage'=>$result['plan']->usage->value,
                    'variants'=>$result['plan']->variants,
                    'insufficient'=>$result['plan']->insufficient,
                    'outputs'=>[],
                ];
                foreach ($result['outputs'] as $preset => $output) {
                    $path = $directory.'/'.$preset.'.bin';
                    $file = fopen($path, 'xb');
                    if ($file === false) {
                        throw new RuntimeException('Cannot create QA output');
                    }
                    try {
                        if (stream_copy_to_stream($output->stream(), $file) !== $output->size
                            || !fflush($file) || !fsync($file)) {
                            throw new RuntimeException('Incomplete QA output');
                        }
                    } finally {
                        fclose($file);
                    }
                    $report['outputs'][$preset] = ['size'=>$output->size, 'sha256'=>$output->sha256, 'mime'=>$output->mimeType];
                }
                // Synthetic report for this qualification only. The future
                // runtime protocol must validate the complete manifest.
                $json = json_encode($report, JSON_THROW_ON_ERROR);
                if (strlen($json) > 4096) {
                    throw new RuntimeException('QA report exceeds bound');
                }
                $file = fopen($directory.'/qa-result.json', 'xb');
                if ($file === false) {
                    throw new RuntimeException('Cannot create QA report');
                }
                try {
                    if (fwrite($file, $json) !== strlen($json) || !fflush($file) || !fsync($file)) {
                        throw new RuntimeException('Incomplete QA report');
                    }
                } finally {
                    fclose($file);
                }
            } finally {
                foreach ($result['outputs'] as $output) {
                    $output->close();
                }
            }
        } finally {
            $source->close();
        }
    });
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'documents.upload.image_processing_busy') {
        throw $error;
    }
    echo ImageWorkerSupervisor::reply($id, 'busy');
    exit(75);
}
echo ImageWorkerSupervisor::reply($id, 'ok');

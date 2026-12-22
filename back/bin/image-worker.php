<?php

declare(strict_types=1);

// Internal Composer-distributed entry point, not a Symfony command or HTTP route.
// All arguments originate in trusted server code; never forward client argv.
use SymSvel\Module\Documents\Image\GdImageVariantGenerator;
use SymSvel\Module\Documents\Image\ImageAdmission;
use SymSvel\Module\Documents\Image\ImagePreflight;
use SymSvel\Module\Documents\Image\ImageProcessingLock;
use SymSvel\Module\Documents\Image\ImageWorkerSupervisor;
use SymSvel\Module\Documents\Image\ImageWorkerManifest;
use SymSvel\Module\Documents\Image\ImageWorkerRejection;
use SymSvel\Module\Documents\Image\ImageWorkerRequest;
use SymSvel\Module\Documents\Image\ImageWorkerWorkspace;

if (PHP_SAPI !== 'cli' || !in_array(PHP_OS_FAMILY, ['Linux', 'Darwin'], true) || PHP_VERSION_ID < 80400
    || ($argc !== 6 && !($argc === 4 && $argv[3] === 'probe'))) {
    exit(90);
}
[$script, $id, $autoload] = $argv;
if (!preg_match('/\A[a-f0-9]{32}\z/D', $id)
    || !str_starts_with($autoload, '/') || basename($autoload) !== 'autoload.php'
    || realpath($autoload) !== $autoload || !is_file($autoload) || !is_readable($autoload)) {
    exit(90);
}
// The caller explicitly supplies the trusted installed Composer autoloader.
// No upward path search, Kernel boot, Dotenv or application configuration.
require $autoload;
umask(0077);

if ($argc === 4) {
    // Bootstrap/capability probe only; resource and actual codec qualification
    // are separate. Never load a source or create a workspace here.
    if (!class_exists(ImageWorkerRequest::class)
        || !function_exists('imagecreatefromstring') || !function_exists('imagecreatetruecolor')
        || !function_exists('finfo_open') || !function_exists('posix_getrlimit')
        || !function_exists('posix_setrlimit') || !function_exists('pcntl_signal')
        || !function_exists('pcntl_signal_get_handler') || !function_exists('pcntl_sigprocmask')
        || !function_exists('pcntl_alarm') || !defined('POSIX_RLIMIT_AS')
        || !defined('POSIX_RLIMIT_CPU') || !defined('POSIX_RLIMIT_FSIZE') || !defined('POSIX_RLIMIT_CORE')) {
        exit(90);
    }
    echo ImageWorkerSupervisor::reply($id, 'ok');
    exit(0);
}
[$script, $id, $autoload, $root, $directory, $configuration] = $argv;

try {
    $request = ImageWorkerRequest::decode($configuration);
    $request->limits->install();
    $rejection = (new ImageProcessingLock($root))->run(static function () use ($root, $directory, $request): ?ImageWorkerRejection {
        $workspace = ImageWorkerWorkspace::attach($root, $directory);
        $source = $workspace->prepareSource($request->sourceSize, $request->sourceSha256, $request->sourcePolicy());
        try {
            try {
                $admission = ImageAdmission::inspect($source,$request->policy,$request->budget,$request->businessMaxBytes,$request->usage);
                $preflight = ImagePreflight::forDimensions(
                    $source,$request->policy,$request->revision,$request->budget,$request->maxOutputBytes,
                    $request->usage,$admission->width,$admission->height,$request->businessMaxBytes,
                );
                if ($request->mode === 'preflight') {
                    writeWorkerReport($workspace, $preflight->encode(basename($directory)));
                    return null;
                }
                $preflight->assertCurrent($request->fingerprint);
                $result = (new GdImageVariantGenerator())->generate(
                    $source,$request->policy,$request->budget,$request->maxOutputBytes,$request->confirmed,
                    $request->businessMaxBytes,$request->usage,$request->mode === 'public_original',
                );
            } catch (\InvalidArgumentException | \DomainException | \RuntimeException $error) {
                $reason = ImageWorkerRejection::fromFailure($error);
                if ($reason === null) {
                    throw $error;
                }
                return $reason;
            }
            try {
                $metadata = [];
                foreach ($result['outputs'] as $preset => $output) {
                    $file = fopen($workspace->outputPath($preset), 'xb');
                    if ($file === false) {
                        throw new RuntimeException('documents.upload.image_worker_failed');
                    }
                    try {
                        if (stream_copy_to_stream($output->stream(), $file) !== $output->size
                            || !fflush($file) || !fsync($file)) {
                            throw new RuntimeException('documents.upload.image_worker_failed');
                        }
                    } finally {
                        fclose($file);
                    }
                    $metadata[$preset] = ['size'=>$output->size,'sha256'=>$output->sha256,'mime'=>$output->mimeType];
                }
                $json = ImageWorkerManifest::encode(basename($directory),$source,$request->policy,$result['plan'],$request->confirmed,$request->maxOutputBytes,$metadata);
                writeWorkerReport($workspace, $json);
            } finally {
                foreach ($result['outputs'] as $output) {
                    $output->close();
                }
            }
        } finally {
            $source->close();
        }
        return null;
    });
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'documents.upload.image_processing_busy') {
        exit(91);
    }
    echo ImageWorkerSupervisor::reply($id, 'busy');
    exit(75);
} catch (Throwable $error) {
    exit(91);
}
if ($rejection !== null) {
    echo ImageWorkerSupervisor::replyRejected($id, $rejection);
    exit(65);
}
echo ImageWorkerSupervisor::reply($id, 'ok');

function writeWorkerReport(ImageWorkerWorkspace $workspace, string $json): void
{
    $file = fopen($workspace->directory().'/'.ImageWorkerWorkspace::RESULT, 'xb');
    if ($file === false) {
        throw new RuntimeException('documents.upload.image_worker_failed');
    }
    try {
        if (fwrite($file, $json) !== strlen($json) || !fflush($file) || !fsync($file)) {
            throw new RuntimeException('documents.upload.image_worker_failed');
        }
    } finally {
        fclose($file);
    }
}

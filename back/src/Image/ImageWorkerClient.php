<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use Composer\Autoload\ClassLoader;
use Symfony\Component\Process\PhpExecutableFinder;
use SymSvel\Module\Documents\Upload\PreparedUpload;

/**
 * @internal Synchronous local orchestration, not a document upload API.
 * All paths, limits, snapshots and permissions are trusted server inputs.
 * No DI activation, default production ceilings or business authority.
 */
final readonly class ImageWorkerClient
{
    private ImageWorkerSupervisor $supervisor;
    private string $autoload;

    public function __construct(
        private string $storageRoot,
        private ImageDecodeBudget $budget,
        private LinuxImageWorkerLimits $limits,
        private int $maxOutputBytes,
        int $timeoutSeconds,
        ?string $phpCli = null,
        ?string $autoload = null,
    ) {
        if ($maxOutputBytes < 1 || $maxOutputBytes > 256*1024*1024
            || $limits->fileBytes < max($maxOutputBytes, ImageWorkerManifest::MAX_BYTES)
            || $budget->maxWorkingBytes > $limits->addressSpaceBytes
            || $timeoutSeconds <= $limits->wallSeconds) {
            throw new \InvalidArgumentException('documents.upload.invalid_image_policy');
        }
        // Reuse the native Symfony resolver; do not depend on Tooling at
        // runtime. Explicit server configuration must be absolute.
        if ($phpCli === null) {
            $configured = getenv('SYMSVEL_PHP_CLI', true);
            $phpCli = is_string($configured) && $configured !== ''
                ? $configured
                : (PHP_SAPI === 'fpm-fcgi' && PHP_OS_FAMILY === 'Darwin' && is_executable(PHP_BINDIR.'/php')
                    ? PHP_BINDIR.'/php' : (new PhpExecutableFinder())->find(false));
        }
        if (!is_string($phpCli) || !str_starts_with($phpCli, '/')) {
            throw self::unavailable();
        }
        $executable = realpath($phpCli);
        $entryPoint = realpath(dirname(__DIR__,2).'/bin/image-worker.php');
        if ($executable === false || $entryPoint === false) {
            throw self::unavailable();
        }

        // Standard Composer loader location also supports custom vendor-dir.
        // Explicit canonical autoload path can be supplied for other layouts.
        if ($autoload === null) {
            $loader = (new \ReflectionClass(ClassLoader::class))->getFileName();
            if ($loader === false) {
                throw self::unavailable();
            }
            $autoload = dirname($loader,2).'/autoload.php';
        }
        if (!str_starts_with($autoload,'/') || basename($autoload) !== 'autoload.php') {
            throw self::unavailable();
        }
        $canonical = realpath($autoload);
        if ($canonical === false || basename($canonical) !== 'autoload.php' || !is_file($canonical) || !is_readable($canonical)) {
            throw self::unavailable();
        }
        $this->autoload = $canonical;
        $this->supervisor = new ImageWorkerSupervisor($executable,$entryPoint,$timeoutSeconds);
    }

    /** Explicit bootstrap check under the actual minimal child environment. */
    public function qualify(): void
    {
        $this->supervisor->run([$this->autoload,'probe']);
    }

    public function preflight(
        PreparedUpload $source,
        ImagePolicy $policy,
        string $revision,
        ImageUsage $usage,
        ?int $businessMaxBytes = null,
    ): ImagePreflight {
        $configuration = $this->configuration($source,$policy,$revision,$usage,$businessMaxBytes,'preflight',false,'-');
        $workspace = $this->execute($source,$policy,$businessMaxBytes,$configuration);
        $report = $workspace->collectPreflight($source,$policy,$revision,$this->budget,$this->maxOutputBytes,$usage,$businessMaxBytes);
        $workspace->cleanup();

        return $report;
    }

    /**
     * Reconstruct a previously retained server-side receipt without launching
     * another preflight process. Generation still independently validates
     * the real bytes, orientation, dimensions and fingerprint in the worker.
     */
    public function restoreConfirmation(
        PreparedUpload $source, ImagePolicy $policy, string $revision, ImageUsage $usage,
        ImageImportConfirmation $receipt, ?int $businessMaxBytes = null,
    ): ImagePreflight {
        $current = ImagePreflight::forDimensions(
            $source,$policy,$revision,$this->budget,$this->maxOutputBytes,$usage,
            $receipt->width,$receipt->height,$businessMaxBytes,
        );
        $receipt->assertReport($current);
        return $current;
    }

    /**
     * Caller MUST provide a server-retained preflight and current trusted
     * policy/authorization. A boolean alone is never permission to upload.
     *
     * @return array<string,PreparedUpload> Caller owns all returned snapshots.
     */
    public function generate(
        PreparedUpload $source,
        ImagePolicy $policy,
        string $revision,
        ImageUsage $usage,
        ImagePreflight $expected,
        bool $confirmed,
        ?int $businessMaxBytes = null,
    ): array {
        // Reject stale configuration before allocating a workspace. The
        // child independently recalculates geometry from actual bytes again.
        $current = ImagePreflight::forDimensions(
            $source,$policy,$revision,$this->budget,$this->maxOutputBytes,$usage,
            $expected->width,$expected->height,$businessMaxBytes,
        );
        $current->assertCurrent($expected->fingerprint());
        $current->plan->assertConfirmed($confirmed);
        $configuration = $this->configuration($source,$policy,$revision,$usage,$businessMaxBytes,'generate',$confirmed,$expected->fingerprint());
        $workspace = $this->execute($source,$policy,$businessMaxBytes,$configuration);
        $outputs = $workspace->collectResult($source,$policy,$current->plan,$confirmed,$this->maxOutputBytes);
        try {
            $workspace->cleanup();
            return $outputs;
        } catch (\Throwable $error) {
            foreach ($outputs as $output) {
                $output->close();
            }
            throw $error;
        }
    }

    /**
     * @internal Produce exactly one re-encoded original-size representation
     * for a trusted historical plan with an original-reference slot.
     * Same worker, limits, lock, source/fingerprint and manifest checks.
     * Returns a private temporary snapshot, never publishes or persists it.
     * No additional preflight process: dimensions come from the retained
     * generation; the child independently rederives them from actual bytes.
     */
    public function encodePublicOriginal(
        PreparedUpload $source,ImagePolicy $policy,string $revision,ImageUsage $usage,
        int $width,int $height,bool $confirmed,?int $businessMaxBytes = null,
    ): PreparedUpload {
        $current = ImagePreflight::forDimensions(
            $source,$policy,$revision,$this->budget,$this->maxOutputBytes,$usage,$width,$height,$businessMaxBytes,
        );
        $expected = $current->plan->publicOriginalRepresentation($confirmed);
        $configuration = $this->configuration($source,$policy,$revision,$usage,$businessMaxBytes,
            'public_original',$confirmed,$current->fingerprint());
        $workspace = $this->execute($source,$policy,$businessMaxBytes,$configuration);
        $outputs = $workspace->collectResult($source,$policy,$expected,$confirmed,$this->maxOutputBytes);
        try {
            $workspace->cleanup();
            return $outputs[array_key_first($expected->variants)];
        } catch (\Throwable $error) {
            foreach ($outputs as $output) { $output->close(); }
            throw $error;
        }
    }

    private function configuration(
        PreparedUpload $source, ImagePolicy $policy, string $revision, ImageUsage $usage,
        ?int $businessMaxBytes, string $mode, bool $confirmed, string $fingerprint,
    ): string {
        return ImageWorkerRequest::encodeFor(
            $source,$policy,$revision,$usage,$this->budget,$this->limits,$this->maxOutputBytes,
            $businessMaxBytes,$mode,$confirmed,$fingerprint,
        );
    }

    private function execute(
        PreparedUpload $source, ImagePolicy $policy, ?int $businessMaxBytes, string $configuration,
    ): ImageWorkerWorkspace {
        $workspace = ImageWorkerWorkspace::stage(
            $this->storageRoot,$source,min($policy->maxBytes,$businessMaxBytes ?? $policy->maxBytes),
        );
        try {
            $this->supervisor->run([$this->autoload,$this->storageRoot,$workspace->directory(),$configuration]);
        } catch (ImageWorkerRejected $error) {
            // Canonical refusal confirms child termination and no output.
            $workspace->cleanup();
            throw $error;
        } catch (\RuntimeException $error) {
            if ($error->getMessage() === 'documents.upload.image_processing_busy') {
                $workspace->cleanup();
            }
            // Preserve evidence on ambiguous failure, timeout, invalid result
            // or failed cleanup. Durable reconciliation is a separate lot.
            throw $error;
        }

        return $workspace;
    }

    private static function unavailable(): \RuntimeException
    {
        return new \RuntimeException('documents.upload.image_worker_failed');
    }
}

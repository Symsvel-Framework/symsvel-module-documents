<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/**
 * @internal Linux and Darwin CLI worker limits. Class name preserved for callers.
 *
 * Irreversibly reduces process-wide limits. Call exactly once in a fresh,
 * dedicated child before untrusted parsing or raster allocation. If any step
 * fails, the child MUST terminate without doing work. Never use in FPM, a
 * persistent worker, the caller's CLI process or as a security sandbox.
 */
final readonly class LinuxImageWorkerLimits
{
    public function __construct(
        public int $addressSpaceBytes,
        public int $cpuSeconds,
        public int $wallSeconds,
        public int $fileBytes,
    ) {
        if (min($addressSpaceBytes, $cpuSeconds, $wallSeconds, $fileBytes) < 1
            || $wallSeconds > 86400) {
            throw new \InvalidArgumentException('documents.upload.image_worker_limits_unavailable');
        }
    }

    /** @return array{addressSpaceBytes:int,cpuSeconds:int,fileBytes:int,wallSeconds:int} */
    public function install(): array
    {
        if (!in_array(PHP_OS_FAMILY, ['Linux', 'Darwin'], true) || PHP_SAPI !== 'cli'
            || !function_exists('posix_getrlimit') || !function_exists('posix_setrlimit')
            || !function_exists('pcntl_signal') || !function_exists('pcntl_signal_get_handler')
            || !function_exists('pcntl_sigprocmask') || !function_exists('pcntl_alarm')
            || !defined('POSIX_RLIMIT_AS') || !defined('POSIX_RLIMIT_CPU')
            || !defined('POSIX_RLIMIT_FSIZE') || !defined('POSIX_RLIMIT_CORE')) {
            throw self::unavailable();
        }

        // Do not replace a caller's signal handler. The default action for
        // SIGALRM terminates the child even when PHP cannot dispatch callbacks.
        if (pcntl_signal_get_handler(SIGALRM) !== SIG_DFL
            || !pcntl_signal(SIGALRM, SIG_DFL)
            || !pcntl_sigprocmask(SIG_UNBLOCK, [SIGALRM])) {
            throw self::unavailable();
        }

        $limits = [
            'addressSpaceBytes' => [POSIX_RLIMIT_AS, $this->addressSpaceBytes],
            'cpuSeconds' => [POSIX_RLIMIT_CPU, $this->cpuSeconds],
            'fileBytes' => [POSIX_RLIMIT_FSIZE, $this->fileBytes],
        ];
        $effective = [];
        foreach ($limits as $name => [$resource, $requested]) {
            $effective[$name] = $resource === POSIX_RLIMIT_AS && PHP_OS_FAMILY === 'Darwin'
                ? DarwinAddressSpace::install($requested)
                : $this->lower($resource, $requested, false);
        }
        $this->lower(POSIX_RLIMIT_CORE, 0, true);

        // A pre-existing alarm violates the fresh-process contract. Never
        // extend it; abort admission. All installed limits remain in force.
        $previous = pcntl_alarm($this->wallSeconds);
        if ($previous !== 0) {
            pcntl_alarm(min($previous, $this->wallSeconds));
            throw self::unavailable();
        }
        $effective['wallSeconds'] = $this->wallSeconds;

        return $effective;
    }

    private function lower(int $resource, int $requested, bool $zeroAllowed): int
    {
        $current = @posix_getrlimit($resource);
        if (!is_array($current) || count($current) !== 2) {
            throw self::unavailable();
        }
        $effective = $requested;
        foreach ($current as $value) {
            if ($value === 'unlimited') {
                continue;
            }
            if (!is_int($value) || $value < 0) {
                throw self::unavailable();
            }
            // Never raise an inherited soft OR hard limit.
            $effective = min($effective, $value);
        }
        if ((!$zeroAllowed && $effective === 0)
            || !@posix_setrlimit($resource, $effective, $effective)
            || @posix_getrlimit($resource) !== [$effective, $effective]) {
            throw self::unavailable();
        }
        return $effective;
    }

    private static function unavailable(): \RuntimeException
    {
        return new \RuntimeException('documents.upload.image_worker_limits_unavailable');
    }
}

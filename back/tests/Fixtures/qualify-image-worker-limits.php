<?php

declare(strict_types=1);

// Dedicated POSIX QA child. Never an upload or HTTP entry point.
use SymSvel\Module\Documents\Image\ImageProcessingLock;
use SymSvel\Module\Documents\Image\LinuxImageWorkerLimits;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$root = $argv[1] ?? '';
$mode = $argv[2] ?? '';
if (!in_array($mode, ['normal', 'inherited', 'memory', 'cpu', 'wall', 'file', 'prior-alarm'], true)) {
    exit(90);
}
if ($mode === 'prior-alarm') {
    pcntl_alarm(5);
}
try {
    $limits = new LinuxImageWorkerLimits(
        512 * 1024 * 1024,
        $mode === 'cpu' ? 1 : 8,
        $mode === 'wall' ? 1 : 12,
        $mode === 'file' ? 1024 * 1024 : 16 * 1024 * 1024,
    );
    $effective = $limits->install();
} catch (RuntimeException $error) {
    if ($mode === 'prior-alarm' && $error->getMessage() === 'documents.upload.image_worker_limits_unavailable') {
        echo "QA_PRIOR_ALARM_REJECTED\n";
        exit(0);
    }
    throw $error;
}
if ($mode === 'prior-alarm') {
    exit(91);
}

(new ImageProcessingLock($root))->run(static function () use ($root, $mode, $effective): void {
    echo 'QA_WORKER_STARTED ', $mode, PHP_EOL;
    fflush(STDOUT);
    if ($mode === 'normal' || $mode === 'inherited') {
        $expected = $mode === 'inherited' ? 384 * 1024 * 1024 : 512 * 1024 * 1024;
        if (PHP_OS_FAMILY === 'Darwin') $expected = $effective['addressSpaceBytes'];
        if ($effective['addressSpaceBytes'] !== $expected
            || posix_getrlimit(POSIX_RLIMIT_AS) !== [$expected, $expected]
            || posix_getrlimit(POSIX_RLIMIT_CORE) !== [0,0]
            || posix_getrlimit(POSIX_RLIMIT_CPU) !== [$effective['cpuSeconds'], $effective['cpuSeconds']]
            || posix_getrlimit(POSIX_RLIMIT_FSIZE) !== [$effective['fileBytes'], $effective['fileBytes']]) {
            exit(92);
        }
        echo "QA_WORKER_COMPLETED\n";
        return;
    }
    if ($mode === 'memory') {
        $bytes = str_repeat('x', 768 * 1024 * 1024);
        echo strlen($bytes), PHP_EOL;
    } elseif ($mode === 'cpu') {
        while (true) {
            hash('sha256', 'worker CPU qualification');
        }
    } elseif ($mode === 'wall') {
        sleep(20);
    } elseif ($mode === 'file') {
        $stream = fopen($root.'/system/test-output', 'xb');
        if ($stream === false) {
            exit(93);
        }
        $bytes = fwrite($stream, str_repeat('x', 2 * 1024 * 1024));
        fclose($stream);
        // Linux may report a partial write before the next write signals
        // SIGXFSZ. Check the effective bound without depending on the signal.
        if (is_int($bytes) && $bytes <= 1024 * 1024
            && filesize($root.'/system/test-output') <= 1024 * 1024) {
            echo "QA_FILE_LIMIT_ENFORCED\n";
            exit(94);
        }
    }

    // Reaching here in a negative test means the protection did not act.
    echo "QA_UNEXPECTED_COMPLETION\n";
});

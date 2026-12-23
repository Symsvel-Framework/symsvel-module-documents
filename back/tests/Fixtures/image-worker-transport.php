<?php

declare(strict_types=1);

// Synthetic worker, not a production entry point.
use SymSvel\Module\Documents\Image\ImageProcessingLock;
use SymSvel\Module\Documents\Image\ImageWorkerSupervisor;
use SymSvel\Module\Documents\Image\ImageWorkerRejection;
use SymSvel\Module\Documents\Image\LinuxImageWorkerLimits;

require dirname(__DIR__, 3).'/vendor/autoload.php';

[$script, $id, $root, $mode] = $argv;
(new LinuxImageWorkerLimits(512*1024*1024, 8, 12, 16*1024*1024))->install();

try {
    (new ImageProcessingLock($root))->run(static function () use ($id, $mode, $root): void {
        if ($mode === 'environment') {
            // Inspect the actual process, not merely the Process options.
            // PHP may populate server metadata itself; the OS environment
            // must only contain the two explicit, non-secret values.
            $env = getenv();
            // CoreFoundation can add this process-local metadata even under env -i.
            if (PHP_OS_FAMILY === 'Darwin' && isset($env['__CF_USER_TEXT_ENCODING'])
                && preg_match('/\A0x[0-9a-f]{1,16}:0x[0-9a-f]{1,8}:0x[0-9a-f]{1,8}\z/iD', $env['__CF_USER_TEXT_ENCODING'])) {
                unset($env['__CF_USER_TEXT_ENCODING']);
            }
            ksort($env);
            if ($env !== ['LC_ALL'=>'C','TZ'=>'UTC']
                || getcwd() !== __DIR__
                || ini_get('auto_prepend_file') !== ''
                || ini_get('auto_append_file') !== '') {
                exit(96);
            }
            foreach (['SYMSVEL_QA_OS_SECRET','SYMSVEL_QA_ENV_SECRET','SYMSVEL_QA_SERVER_SECRET','SYMSVEL_QA_LOCAL_SECRET'] as $name) {
                if (getenv($name) !== false || isset($_ENV[$name]) || isset($_SERVER[$name])) {
                    exit(97);
                }
            }
        } elseif ($mode === 'timeout') {
            sleep(10);
        } elseif ($mode === 'flood') {
            while (true) {
                echo str_repeat('x', 8192);
                fflush(STDOUT);
            }
        } elseif ($mode === 'signal') {
            posix_kill(getmypid(), SIGKILL);
        } elseif ($mode === 'wrong-id') {
            echo ImageWorkerSupervisor::reply(str_repeat('0', 32), 'ok');
            exit(0);
        } elseif ($mode === 'partial') {
            echo substr(ImageWorkerSupervisor::reply($id, 'ok'), 0, -3);
            exit(0);
        } elseif ($mode === 'extra') {
            echo "unexpected\n";
        } elseif ($mode === 'stderr') {
            fwrite(STDERR, 'synthetic diagnostic');
        } elseif ($mode === 'nonzero') {
            echo ImageWorkerSupervisor::reply($id, 'ok');
            exit(2);
        } elseif ($mode === 'empty') {
            exit(0);
        } elseif ($mode === 'rejected' || $mode === 'rejected-wrong-exit' || $mode === 'rejected-wrong-id'
            || $mode === 'rejected-stderr' || $mode === 'rejected-unknown' || $mode === 'rejected-duplicate') {
            $reply = ImageWorkerSupervisor::replyRejected(
                $mode === 'rejected-wrong-id' ? str_repeat('0', 32) : $id,
                ImageWorkerRejection::ConfirmationRequired,
            );
            if ($mode === 'rejected-stderr') {
                fwrite(STDERR, 'private synthetic diagnostic');
            } elseif ($mode === 'rejected-unknown') {
                $reply = str_replace(ImageWorkerRejection::ConfirmationRequired->value, 'private diagnostic', $reply);
            } elseif ($mode === 'rejected-duplicate') {
                $reply = str_replace('"version":1', '"version":1,"version":1', $reply);
            }
            echo $reply;
            exit($mode === 'rejected-wrong-exit' ? 0 : 65);
        } elseif ($mode === 'busy-forged') {
            echo ImageWorkerSupervisor::reply($id, 'busy');
            exit(0);
        } elseif ($mode !== 'normal') {
            exit(91);
        }
    });
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'documents.upload.image_processing_busy') {
        throw $error;
    }
    echo ImageWorkerSupervisor::reply($id, 'busy');
    exit(75);
}
// Acknowledgement only after work and lock identity verification finish.
echo ImageWorkerSupervisor::reply($id, 'ok');

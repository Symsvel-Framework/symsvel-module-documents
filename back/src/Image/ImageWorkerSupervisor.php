<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * @internal POSIX worker transport, not a publication contract.
 * Both executable paths and all arguments are trusted server inputs.
 * No shell, no request-derived executable, no deferred work or descendants.
 * The child is responsible for installing its limits and owning its lock.
 */
final readonly class ImageWorkerSupervisor
{
    private const MAX_OUTPUT_BYTES = 8192;

    public function __construct(
        private string $phpCli,
        private string $entryPoint,
        private int $timeoutSeconds,
    ) {
        if (!in_array(PHP_OS_FAMILY, ['Linux', 'Darwin'], true) || $timeoutSeconds < 1 || $timeoutSeconds > 86400
            || !str_starts_with($phpCli, '/') || !is_file($phpCli) || !is_executable($phpCli)
            || !str_starts_with($entryPoint, '/') || !is_file($entryPoint) || !is_readable($entryPoint)) {
            throw new \RuntimeException('documents.upload.image_worker_failed');
        }
    }

    /** @param list<string> $arguments Trusted internal arguments only. */
    public function run(array $arguments): void
    {
        if (!array_is_list($arguments)) {
            throw new \InvalidArgumentException('documents.upload.image_worker_failed');
        }
        foreach ($arguments as $argument) {
            if (!is_string($argument) || str_contains($argument, "\0")) {
                throw new \InvalidArgumentException('documents.upload.image_worker_failed');
            }
        }
        $id = bin2hex(random_bytes(16));
        // Explicit false entries suppress Symfony Process's default
        // environment merge. Absolute executable/script paths do not need
        // the parent's PATH, HOME, PHP_INI_SCAN_DIR or application secrets.
        $process = new Process(
            [$this->phpCli, '-d', 'auto_prepend_file=', '-d', 'auto_append_file=', $this->entryPoint, $id, ...$arguments],
            dirname($this->entryPoint),
            self::workerEnvironment(),
        );
        $process->setTimeout($this->timeoutSeconds);
        // Stream output into a tiny bounded buffer rather than Symfony's
        // normal output storage. Never forward worker diagnostics to users.
        $process->disableOutput();
        $stdout = '';
        $stderr = false;
        $received = 0;
        try {
            $exit = $process->run(static function (string $type, string $chunk) use (&$stdout, &$stderr, &$received): void {
                $length = strlen($chunk);
                if ($length > self::MAX_OUTPUT_BYTES - $received) {
                    throw new \RuntimeException('documents.upload.image_worker_failed');
                }
                $received += $length;
                if ($type === Process::ERR) {
                    $stderr = $stderr || $length > 0;
                } else {
                    $stdout .= $chunk;
                }
            });
        } catch (ProcessTimedOutException $error) {
            throw new \RuntimeException('documents.upload.image_worker_timeout', 0, $error);
        } catch (\Throwable $error) {
            throw new \RuntimeException('documents.upload.image_worker_failed', 0, $error);
        } finally {
            // Callback exceptions must not leave the direct child running.
            // Child-owned limits/lock remain necessary if the parent dies.
            $process->stop(0);
        }

        if (!$stderr && $exit === 75 && $stdout === self::reply($id, 'busy')) {
            throw new \RuntimeException('documents.upload.image_processing_busy');
        }
        if (!$stderr && $exit === 65) {
            foreach (ImageWorkerRejection::cases() as $reason) {
                if ($stdout === self::replyRejected($id, $reason)) {
                    throw new ImageWorkerRejected($reason);
                }
            }
        }
        if ($stderr || $exit !== 0 || $stdout !== self::reply($id, 'ok')) {
            throw new \RuntimeException('documents.upload.image_worker_failed');
        }
    }

    /**
     * @return array<string,string|false>
     * No application or request environment inheritance. Do not mutate the
     * parent process or rely on a list of known secret names. This is not
     * filesystem/identity isolation; the trusted PHP installation still
     * controls extension loading and the worker can read accessible files.
     */
    private static function workerEnvironment(): array
    {
        $environment = [];
        foreach ([getenv(), getenv(null, true), $_ENV, $_SERVER] as $source) {
            if (!is_array($source)) {
                throw new \RuntimeException('documents.upload.image_worker_failed');
            }
            foreach (array_keys($source) as $key) {
                if (is_string($key)) {
                    $environment[$key] = false;
                }
            }
        }
        $environment['LC_ALL'] = 'C';
        $environment['TZ'] = 'UTC';

        return $environment;
    }

    /** Canonical functional refusal, with no free-form diagnostic text. */
    public static function replyRejected(string $id, ImageWorkerRejection $reason): string
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/D', $id)) {
            throw new \InvalidArgumentException('documents.upload.image_worker_failed');
        }
        return json_encode(['version'=>1,'id'=>$id,'status'=>'rejected','reason'=>$reason->value], JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * Canonical, versioned acknowledgement. Exact bytes are checked to
     * reject duplicate keys, trailing data and unsolicited fields.
     * This acknowledges transport completion ONLY, not generated files.
     */
    public static function reply(string $id, string $status): string
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/D', $id) || !in_array($status, ['ok', 'busy'], true)) {
            throw new \InvalidArgumentException('documents.upload.image_worker_failed');
        }
        return json_encode(['version'=>1,'id'=>$id,'status'=>$status], JSON_THROW_ON_ERROR)."\n";
    }
}

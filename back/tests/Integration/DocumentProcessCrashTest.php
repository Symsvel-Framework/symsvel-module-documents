<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Recovery\DocumentRecovery;
use SymSvel\Module\Documents\Recovery\RecoveryStatus;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Module\Documents\Storage\StorageOperatorInterface;
use SymSvel\Module\Documents\Storage\StorageSpace;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;
use SymSvel\Module\Documents\Storage\StorageWriteResult;
use SymSvel\Module\Documents\UploadPolicy;

final class DocumentProcessCrashTest extends TestCase
{
    public static function boundaries(): iterable
    {
        yield 'creation before publication' => ['before-write'];
        yield 'creation after publication' => ['after-write'];
        yield 'public creation during staging' => ['mid-write'];
        yield 'deletion before unlink' => ['before-delete'];
        yield 'deletion after unlink' => ['after-delete'];
    }

    #[DataProvider('boundaries')]
    public function testProcessKilledAtDocumentBoundary(string $boundary): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            if ('true' === getenv('GITHUB_ACTIONS')) {
                self::fail('CI requires pcntl and posix for real process crash tests.');
            }
            self::markTestSkipped('Real SIGKILL tests require pcntl and posix.');
        }

        $root = sys_get_temp_dir().'/symsvel-document-crash-'.bin2hex(random_bytes(16));
        self::assertTrue(mkdir($root, 0700));
        $connection = null;
        try {
            $volume = $root.'/storage';
            self::assertTrue(mkdir($volume, 0700));
            $connection = DatabaseFixture::connect($root.'/fixture.sqlite');
            DatabaseFixture::migrate($connection);
            $repository = new DocumentRepository($connection);
            $storage = new LocalStorageOperator($volume);
            $service = self::service($repository, $storage);
            $unrelated = self::store($service, 'unrelated.txt');
            $deleting = str_ends_with($boundary, 'delete');
            $target = $deleting ? self::store($service, 'target.txt') : null;
            $midWrite = 'mid-write' === $boundary;
            $visibility = $midWrite ? DocumentVisibility::PUBLIC : DocumentVisibility::PRIVATE;
            $payload = $midWrite ? str_repeat("Example text.\n", 65536) : 'Example text.';

            // Do not share an open PDO socket/SQLite handle across fork.
            $connection->close();
            $pid = pcntl_fork();
            self::assertGreaterThanOrEqual(0, $pid, 'Unable to fork crash-test worker.');
            if (0 === $pid) {
                try {
                    self::configureConnection($connection);
                    $worker = self::service(new DocumentRepository($connection), new CrashBoundaryStorage($storage, $boundary, $volume));
                    if ($deleting) {
                        $worker->delete($target->id);
                    } else {
                        self::store($worker, 'target.txt', $visibility, $payload);
                    }
                } catch (\Throwable) {
                    // A normal exception is not the expected abrupt termination.
                    exit(91);
                }
                exit(92);
            }
            self::waitForKilledChild($pid);

            // Reconnect only after the actual child is dead; fresh services
            // inspect durable metadata and physical bytes, not child memory.
            self::configureConnection($connection);
            $repository = new DocumentRepository($connection);
            $service = self::service($repository, $storage);
            $recovery = new DocumentRecovery($repository, $storage);
            if ($deleting) {
                self::assertNotNull($target);
                self::assertNull($service->find($target->id));
                self::assertSame([$target->id], $recovery->deletionIds());
                self::assertSame([], $recovery->pendingIds());
                if ('before-delete' === $boundary) {
                    self::assertSame(RecoveryStatus::PRESENT, $recovery->inspectDeletion($target->id));
                    self::assertSame('Example text.', file_get_contents($volume.'/private/'.$target->storageKey));
                    $recovery->resumeDeletion($target->id);
                } else {
                    self::assertSame(RecoveryStatus::NOT_VISIBLE, $recovery->inspectDeletion($target->id));
                    self::assertFileDoesNotExist($volume.'/private/'.$target->storageKey);
                    // Explicit absence confirmation on a known test-owned volume.
                    $recovery->acknowledgeConfirmedMissingDeletion($target->id);
                }
                self::assertSame([], $recovery->deletionIds());
                self::assertFalse($storage->exists(StorageSpace::PRIVATE, $target->storageKey));
            } else {
                $ids = $recovery->pendingIds();
                self::assertCount(1, $ids);
                self::assertSame([], $recovery->deletionIds());
                $id = $ids[0];
                $pending = $repository->findPending($id);
                self::assertNotNull($pending);
                self::assertNull($service->find($id));
                self::assertSame($visibility, $pending->visibility);
                if ('before-write' === $boundary || $midWrite) {
                    self::assertSame(RecoveryStatus::NOT_VISIBLE, $recovery->inspectCreation($id));
                    self::assertFileDoesNotExist($volume.'/'.$visibility->value.'/'.$pending->storageKey);
                    if ($midWrite) {
                        $staging = glob($volume.'/.documents-*.tmp');
                        self::assertIsArray($staging);
                        self::assertCount(1, $staging);
                        $partial = $staging[0];
                        clearstatcache(true, $partial);
                        self::assertFalse(is_link($partial));
                        self::assertSame(0600, fileperms($partial) & 0777);
                        $length = filesize($partial);
                        self::assertGreaterThan(0, $length);
                        self::assertLessThan(strlen($payload), $length);
                        self::assertSame(substr($payload, 0, $length), file_get_contents($partial));
                        self::assertSame(strlen($payload), $pending->size);
                        self::assertSame(hash('sha256', $payload), $pending->sha256);
                        self::assertSame(['.', '..'], scandir($volume.'/public'));
                    }
                    $recovery->discardConfirmedMissingCreation($id);
                    self::assertNull($service->find($id));
                    if ($midWrite) {
                        // Acknowledging a missing final file must not sweep
                        // abandoned staging data. It requires separate review.
                        self::assertFileExists($partial);
                        self::assertSame(substr($payload, 0, $length), file_get_contents($partial));
                        self::assertSame(['.', '..'], scandir($volume.'/public'));
                    }
                } else {
                    self::assertSame(RecoveryStatus::VERIFIED, $recovery->inspectCreation($id));
                    $recovery->recoverCreation($id);
                    self::assertEquals($pending, $service->find($id));
                    self::assertSame('Example text.', file_get_contents($volume.'/private/'.$pending->storageKey));
                }
                self::assertSame([], $recovery->pendingIds());
            }

            self::assertEquals($unrelated, $service->find($unrelated->id));
            self::assertSame('Example text.', file_get_contents($volume.'/private/'.$unrelated->storageKey));
        } finally {
            try {
                if (null !== $connection) {
                    DatabaseFixture::close($connection);
                }
            } finally {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST,
                );
                foreach ($iterator as $entry) {
                    $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
                }
                rmdir($root);
            }
        }
    }

    private static function configureConnection(Connection $connection): void
    {
        // The DBAL wrapper reconnects; SQLite foreign keys are per connection.
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $connection->executeStatement('PRAGMA foreign_keys = ON');
        }
    }

    private static function service(DocumentRepository $repository, StorageOperatorInterface $storage): DocumentService
    {
        return new DocumentService($repository, $storage, new StorageUrlResolver('https://cdn.example.test'));
    }

    private static function store(
        DocumentService $service,
        string $name,
        DocumentVisibility $visibility = DocumentVisibility::PRIVATE,
        string $payload = 'Example text.',
    ): Document {
        $source = fopen('php://temp', 'w+b');
        fwrite($source, $payload);
        rewind($source);
        try {
            return $service->store($source, $name, $visibility, new UploadPolicy(max(1024, strlen($payload)), ['text/plain' => 'txt']));
        } finally {
            fclose($source);
        }
    }

    private static function waitForKilledChild(int $pid): void
    {
        $deadline = hrtime(true) + 30_000_000_000;
        do {
            $result = pcntl_waitpid($pid, $status, WNOHANG);
            if ($result === $pid) {
                self::assertTrue(pcntl_wifsignaled($status), 'Worker exited normally rather than being killed.');
                self::assertSame(SIGKILL, pcntl_wtermsig($status));
                return;
            }
            if ($result === -1) {
                self::fail('Unable to reap crash-test worker.');
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);

        posix_kill($pid, SIGKILL);
        pcntl_waitpid($pid, $status);
        self::fail('Crash-test worker did not reach its boundary within 30 seconds.');
    }
}

/** Test-only decorator: stop the worker precisely at a real storage boundary. */
final class CrashBoundaryStorage implements StorageOperatorInterface
{
    public function __construct(
        private readonly StorageOperatorInterface $inner,
        private readonly string $boundary,
        private readonly string $volume,
    ) {
    }

    public function write(StorageSpace $space, string $key, mixed $source): StorageWriteResult
    {
        if ('before-write' === $this->boundary) {
            self::kill();
        }
        if ('mid-write' === $this->boundary) {
            $stat = fstat($source);
            if (false === $stat || $stat['size'] <= 65536
                || !stream_filter_register('symsvel.test.crash-during-staging', CrashDuringStagingFilter::class)
                || false === stream_filter_append($source, 'symsvel.test.crash-during-staging', STREAM_FILTER_READ, [
                    'volume' => $this->volume,
                    'size' => $stat['size'],
                ])) {
                throw new \RuntimeException('Unable to prepare staging crash fixture.');
            }
        }
        $result = $this->inner->write($space, $key, $source);
        if ('after-write' === $this->boundary) {
            self::kill();
        }

        return $result;
    }

    public function delete(StorageSpace $space, string $key): bool
    {
        if ('before-delete' === $this->boundary) {
            self::kill();
        }
        $deleted = $this->inner->delete($space, $key);
        if ($deleted && 'after-delete' === $this->boundary) {
            self::kill();
        }

        return $deleted;
    }

    public function openRead(StorageSpace $space, string $key): mixed
    {
        return $this->inner->openRead($space, $key);
    }

    public function exists(StorageSpace $space, string $key): bool
    {
        return $this->inner->exists($space, $key);
    }

    private static function kill(): never
    {
        posix_kill(posix_getpid(), SIGKILL);
        // Failing to deliver SIGKILL must not masquerade as success.
        exit(93);
    }
}

/**
 * Test-only source filter. Do not interrupt until actual staging bytes are
 * observable on disk. A successful write or ordinary exception fails the
 * parent's SIGKILL assertion instead of giving a false positive.
 */
final class CrashDuringStagingFilter extends \php_user_filter
{
    public function filter($in, $out, &$consumed, bool $closing): int
    {
        $paths = glob($this->params['volume'].'/.documents-*.tmp');
        if (is_array($paths) && 1 === count($paths)) {
            clearstatcache(true, $paths[0]);
            $size = filesize($paths[0]);
            if (false !== $size && $size > 0 && $size < $this->params['size']) {
                posix_kill(posix_getpid(), SIGKILL);
                exit(94);
            }
        }

        while ($bucket = stream_bucket_make_writeable($in)) {
            $consumed += $bucket->datalen;
            stream_bucket_append($out, $bucket);
        }

        return PSFS_PASS_ON;
    }
}

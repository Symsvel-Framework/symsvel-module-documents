<?php

declare(strict_types=1);

use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Module\Documents\Storage\StorageSpace;

// Only the actual storage source files are copied into the test-owned,
// readable fixture directory. No dependency or production configuration.
require __DIR__.'/code/DocumentVisibility.php';
foreach (['StorageSpace', 'StoragePathResolver', 'StorageWriteResult', 'StorageOperatorInterface', 'LocalStorageOperator'] as $name) {
    require __DIR__.'/code/Storage/'.$name.'.php';
}

function ensure(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

if ($argc !== 3 || !function_exists('posix_geteuid') || posix_geteuid() === 0) {
    throw new RuntimeException('An unprivileged fixture identity is required.');
}

$root = $argv[1];
$mode = $argv[2];
$key = 'nested/asset.txt';
$payload = "Document identity fixture\n";

function writeFixture(LocalStorageOperator $storage, StorageSpace $space, string $key, string $payload): void
{
    $source = fopen('php://temp', 'w+b');
    fwrite($source, $payload);
    rewind($source);
    try {
        $result = $storage->write($space, $key, $source);
        ensure($result->size === strlen($payload) && $result->sha256 === hash('sha256', $payload), 'Incorrect stored metadata.');
    } finally {
        fclose($source);
    }
}

switch ($mode) {
    case 'denied-writer':
        $storage = new LocalStorageOperator($root);
        foreach (StorageSpace::cases() as $space) {
            try {
                writeFixture($storage, $space, $key, $payload);
                throw new LogicException('A non-owner unexpectedly wrote to '.$space->value);
            } catch (RuntimeException $error) {
                ensure($error->getMessage() === 'documents.storage.write_failed', 'Unexpected denial: '.$error->getMessage());
            }
        }
        break;

    case 'write':
    case 'write-acl':
        umask(0022);
        $storage = new LocalStorageOperator($root);
        foreach (StorageSpace::cases() as $space) {
            writeFixture($storage, $space, $key, $payload);
            $path = $root.'/'.$space->value.'/'.$key;
            ensure((fileperms(dirname($path)) & 0777) === ($space === StorageSpace::PUBLIC ? 0755 : 0700), 'Unexpected directory mode.');
            ensure((fileperms($path) & 0777) === ($space === StorageSpace::PUBLIC ? 0644 : 0600), 'Unexpected file mode.');
            ensure(fileowner($path) === posix_geteuid(), 'Unexpected file owner.');
        }
        // A restrictive umask can prevent static public reads through newly
        // created directories, despite the final file being mode 0644.
        if ($mode === 'write') {
            umask(0077);
            writeFixture($storage, StorageSpace::PUBLIC, 'restrictive/asset.txt', $payload);
            ensure((fileperms($root.'/public/restrictive') & 0777) === 0700, 'Restrictive umask not reproduced.');
        }
        break;

    case 'reader':
        ensure(@file_get_contents($root.'/public/'.$key) === $payload, 'Public media reader cannot read public bytes.');
        ensure(@scandir($root) === false, 'Reader can list the staging root.');
        foreach (['private', 'system'] as $space) {
            ensure(@scandir($root.'/'.$space) === false, 'Reader can list '.$space);
            ensure(@file_get_contents($root.'/'.$space.'/'.$key) === false, 'Reader can read '.$space);
        }
        ensure(@file_get_contents($root.'/public/restrictive/asset.txt') === false, 'Restrictive umask did not block public reader.');
        foreach ([$root, $root.'/public', $root.'/public/nested', $root.'/private', $root.'/system'] as $directory) {
            ensure(@file_put_contents($directory.'/unauthorized.txt', 'denied') === false, 'Reader can create files in '.$directory);
        }
        ensure(@file_put_contents($root.'/public/'.$key, 'overwrite') === false, 'Reader can overwrite published media.');
        ensure(@unlink($root.'/public/'.$key) === false, 'Reader can remove published media.');
        break;

    case 'acl-peer':
        // Both identities have rwx on the top-level volume. Inherited
        // ACL entries alone do not guarantee effective rights on children.
        foreach ([$root, $root.'/public', $root.'/private', $root.'/system'] as $directory) {
            ensure(is_writable($directory), 'Peer lacks the granted top-level write ACL.');
        }
        ensure(@file_get_contents($root.'/public/'.$key) === $payload, 'Peer cannot read public bytes.');
        foreach (['private', 'system'] as $space) {
            ensure(@scandir($root.'/'.$space.'/nested') === false, 'Protected descendant is accessible to peer.');
            ensure(@file_get_contents($root.'/'.$space.'/'.$key) === false, 'Protected file is accessible to peer.');
        }
        foreach (StorageSpace::cases() as $space) {
            ensure(@file_put_contents($root.'/'.$space->value.'/nested/peer.txt', 'denied') === false, 'Peer can write in masked descendant.');
            ensure(@unlink($root.'/'.$space->value.'/'.$key) === false, 'Peer can remove file in masked descendant.');
        }
        ensure(@file_put_contents($root.'/public/'.$key, 'overwrite') === false, 'Peer can overwrite public bytes.');
        break;

    case 'acl-reader':
        ensure(@file_get_contents($root.'/public/'.$key) === $payload, 'Static reader cannot read ACL-provisioned public bytes.');
        ensure(@scandir($root) === false, 'Static reader can list ACL-provisioned root.');
        foreach (['private', 'system'] as $space) {
            ensure(@scandir($root.'/'.$space) === false, 'Static reader can list protected space.');
            ensure(@file_get_contents($root.'/'.$space.'/'.$key) === false, 'Static reader can read protected file.');
        }
        foreach ([$root, $root.'/public', $root.'/public/nested', $root.'/private', $root.'/system'] as $directory) {
            ensure(@file_put_contents($directory.'/unauthorized.txt', 'denied') === false, 'Static reader can write.');
        }
        ensure(@unlink($root.'/public/'.$key) === false, 'Static reader can delete public bytes.');
        break;

    case 'recover':
    case 'recover-acl':
        // A fresh CLI process using the same runtime identity can inspect
        // and remove bytes without changing owner, mode or ACL.
        $storage = new LocalStorageOperator($root);
        foreach (StorageSpace::cases() as $space) {
            ensure($storage->exists($space, $key), 'Writer cannot inspect its file.');
            $stream = $storage->openRead($space, $key);
            try {
                ensure(stream_get_contents($stream) === $payload, 'Writer cannot read original bytes.');
            } finally {
                fclose($stream);
            }
            ensure($storage->delete($space, $key), 'Writer cannot delete its file.');
            ensure(!$storage->exists($space, $key), 'Deleted file still visible.');
        }
        if ($mode === 'recover') {
            ensure($storage->delete(StorageSpace::PUBLIC, 'restrictive/asset.txt'), 'Writer cannot remove restrictive-umask fixture.');
        }
        break;

    default:
        throw new InvalidArgumentException('Unknown test-only mode.');
}

echo 'Storage identity fixture: '.$mode." passed.\n";

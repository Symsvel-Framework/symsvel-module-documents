<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Recovery;

use SymSvel\Module\Documents\Image\ImageProcessingLock;
use SymSvel\Module\Documents\Image\ImageWorkerWorkspace;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;

/**
 * @internal Maintenance primitive, not an online collector or scheduled job.
 * As with DocumentRecovery, Tooling must enforce correct mounted storage,
 * exclusive operator access and quiescence of ALL parents and workers.
 * A free decoder lock alone does not establish that precondition.
 */
final readonly class ImageWorkspaceRecovery
{
    private string $root;

    public function __construct(string $storageRoot)
    {
        new LocalStorageOperator($storageRoot);
        $root = realpath($storageRoot);
        if (!in_array(PHP_OS_FAMILY, ['Linux', 'Darwin'], true) || $root === false) {
            throw self::conflict();
        }
        $this->root = $root;
    }

    /**
     * Lexical keyset inventory. Bounds returned/retained candidates, not
     * directory enumeration. No node is followed or interpreted as valid.
     * @return list<string>
     */
    public function pendingIds(int $limit = 100, ?string $after = null): array
    {
        if ($limit < 1 || $limit > 100 || ($after !== null && !self::validId($after))) {
            throw self::conflict();
        }
        return (new ImageProcessingLock($this->root))->run(function () use ($limit,$after): array {
            $ids = [];
            foreach (new \FilesystemIterator($this->root.'/system',\FilesystemIterator::SKIP_DOTS) as $entry) {
                $id = $entry->getFilename();
                if (!self::validId($id) || ($after !== null && strcmp($id,$after) <= 0)) {
                    continue;
                }
                $ids[] = $id;
                sort($ids,SORT_STRING);
                if (count($ids) > $limit) {
                    array_pop($ids);
                }
            }
            return $ids;
        });
    }

    /** @return array{fingerprint:string,files:array<string,array{size:int,sha256:string}>} */
    public function inspect(string $id): array
    {
        return (new ImageProcessingLock($this->root))->run(fn () => $this->workspace($id)->recoveryEvidence());
    }

    /**
     * Explicit abandonment only. No promotion or recovery of generated
     * documents, no recursive removal, and no removal of a lock file.
     */
    public function discard(string $id, string $expectedFingerprint): void
    {
        (new ImageProcessingLock($this->root))->run(function () use ($id,$expectedFingerprint): void {
            $workspace = $this->workspace($id);
            if (!preg_match('/\A[a-f0-9]{64}\z/D',$expectedFingerprint)
                || !hash_equals($expectedFingerprint,$workspace->recoveryEvidence()['fingerprint'])) {
                throw self::conflict();
            }
            $workspace->cleanup();
        });
    }

    private function workspace(string $id): ImageWorkerWorkspace
    {
        if (!self::validId($id)) {
            throw self::conflict();
        }
        return ImageWorkerWorkspace::reopen($this->root,$this->root.'/system/'.$id);
    }

    private static function validId(string $id): bool
    {
        return preg_match('/\A'.ImageWorkerWorkspace::PREFIX.'[a-f0-9]{32}\z/D',$id) === 1;
    }

    private static function conflict(): \RuntimeException
    {
        return new \RuntimeException('documents.lifecycle.recovery_conflict');
    }
}

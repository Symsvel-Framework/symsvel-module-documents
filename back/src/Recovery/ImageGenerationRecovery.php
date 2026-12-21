<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Recovery;

use SymSvel\Module\Documents\Image\ImageGeneration;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Persistence\ImageGenerationRepository;
use SymSvel\Module\Documents\Storage\StorageOperatorInterface;

/**
 * @internal Explicit maintenance only, never on a normal upload/read path.
 * As with DocumentRecovery, Tooling must quiesce all writers, verify the
 * mounted volume and ensure exclusive operator access before mutation.
 * Both repositories must use the same connection and storage volume.
 */
final readonly class ImageGenerationRecovery
{
    private DocumentRecovery $integrity;

    public function __construct(
        private DocumentRepository $documents,
        private ImageGenerationRepository $generations,
        StorageOperatorInterface $storage,
    ) {
        $this->integrity = new DocumentRecovery($documents,$storage);
    }

    /** @return list<string> */
    public function pendingIds(int $limit = 100, ?string $after = null): array
    {
        return $this->generations->pendingIds($limit,$after);
    }

    /** @return list<string> */
    public function readyIdsForOriginal(string $originalId, int $limit = 100, ?string $after = null): array
    {
        return $this->generations->readyIdsForOriginal($originalId,$limit,$after);
    }

    /** @return array{generation:ImageGeneration,original:RecoveryStatus,outputs:array<string,RecoveryStatus>}|null */
    public function inspect(string $id): ?array
    {
        return $this->inspectGeneration($id,false);
    }

    /** @return array{generation:ImageGeneration,original:RecoveryStatus,outputs:array<string,RecoveryStatus>}|null */
    public function inspectReady(string $id): ?array
    {
        return $this->inspectGeneration($id,true);
    }

    /** @return array{generation:ImageGeneration,original:RecoveryStatus,outputs:array<string,RecoveryStatus>}|null */
    private function inspectGeneration(string $id, bool $ready): ?array
    {
        $generation = $ready ? $this->generations->find($id) : $this->generations->findPending($id);
        if ($generation === null) {
            return null;
        }
        $outputs = [];
        foreach ($generation->outputs as $slot=>$output) {
            $current = $ready ? $this->documents->find($output->id) : $this->documents->findPending($output->id);
            if ($current != $output) {
                // Inconsistent metadata is not evidence of missing bytes.
                throw self::conflict();
            }
            $status = $ready ? $this->integrity->inspectReady($output->id) : $this->integrity->inspectCreation($output->id);
            if ($status === RecoveryStatus::NOT_FOUND) {
                throw self::conflict();
            }
            $outputs[$slot] = $status;
        }
        $original = $this->integrity->inspectReady($generation->original->id);
        if ($original === RecoveryStatus::NOT_FOUND) {
            throw self::conflict();
        }
        return ['generation'=>$generation,'original'=>$original,'outputs'=>$outputs];
    }

    /** Explicit promotion after reinspection; never regenerates files. */
    public function recoverCreation(string $id): void
    {
        $this->documents->assertIndependentWrite();
        $report = $this->inspect($id) ?? throw self::conflict();
        if ($report['original'] !== RecoveryStatus::VERIFIED) {
            throw self::conflict();
        }
        foreach ($report['outputs'] as $status) {
            if ($status !== RecoveryStatus::VERIFIED) {
                throw self::conflict();
            }
        }
        $this->generations->promoteVerified($report['generation']);
    }

    /**
     * Explicit abandonment of a pending generation only. A mismatched
     * derivative is retained for separate operator investigation.
     * NOT_VISIBLE is not proof of absence. Even such derivatives receive
     * native deletion intents and require the existing deletion recovery.
     *
     * @return list<string> IDs to reconcile through DocumentRecovery.
     */
    public function abandon(string $id): array
    {
        $this->documents->assertIndependentWrite();
        $report = $this->inspect($id) ?? throw self::conflict();
        foreach ($report['outputs'] as $status) {
            if (!in_array($status,[RecoveryStatus::VERIFIED,RecoveryStatus::NOT_VISIBLE],true)) {
                throw self::conflict();
            }
        }
        // No physical deletion, no modification of the original, no
        // publication, no automatic acknowledgement of absent files.
        return $this->generations->abandonPending($report['generation']);
    }

    /**
     * Explicit retirement of one private ready generation. The caller must
     * already have established quiescence and the absence of all business
     * references/public projections, including historical revisions.
     * Never choose a generation merely from age or current settings.
     *
     * @return list<string> IDs to reconcile through DocumentRecovery.
     */
    public function retire(string $id): array
    {
        $this->documents->assertIndependentWrite();
        $report = $this->inspectReady($id) ?? throw self::conflict();
        // Inconsistent or missing files belong to a separate investigation.
        // Do not discard an otherwise usable generation on an unverified volume.
        if ($report['original'] !== RecoveryStatus::VERIFIED) {
            throw self::conflict();
        }
        foreach ($report['outputs'] as $status) {
            if ($status !== RecoveryStatus::VERIFIED) {
                throw self::conflict();
            }
        }
        return $this->generations->retireReady($report['generation']);
    }

    private static function conflict(): \RuntimeException
    {
        return new \RuntimeException('documents.lifecycle.recovery_conflict');
    }
}

<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Recovery;

use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Image\ImagePublicProjection;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Persistence\ImagePublicProjectionRepository;

/**
 * @internal Explicit maintenance; all writers quiesced, verified mounted
 * volume and exclusive operator access. Consumer retains business authority,
 * must correlate exact IDs and verify authorized destinations before any
 * promotion or withdrawal. No age-based cleanup or automatic publication.
 */
final readonly class ImagePublicProjectionRecovery
{
    public function __construct(
        private DocumentRepository $documents,
        private ImagePublicProjectionRepository $projections,
        private DocumentRecovery $integrity,
    ) {}

    /** @return list<string> */
    public function incompleteIds(int $limit=100,?string $after=null): array
    {
        return $this->projections->incompleteIds($limit,$after);
    }

    /** @return array{projection:ImagePublicProjection,state:string,source:RecoveryStatus,public:RecoveryStatus}|null */
    public function inspect(string $id): ?array
    {
        $projection = null;
        $state = null;
        foreach (['prepared','publishing','ready'] as $candidate) {
            $projection = match ($candidate) {
                'prepared'=>$this->projections->findPrepared($id),
                'publishing'=>$this->projections->findPublishing($id),
                'ready'=>$this->projections->find($id),
            };
            if ($projection !== null) { $state = $candidate; break; }
        }
        if ($projection === null) return null;
        $source = $this->integrity->inspectReady($projection->source->id);
        $public = $state === 'ready'
            ? $this->integrity->inspectReady($id) : $this->integrity->inspectCreation($id);
        if ($source === RecoveryStatus::NOT_FOUND || $public === RecoveryStatus::NOT_FOUND) {
            throw self::conflict();
        }
        return ['projection'=>$projection,'state'=>$state,'source'=>$source,'public'=>$public];
    }

    /**
     * Only adopt a verified interrupted publication that remains authorized.
     * Never create a file here or promote an unclaimed prepared projection.
     */
    public function recoverAuthorizedCreation(string $id): void
    {
        $this->documents->assertIndependentWrite();
        $report = $this->inspect($id) ?? throw self::conflict();
        if ($report['state'] !== 'publishing' || $report['source'] !== RecoveryStatus::VERIFIED
            || $report['public'] !== RecoveryStatus::VERIFIED) {
            throw self::conflict();
        }
        $this->projections->promoteVerified($report['projection']);
    }

    /**
     * Inspect an incomplete projection before the consumer's explicit
     * abandonment transaction. NOT_VISIBLE is NOT proof of absence.
     * Even absent-looking projections must enter the native deletion journal.
     * A mismatched public object needs separate operator investigation.
     *
     * @return array{projection:ImagePublicProjection,state:string,source:RecoveryStatus,public:RecoveryStatus}
     */
    public function inspectAbandonable(string $id): array
    {
        $this->documents->assertIndependentWrite();
        $report = $this->inspect($id) ?? throw self::conflict();
        if (!in_array($report['state'],['prepared','publishing'],true)
            || !in_array($report['public'],[RecoveryStatus::VERIFIED,RecoveryStatus::NOT_VISIBLE],true)
            || ($report['state'] === 'prepared' && $report['public'] !== RecoveryStatus::NOT_VISIBLE)) {
            throw self::conflict();
        }
        return $report;
    }

    /** Inspect exact withdrawn journal entry; consumer coordinates acknowledgement. */
    public function inspectWithdrawal(string $id): RecoveryStatus
    {
        $intent = $this->documents->findDeletion($id);
        if ($intent === null || $intent->visibility !== DocumentVisibility::PUBLIC
            || !ImagePublicProjection::matchesPublicKey($id,$intent->storageKey)) {
            throw self::conflict();
        }
        return $this->integrity->inspectDeletion($id);
    }

    private static function conflict(): \RuntimeException
    {
        return new \RuntimeException('documents.lifecycle.recovery_conflict');
    }
}

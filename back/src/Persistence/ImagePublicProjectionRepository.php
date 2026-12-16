<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Persistence;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Documents\Image\ImagePublicProjection;

/** @internal Metadata only; consumer owns authority and reference lifecycle. */
final readonly class ImagePublicProjectionRepository
{
    private const TABLE = 'symsvel_image_public_projections';
    private DocumentRepository $documents;
    private ImageGenerationRepository $generations;

    public function __construct(private Connection $connection)
    {
        $this->documents = new DocumentRepository($connection);
        $this->generations = new ImageGenerationRepository($connection);
    }

    public function reserve(ImagePublicProjection $projection): void
    {
        $this->documents->assertIndependentWrite();
        $this->connection->transactional(function () use ($projection): void {
            if ($this->generations->find($projection->generation->id) != $projection->generation) {
                throw self::conflict();
            }
            $this->documents->reserveGenerationOutput($projection->document);
            $this->connection->insert(self::TABLE,[
                'document_id'=>$projection->document->id,'generation_id'=>$projection->generation->id,
                'slot'=>$projection->slot,'state'=>'prepared',
            ]);
        });
    }

    public function findPrepared(string $id): ?ImagePublicProjection
    {
        return $this->read($id,'prepared');
    }

    public function findPublishing(string $id): ?ImagePublicProjection
    {
        return $this->read($id,'publishing');
    }

    public function find(string $id): ?ImagePublicProjection
    {
        return $this->read($id,'ready');
    }

    /** Single irreversible online claim; no blind retry on interruption. */
    public function claim(ImagePublicProjection $projection): void
    {
        $this->documents->assertIndependentWrite();
        $this->connection->transactional(function () use ($projection): void {
            if ($this->findPrepared($projection->document->id) != $projection
                || $this->connection->update(self::TABLE,['state'=>'publishing'],[
                    'document_id'=>$projection->document->id,'state'=>'prepared',
                ]) !== 1) {
                throw self::conflict();
            }
        });
    }

    /** Caller MUST have verified public bytes and retained publication authority. */
    public function promoteVerified(ImagePublicProjection $projection): void
    {
        $this->documents->assertIndependentWrite();
        $this->connection->transactional(function () use ($projection): void {
            if ($this->findPublishing($projection->document->id) != $projection) {
                throw self::conflict();
            }
            $this->documents->markPublicProjectionReady($projection->document);
            if ($this->connection->update(self::TABLE,['state'=>'ready'],[
                'document_id'=>$projection->document->id,'state'=>'publishing',
            ]) !== 1) throw self::conflict();
        });
    }

    /** @return list<string> */
    public function incompleteIds(int $limit=100,?string $after=null): array
    {
        if ($limit < 1 || $limit > 1000) throw self::conflict();
        if ($after !== null) self::assertId($after);
        $query = $this->connection->createQueryBuilder()->select('document_id')->from(self::TABLE)
            ->where('state IN (:prepared, :publishing)')
            ->setParameters(['prepared'=>'prepared','publishing'=>'publishing'])
            ->orderBy('document_id','ASC')->setMaxResults($limit);
        if ($after !== null) $query->andWhere('document_id > :after')->setParameter('after',$after);
        return $query->executeQuery()->fetchFirstColumn();
    }

    private function read(string $id,string $state): ?ImagePublicProjection
    {
        self::assertId($id);
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM '.self::TABLE.' WHERE document_id = ? AND state = ?',[$id,$state],
        );
        if ($row === false) return null;
        $generation = $this->generations->find($row['generation_id']);
        $document = $state === 'ready' ? $this->documents->find($id) : $this->documents->findPending($id);
        if ($generation === null || $document === null) {
            throw new \UnexpectedValueException('documents.metadata.corrupt');
        }
        try {
            return new ImagePublicProjection($generation,$row['slot'],$document);
        } catch (\InvalidArgumentException $error) {
            throw new \UnexpectedValueException('documents.metadata.corrupt',0,$error);
        }
    }

    private static function assertId(string $id): void
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/D',$id)) {
            throw new \InvalidArgumentException('documents.metadata.invalid');
        }
    }

    private static function conflict(): \RuntimeException
    {
        return new \RuntimeException('documents.lifecycle.recovery_conflict');
    }
}

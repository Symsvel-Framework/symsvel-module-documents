<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\DocumentVisibility;

/** @internal Metadata persistence only; no authorization or filesystem mutation. */
final class DocumentRepository
{
    private const TABLE = 'symsvel_documents';
    private const DELETIONS = 'symsvel_document_deletions';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function insert(Document $document): void
    {
        $this->persist($document, 'ready');
    }

    public function assertIndependentWrite(): void
    {
        if (!$this->connection->isAutoCommit() || $this->connection->isTransactionActive()) {
            throw new \RuntimeException('documents.lifecycle.active_transaction');
        }
    }

    public function reserve(Document $document): void
    {
        $this->assertIndependentWrite();
        $this->persist($document, 'pending');
    }

    public function markReady(string $id): void
    {
        $this->assertIndependentWrite();
        if (1 !== $this->connection->update(self::TABLE, ['state' => 'ready'], ['id' => $id, 'state' => 'pending'])) {
            throw new \RuntimeException('documents.lifecycle.incomplete');
        }
    }

    private function persist(Document $document, string $state): void
    {
        $this->connection->insert(self::TABLE, [
            'id' => $document->id,
            'original_name' => $document->originalName,
            'storage_key' => $document->storageKey,
            'storage_identity' => $document->storageIdentity(),
            'mime_type' => $document->mimeType,
            'size' => $document->size,
            'sha256' => $document->sha256,
            'visibility' => $document->visibility->value,
            'created_at' => $document->createdAt,
            'state' => $state,
        ], [
            'size' => Types::BIGINT,
            'created_at' => Types::DATETIME_IMMUTABLE,
        ]);
    }

    public function find(string $id): ?Document
    {
        if (1 !== preg_match('/\A[0-9a-f]{32}\z/D', $id)) {
            throw new \InvalidArgumentException('documents.metadata.invalid');
        }

        $row = $this->connection->fetchAssociative(
            'SELECT * FROM '.self::TABLE.' WHERE id = ? AND state = ?',
            [$id, 'ready'],
            [ParameterType::STRING, ParameterType::STRING],
        );
        if (false === $row) {
            return null;
        }

        try {
            $size = filter_var($row['size'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $row['created_at'], new \DateTimeZone('UTC'));
            if (false === $size || false === $date || $date->format('Y-m-d H:i:s') !== $row['created_at']) {
                throw new \UnexpectedValueException('documents.metadata.corrupt');
            }
            $document = new Document(
                (string) $row['id'],
                (string) $row['original_name'],
                (string) $row['storage_key'],
                (string) $row['mime_type'],
                $size,
                (string) $row['sha256'],
                DocumentVisibility::from((string) $row['visibility']),
                $date,
            );
            if (!hash_equals($document->storageIdentity(), (string) $row['storage_identity'])) {
                throw new \UnexpectedValueException('documents.metadata.corrupt');
            }

            return $document;
        } catch (\InvalidArgumentException | \ValueError $exception) {
            throw new \UnexpectedValueException('documents.metadata.corrupt', 0, $exception);
        }
    }

    /**
     * Remove ready metadata and record durable deletion intent in one DB
     * transaction. Foreign-key restrictions must succeed before disk mutation.
     */
    public function requestDeletion(string $id): ?Document
    {
        $this->assertIndependentWrite();

        return $this->connection->transactional(function () use ($id): ?Document {
            $document = $this->find($id);
            if (null === $document) {
                if (false !== $this->connection->fetchOne('SELECT id FROM '.self::DELETIONS.' WHERE id = ?', [$id])) {
                    throw new \RuntimeException('documents.lifecycle.deletion_incomplete');
                }

                return null;
            }

            $this->connection->insert(self::DELETIONS, [
                'id' => $document->id,
                'storage_key' => $document->storageKey,
                'storage_identity' => $document->storageIdentity(),
                'visibility' => $document->visibility->value,
                'created_at' => new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            ], ['created_at' => Types::DATETIME_IMMUTABLE]);

            if (1 !== $this->connection->delete(self::TABLE, ['id' => $id, 'state' => 'ready'])) {
                throw new \RuntimeException('documents.lifecycle.deletion_incomplete');
            }

            return $document;
        });
    }

    public function completeDeletion(Document $document): void
    {
        $this->assertIndependentWrite();
        if (1 !== $this->connection->delete(self::DELETIONS, [
            'id' => $document->id,
            'storage_identity' => $document->storageIdentity(),
        ])) {
            throw new \RuntimeException('documents.lifecycle.deletion_incomplete');
        }
    }
}

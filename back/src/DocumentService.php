<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Recovery\DeletionIntent;
use SymSvel\Module\Documents\Storage\StorageOperatorInterface;
use SymSvel\Module\Documents\Storage\StoragePathResolver;
use SymSvel\Module\Documents\Storage\StorageSpace;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;
use SymSvel\Module\Documents\Upload\PreparedUpload;
use SymSvel\Module\Documents\Upload\UploadPreparer;

/**
 * Trusted server-side service. Business modules authorize all operations.
 * No HTTP route or generic access grant is provided by this class.
 */
final class DocumentService
{
    // Conservative initial allowlist for direct HTTP serving. No HTML, SVG,
    // scripts or arbitrary policy-defined executable suffixes.
    private const PUBLIC_TYPES = [
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/gif' => ['gif'],
        'image/webp' => ['webp'],
        'image/avif' => ['avif'],
        'application/pdf' => ['pdf'],
        'text/plain' => ['txt'],
    ];

    public function __construct(
        private readonly DocumentRepository $repository,
        private readonly StorageOperatorInterface $storage,
        private readonly StorageUrlResolver $urls,
        private readonly StoragePathResolver $paths = new StoragePathResolver(),
        private readonly UploadPreparer $preparer = new UploadPreparer(),
    ) {
    }

    /** @param array<string, int|string> $variables */
    public function upload(
        UploadedFile $file,
        DocumentVisibility $visibility,
        UploadPolicy $policy,
        string $folder = '',
        array $variables = [],
    ): Document {
        $this->repository->assertIndependentWrite();
        $folder = $this->paths->resolve($folder, $variables);

        return $this->create($this->preparer->prepareUpload($file, $policy), $visibility, $folder);
    }

    /**
     * @param resource $source Readable blocking stream; caller owns it.
     * @param array<string, int|string> $variables
     */
    public function store(
        mixed $source,
        string $originalName,
        DocumentVisibility $visibility,
        UploadPolicy $policy,
        string $folder = '',
        array $variables = [],
    ): Document {
        $this->repository->assertIndependentWrite();
        $folder = $this->paths->resolve($folder, $variables);

        return $this->create($this->preparer->prepareStream($source, $originalName, $policy), $visibility, $folder);
    }

    public function find(string $id): ?Document
    {
        return $this->repository->find($id);
    }

    /** @return resource Caller closes the returned stream. */
    public function openRead(string $id): mixed
    {
        $document = $this->requireDocument($id);

        return $this->storage->openRead(StorageSpace::forDocument($document->visibility), $document->storageKey);
    }

    public function publicUrl(string $id): string
    {
        $document = $this->requireDocument($id);
        if (DocumentVisibility::PUBLIC !== $document->visibility) {
            throw new \InvalidArgumentException('documents.lifecycle.not_public');
        }
        if (!$this->storage->exists(StorageSpace::PUBLIC, $document->storageKey)) {
            throw new \RuntimeException('documents.lifecycle.not_found');
        }

        return $this->urls->publicUrl($document->storageKey);
    }

    /**
     * Copy within the original visibility, revalidating the target policy.
     * The caller must authorize access to the source and creation at the target.
     *
     * @param array<string, int|string> $variables
     */
    public function copy(
        string $id,
        UploadPolicy $policy,
        string $folder = '',
        array $variables = [],
    ): Document {
        $this->repository->assertIndependentWrite();
        $folder = $this->paths->resolve($folder, $variables);
        $source = $this->requireDocument($id);
        $stream = $this->storage->openRead(StorageSpace::forDocument($source->visibility), $source->storageKey);
        try {
            $prepared = $this->preparer->prepareStream($stream, $source->originalName, $policy);
        } finally {
            fclose($stream);
        }

        try {
            if ($prepared->size !== $source->size || $prepared->mimeType !== $source->mimeType
                || !hash_equals($source->sha256, $prepared->sha256)) {
                throw new \RuntimeException('documents.lifecycle.integrity');
            }

            return $this->create($prepared, $source->visibility, $folder);
        } finally {
            $prepared->close();
        }
    }

    /**
     * Caller must authorize deletion, enforce retention and detach business
     * relationships before calling. No cascade or reference discovery here.
     */
    public function delete(string $id): bool
    {
        $this->repository->assertIndependentWrite();
        try {
            $document = $this->repository->requestDeletion($id);
            if (null === $document) {
                return false;
            }

            // Do not discard the intent on an ambiguous or missing disk result.
            if (!$this->storage->delete(StorageSpace::forDocument($document->visibility), $document->storageKey)) {
                throw new \RuntimeException('documents.lifecycle.deletion_incomplete');
            }
            $this->repository->completeDeletion($document);

            return true;
        } catch (\Throwable $exception) {
            throw new DocumentDeletionException($id, $exception);
        }
    }

    /**
     * @internal Delete bytes of an exact already committed private intent.
     * Trusted consumer owns authorization, exclusive attempt ownership and
     * durable correlation. No enclosing transaction during filesystem I/O.
     * This deliberately leaves the native intent intact: the consumer must
     * acknowledge it together with its own progress in a later transaction.
     * Missing bytes are an ambiguous failure, never an online success.
     */
    public function deletePreparedBytes(DeletionIntent $intent): void
    {
        $this->repository->assertIndependentWrite();
        try {
            if ($intent->visibility !== DocumentVisibility::PRIVATE
                || $this->repository->findDeletion($intent->id) != $intent) {
                throw new \RuntimeException('documents.lifecycle.recovery_conflict');
            }
            $this->repository->assertNoLiveDeletionTarget($intent);
            if (!$this->storage->delete(StorageSpace::PRIVATE,$intent->storageKey)) {
                throw new \RuntimeException('documents.lifecycle.deletion_incomplete');
            }
        } catch (\Throwable $error) {
            throw new DocumentDeletionException($intent->id,$error);
        }
    }

    private function requireDocument(string $id): Document
    {
        return $this->find($id) ?? throw new \RuntimeException('documents.lifecycle.not_found');
    }

    private function create(PreparedUpload $prepared, DocumentVisibility $visibility, string $folder): Document
    {
        try {
            if (DocumentVisibility::PUBLIC === $visibility
                && !in_array($prepared->extension, self::PUBLIC_TYPES[$prepared->mimeType] ?? [], true)) {
                throw new \InvalidArgumentException('documents.lifecycle.unsafe_public_type');
            }

            $id = bin2hex(random_bytes(16));
            $key = $this->paths->join($folder, $id.'.'.$prepared->extension);
            $document = new Document(
                $id,
                $prepared->originalName,
                $key,
                $prepared->mimeType,
                $prepared->size,
                $prepared->sha256,
                $visibility,
                new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            );

            // Durable intent precedes disk publication. Never delete on an
            // ambiguous DB/filesystem failure; leave evidence for reconciliation.
            try {
                $this->repository->reserve($document);
                $written = $this->storage->write(
                    StorageSpace::forDocument($visibility),
                    $key,
                    $prepared->stream(),
                );
                if ($written->size !== $document->size || !hash_equals($document->sha256, $written->sha256)) {
                    throw new \RuntimeException('documents.lifecycle.integrity');
                }
                $this->repository->markReady($id);
            } catch (\Throwable $exception) {
                throw new DocumentCreationException($id, $exception);
            }

            return $document;
        } finally {
            $prepared->close();
        }
    }
}

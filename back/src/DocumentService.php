<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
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

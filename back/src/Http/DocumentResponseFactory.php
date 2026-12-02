<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Http;

use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\DocumentVisibility;

/**
 * Builds private file responses for already authorized business controllers.
 * Never register a generic route for this service.
 */
final class DocumentResponseFactory
{
    private const INLINE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'application/pdf'];

    public function __construct(private readonly DocumentService $documents)
    {
    }

    public function privateDownload(string $id): StreamedResponse
    {
        return $this->privateResponse($id, false);
    }

    public function privatePreview(string $id): StreamedResponse
    {
        return $this->privateResponse($id, true);
    }

    private function privateResponse(string $id, bool $inline): StreamedResponse
    {
        $document = $this->documents->find($id);
        if (null === $document || DocumentVisibility::PRIVATE !== $document->visibility) {
            throw new \RuntimeException('documents.lifecycle.not_found');
        }
        if ($inline && !in_array($document->mimeType, self::INLINE_TYPES, true)) {
            throw new \InvalidArgumentException('documents.http.preview_not_supported');
        }

        $extension = pathinfo($document->storageKey, PATHINFO_EXTENSION);
        $fallback = 'document-'.$document->id;
        if (1 === preg_match('/\A[a-z0-9]{1,12}\z/D', $extension)) {
            $fallback .= '.'.$extension;
        }
        $disposition = HeaderUtils::makeDisposition(
            $inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
            $document->originalName,
            $fallback,
        );

        // Open and validate before returning headers. The stream is held by
        // the response closure until sent or destroyed.
        $stream = $this->documents->openRead($id);
        $stat = fstat($stream);
        if (false === $stat || $stat['size'] !== $document->size) {
            fclose($stream);
            throw new \RuntimeException('documents.lifecycle.integrity');
        }

        return new StreamedResponse(
            static function () use ($stream): void {
                try {
                    if (false === fpassthru($stream)) {
                        throw new \RuntimeException('documents.storage.read_failed');
                    }
                } finally {
                    fclose($stream);
                }
            },
            200,
            [
                'Content-Type' => $inline ? $document->mimeType : 'application/octet-stream',
                'Content-Length' => (string) $document->size,
                'Content-Disposition' => $disposition,
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "sandbox; default-src 'none'; frame-ancestors 'none'",
                'Referrer-Policy' => 'no-referrer',
                'Cross-Origin-Resource-Policy' => 'same-origin',
            ],
        );
    }
}

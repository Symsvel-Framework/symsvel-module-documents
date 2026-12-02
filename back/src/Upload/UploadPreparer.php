<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Upload;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use SymSvel\Module\Documents\UploadPolicy;

/** @internal Bounded staging and detection before storage publication. */
final class UploadPreparer
{
    public function prepareUpload(UploadedFile $file, UploadPolicy $policy): PreparedUpload
    {
        if (!$file->isValid()) {
            throw new \InvalidArgumentException('documents.upload.invalid_upload');
        }

        $source = @fopen($file->getPathname(), 'rb');
        if (false === $source) {
            throw new \RuntimeException('documents.upload.read_failed');
        }

        try {
            return $this->prepareStream($source, $file->getClientOriginalName(), $policy);
        } finally {
            fclose($source);
        }
    }

    /**
     * @param resource $source Readable blocking stream; the caller owns it.
     */
    public function prepareStream(mixed $source, string $originalName, UploadPolicy $policy): PreparedUpload
    {
        if (!is_resource($source) || 'stream' !== get_resource_type($source)) {
            throw new \InvalidArgumentException('documents.upload.invalid_stream');
        }
        if (1 !== preg_match('~\A[^\x00-\x1f\x7f/\\\\]{1,255}\z~uD', $originalName)
            || in_array($originalName, ['.', '..'], true)) {
            throw new \InvalidArgumentException('documents.metadata.invalid');
        }

        // PHP's configured temporary directory must be outside HTTP roots.
        $temporary = @tmpfile();
        if (false === $temporary) {
            throw new \RuntimeException('documents.upload.stage_failed');
        }

        try {
            $uri = stream_get_meta_data($temporary)['uri'];
            if (!@chmod($uri, 0600)) {
                throw new \RuntimeException('documents.upload.stage_failed');
            }
            $hash = hash_init('sha256');
            $size = 0;
            while (!feof($source)) {
                $chunk = @fread($source, 65536);
                if (false === $chunk || ('' === $chunk && !feof($source))) {
                    throw new \RuntimeException('documents.upload.read_failed');
                }

                $length = strlen($chunk);
                if ($length > $policy->maxBytes - $size) {
                    throw new \InvalidArgumentException('documents.upload.too_large');
                }
                $offset = 0;
                while ($offset < $length) {
                    $written = @fwrite($temporary, substr($chunk, $offset));
                    if (false === $written || 0 === $written) {
                        throw new \RuntimeException('documents.upload.stage_failed');
                    }
                    $offset += $written;
                }
                $size += $length;
                hash_update($hash, $chunk);
            }

            if (!fflush($temporary)) {
                throw new \RuntimeException('documents.upload.stage_failed');
            }
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($uri);
            if (!is_string($mime) || '' === $mime) {
                throw new \RuntimeException('documents.upload.detection_failed');
            }
            $extension = $policy->extensionFor($mime);

            return new PreparedUpload($temporary, $originalName, $mime, $extension, $size, hash_final($hash));
        } catch (\Throwable $exception) {
            fclose($temporary);
            throw $exception;
        }
    }
}

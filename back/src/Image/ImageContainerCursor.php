<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/** @internal Bounded structural reads; never materializes compressed payloads. */
final class ImageContainerCursor
{
    public const MAX_OPERATIONS = 65536;
    private int $position = 0;
    private int $operations = 0;

    /** @param resource $stream Already rewound, caller-owned staged stream. */
    public function __construct(private mixed $stream, private readonly int $size)
    {
        $stat = fstat($stream);
        if ($size < 1 || $stat === false || $stat['size'] !== $size) {
            throw new \UnexpectedValueException();
        }
    }

    public function remaining(): int
    {
        return $this->size - $this->position;
    }

    public function take(int $length): string
    {
        $this->charge($length);
        if ($length < 1 || $length > 32) {
            throw new \UnexpectedValueException();
        }
        $bytes = @fread($this->stream, $length);
        if ($bytes === false || strlen($bytes) !== $length) {
            throw new \UnexpectedValueException();
        }
        $this->position += $length;
        return $bytes;
    }

    public function skip(int $length): void
    {
        $this->charge($length);
        if ($length !== 0 && @fseek($this->stream, $length, SEEK_CUR) !== 0) {
            throw new \UnexpectedValueException();
        }
        $this->position += $length;
    }

    /**
     * Scan entropy-coded JPEG bytes in bounded blocks until the next FF.
     * Return positioned after that byte. The caller interprets stuffing,
     * restart and real markers. No compressed data is retained.
     */
    public function skipToJpegMarkerPrefix(): void
    {
        while ($this->remaining() > 0) {
            $length = min(8192, $this->remaining());
            $this->charge($length);
            $block = @fread($this->stream, $length);
            if ($block === false || strlen($block) !== $length) {
                throw new \UnexpectedValueException();
            }
            $offset = strpos($block, "\xFF");
            if ($offset === false) {
                $this->position += $length;
                continue;
            }

            $this->position += $offset + 1;
            $unread = $length - $offset - 1;
            if ($unread > 0) {
                $this->charge(0);
                if (@fseek($this->stream, -$unread, SEEK_CUR) !== 0) {
                    throw new \UnexpectedValueException();
                }
            }
            return;
        }
        throw new \UnexpectedValueException();
    }

    private function charge(int $length): void
    {
        if (++$this->operations > self::MAX_OPERATIONS || $length < 0 || $length > $this->remaining()) {
            throw new \UnexpectedValueException();
        }
    }
}

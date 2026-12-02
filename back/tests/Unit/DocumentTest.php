<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\DocumentVisibility;

final class DocumentTest extends TestCase
{
    public function testMetadataPreservesOriginalNameAndNormalizesTime(): void
    {
        $document = new Document(str_repeat('a', 32), 'Pièce justificative.pdf', 'dossiers/42/file.pdf', 'application/pdf', 0, hash('sha256', ''), DocumentVisibility::PRIVATE, new \DateTimeImmutable('2026-12-02T12:15:00.123456+01:00'));
        self::assertSame('Pièce justificative.pdf', $document->originalName);
        self::assertSame('2026-12-02 11:15:00.000000 +00:00', $document->createdAt->format('Y-m-d H:i:s.u P'));
        self::assertSame(hash('sha256', "private\0dossiers/42/file.pdf"), $document->storageIdentity());
    }

    #[DataProvider('invalidMetadata')]
    public function testRejectsInvalidMetadata(array $override): void
    {
        $values = array_replace([
            'id' => str_repeat('a', 32),
            'originalName' => 'file.pdf',
            'storageKey' => 'a/file.pdf',
            'mimeType' => 'application/pdf',
            'size' => 1,
            'sha256' => str_repeat('a', 64),
            'visibility' => DocumentVisibility::PRIVATE,
            'createdAt' => new \DateTimeImmutable(),
        ], $override);
        $this->expectException(\InvalidArgumentException::class);
        new Document(...$values);
    }

    public static function invalidMetadata(): iterable
    {
        foreach ([
            ['id' => 'a'], ['id' => str_repeat('A', 32)], ['originalName' => ''],
            ['originalName' => '../secret'], ['originalName' => 'a\b'], ['originalName' => "a\nb"],
            ['originalName' => str_repeat('a', 256)], ['originalName' => '.'],
            ['storageKey' => '../a'], ['mimeType' => 'text/html; charset=utf-8'],
            ['mimeType' => ''], ['size' => -1], ['sha256' => 'wrong'],
        ] as $override) {
            yield [$override];
        }
    }
}

<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;

final class StorageUrlResolverTest extends TestCase
{
    public function testBuildsPublicUrlFromRelativeKey(): void
    {
        $resolver = new StorageUrlResolver('https://cdn.example.test/media/');
        self::assertSame('https://cdn.example.test/media/pages/hero.webp', $resolver->publicUrl('pages/hero.webp'));
        self::assertSame('http://localhost:8080/a.pdf', (new StorageUrlResolver('http://localhost:8080'))->publicUrl('a.pdf'));
    }

    public function testUsesConfiguredBackendOriginWhenPublicUrlIsEmpty(): void
    {
        $resolver = new StorageUrlResolver('', backendOrigin: 'https://api.example.test');
        self::assertSame('https://api.example.test/media/pages/hero.webp', $resolver->publicUrl('pages/hero.webp'));
        self::assertSame('http://127.0.0.1:8080/media/a.pdf', (new StorageUrlResolver('', backendOrigin: 'http://127.0.0.1:8080/'))->publicUrl('a.pdf'));
    }

    public function testExplicitPublicUrlTakesPrecedenceOverBackendOrigin(): void
    {
        $resolver = new StorageUrlResolver('https://medias.example.test/files/', backendOrigin: 'https://api.example.test');
        self::assertSame('https://medias.example.test/files/a.pdf', $resolver->publicUrl('a.pdf'));
        self::assertSame('https://cdn.example.test/a.pdf', (new StorageUrlResolver('https://cdn.example.test'))->publicUrl('a.pdf'));
    }

    #[DataProvider('invalidOrigins')]
    public function testFallbackRequiresAValidExplicitOrigin(string $origin): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('documents.storage.invalid_public_url');
        new StorageUrlResolver('', backendOrigin: $origin);
    }

    public static function invalidOrigins(): iterable
    {
        foreach (['', '//api.example.test', 'file:///tmp', 'https://api.example.test/private', 'https://api.example.test?x=y', 'https://user:pass@api.example.test'] as $origin) {
            yield [$origin];
        }
    }

    #[DataProvider('invalidBases')]
    public function testRejectsInvalidBase(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('documents.storage.invalid_public_url');
        new StorageUrlResolver($url);
    }

    public static function invalidBases(): iterable
    {
        foreach (['', '/media', '//cdn.example.test', 'file:///tmp', 'ftp://example.test', 'https://u:p@example.test', 'https://example.test?a=b', 'https://example.test#fragment', "https://example.test/\n", 'https://example.test/a\b'] as $url) {
            yield [$url];
        }
    }

    public function testRejectsPathTraversal(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('documents.storage.invalid_path');
        (new StorageUrlResolver('https://example.test'))->publicUrl('../private/secret.pdf');
    }
}

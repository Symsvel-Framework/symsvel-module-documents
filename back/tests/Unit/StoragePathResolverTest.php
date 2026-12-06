<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Storage\StoragePathResolver;
use SymSvel\Module\Documents\Storage\StorageSpace;

final class StoragePathResolverTest extends TestCase
{
    public function testVisibilityContractIsRestricted(): void
    {
        self::assertSame(['public', 'private'], array_column(DocumentVisibility::cases(), 'value'));
        self::assertSame(['public', 'private', 'system'], array_column(StorageSpace::cases(), 'value'));
        self::assertSame(StorageSpace::PRIVATE, StorageSpace::forDocument(DocumentVisibility::PRIVATE));
        self::assertNull(DocumentVisibility::tryFrom('system'));
    }

    public function testResolvesAndJoinsPortablePaths(): void
    {
        $resolver = new StoragePathResolver();
        self::assertSame('invoices/2026/fr', $resolver->resolve('invoices/{year}/{country_iso}', [
            'year' => 2026,
            'country_iso' => 'fr',
        ]));
        self::assertSame('users/0/files/0', $resolver->resolve('users/{id}/files/{id}', ['id' => 0]));
        self::assertSame('', $resolver->resolve(''));
        self::assertSame('file.pdf', $resolver->join('', 'file.pdf'));
        self::assertSame('dossiers/142/a-123.pdf', $resolver->join('dossiers/142', 'a-123.pdf'));
    }

    #[DataProvider('invalidPaths')]
    public function testRejectsAmbiguousOrUnsafeKeys(string $key): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('documents.storage.invalid_path');
        (new StoragePathResolver())->validateKey($key);
    }

    public static function invalidPaths(): iterable
    {
        foreach (['', '/', '/etc/passwd', '../secret', 'a/../b', 'a/./b', 'a//b', 'a/', 'a\b', 'C:/data', 'a%2fb', 'a%2e%2e', "a\0b", "a\nb", 'a:b', '.hidden', 'a.', 'a ', 'CON', 'nul.txt', 'COM1.pdf', 'LPT9', 'a/{id}', str_repeat('a', 129), implode('/', array_fill(0, 9, str_repeat('a', 128)))] as $key) {
            yield [$key];
        }
    }

    #[DataProvider('invalidVariables')]
    public function testRejectsUnsafeVariable(mixed $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new StoragePathResolver())->resolve('users/{id}/files', ['id' => $value]);
    }

    public static function invalidVariables(): iterable
    {
        foreach (['', '../other', 'a/b', 'a\b', '%2f', '/a', 'a/', '{other}', 'NUL', null, [], true, 1.5] as $value) {
            yield [$value];
        }
    }

    public function testMissingVariableIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('documents.storage.invalid_variable');
        (new StoragePathResolver())->resolve('users/{id}/files');
    }
}

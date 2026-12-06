<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class StorageTranslationCatalogTest extends TestCase
{
    public function testDocumentErrorsHaveFrenchAndEnglishEntries(): void
    {
        $source = dirname(__DIR__, 2).'/src';
        $keys = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $path) {
            if (!$path->isFile() || 'php' !== $path->getExtension()) {
                continue;
            }
            $content = file_get_contents($path->getPathname());
            self::assertNotFalse($content);
            preg_match_all("/'((?:documents\.(?:storage|metadata|upload|lifecycle|http)\.)[a-z_]+)'/", $content, $matches);
            $keys = array_merge($keys, $matches[1]);
        }
        $keys = array_values(array_unique($keys));
        sort($keys);
        self::assertNotEmpty($keys);

        foreach (['en', 'fr'] as $locale) {
            $catalogue = file_get_contents($source.'/translations/documents.'.$locale.'.yaml');
            self::assertNotFalse($catalogue);
            preg_match_all("/^(documents\.(?:storage|metadata|upload|lifecycle|http)\.[a-z_]+): '[^'\r\n]+'$/m", $catalogue, $matches);
            $translated = $matches[1];
            sort($translated);
            self::assertSame($keys, $translated, $locale);
        }
    }
}

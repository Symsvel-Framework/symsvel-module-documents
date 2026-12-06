<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use SymSvel\Module\Documents\Http\DocumentErrorTranslator;

final class DocumentErrorTranslatorTest extends TestCase
{
    public function testNativeCataloguesAndEnglishFallbackWithoutLeakingErrors(): void
    {
        $translator = new Translator('fr');
        $translator->addLoader('yaml', new YamlFileLoader());
        foreach (['fr', 'en'] as $locale) {
            $translator->addResource('yaml', dirname(__DIR__, 2).'/src/translations/documents.'.$locale.'.yaml', $locale, 'documents');
        }
        $errors = new DocumentErrorTranslator($translator);
        $error = new \RuntimeException('documents.storage.not_found');
        self::assertSame('Fichier introuvable.', $errors->translate($error));
        self::assertSame('File not found.', $errors->translate($error, 'en'));
        self::assertSame('File not found.', $errors->translate($error, 'de'));
        self::assertSame('The document operation could not be completed.', $errors->translate(new \RuntimeException('/secret/path'), 'de'));
        self::assertSame('Impossible de terminer l’opération documentaire.', $errors->translate(new \RuntimeException('documents.http.unknown')));
    }
}

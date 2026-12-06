<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Http;

use Symfony\Contracts\Translation\TranslatorInterface;

/** Translates known document keys without exposing arbitrary exception messages. */
final class DocumentErrorTranslator
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    public function translate(\Throwable $error, ?string $locale = null): string
    {
        $key = $error->getMessage();
        if (1 === preg_match('/\Adocuments\.(?:storage|metadata|upload|lifecycle|http)\.[a-z_]+\z/D', $key)) {
            $text = $this->translator->trans($key, [], 'documents', $locale);
            if ($text !== $key) {
                return $text;
            }
            $text = $this->translator->trans($key, [], 'documents', 'en');
            if ($text !== $key) {
                return $text;
            }
        }

        $key = 'documents.http.unexpected';
        $text = $this->translator->trans($key, [], 'documents', $locale);

        return $text !== $key ? $text : $this->translator->trans($key, [], 'documents', 'en');
    }
}

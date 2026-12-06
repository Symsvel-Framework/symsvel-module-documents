<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$recipe = json_decode((string) file_get_contents($root.'/recipe/recipe.json'), true, 32, JSON_THROW_ON_ERROR);
$package = 'symsvel-framework/module-documents';
$entry = $recipe['manifests'][$package] ?? [];
$expected = ['bundles' => ['SymSvel\\Module\\Documents\\DocumentsBundle' => ['all']]];
if (array_keys($recipe['manifests'] ?? []) !== [$package]
    || ($entry['manifest'] ?? null) !== $expected
    || isset($entry['files'])
    || !is_string($entry['ref'] ?? null)) {
    throw new RuntimeException('Documents recipe must activate only its bundle, without routes or infrastructure configuration.');
}
echo "Documents bundle-only Flex recipe qualified.\n";

$manifest = json_decode((string) file_get_contents($root.'/module.json'), true, 32, JSON_THROW_ON_ERROR);
$expectedTables = ['symsvel_documents', 'symsvel_document_deletions'];
if ($manifest['tables'] !== $expectedTables || ($manifest['manualTables'] ?? null) !== $expectedTables) {
    throw new RuntimeException('Documents DBAL tables must remain owned and excluded from ORM generation.');
}
echo "Documents manual DBAL table ownership qualified.\n";

<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$recipe = json_decode((string) file_get_contents($root.'/recipe/recipe.json'), true, 32, JSON_THROW_ON_ERROR);
$package = 'symsvel-framework/module-documents';
$entry = $recipe['manifests'][$package] ?? [];
$expected = ['bundles' => ['SymSvel\\Module\\Documents\\DocumentsBundle' => ['all']]];
$expected['copy-from-recipe'] = ['config/' => '%CONFIG_DIR%/'];
$expectedFiles = ['config/routes/documents.yaml' => [
    'contents' => [
        'documents:', '    resource:',
        "        path: '../../vendor/symsvel-framework/module-documents/back/src/Controller/'",
        '        namespace: SymSvel\\Module\\Documents\\Controller',
        '    type: attribute', '',
    ],
    'executable' => false,
]];
if (array_keys($recipe['manifests'] ?? []) !== [$package]
    || ($entry['manifest'] ?? null) !== $expected
    || ($entry['files'] ?? null) !== $expectedFiles
    || !is_string($entry['ref'] ?? null)) {
    throw new RuntimeException('Documents recipe must activate only its bundle and dedicated controller routes.');
}
echo "Documents bundle and dedicated routes Flex recipe qualified.\n";

$manifest = json_decode((string) file_get_contents($root.'/module.json'), true, 32, JSON_THROW_ON_ERROR);
$expectedTables = ['symsvel_documents', 'symsvel_document_deletions', 'symsvel_image_generations', 'symsvel_image_generation_slots', 'symsvel_image_public_projections'];
if ($manifest['tables'] !== $expectedTables || ($manifest['manualTables'] ?? null) !== $expectedTables) {
    throw new RuntimeException('Documents DBAL tables must remain owned and excluded from ORM generation.');
}
echo "Documents manual DBAL table ownership qualified.\n";

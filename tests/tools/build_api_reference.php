<?php

declare(strict_types=1);

/**
 * Builds docs/<lang>/api-reference.md from code/api/v1/openapi.json.
 *
 *   php tests/tools/build_api_reference.php            write the files
 *   php tests/tools/build_api_reference.php --check    exit 1 when they are out of date
 */

use GreenTds\ManagementApi\Docs\MarkdownRenderer;
use GreenTds\ManagementApi\Docs\Reference;

require_once __DIR__ . '/../../code/api/v1/src/bootstrap.php';

/** @return array<string, string> language => Markdown */
function build_api_reference_documents(): array
{
    $root = dirname(__DIR__, 2);
    $specification = json_decode((string)file_get_contents($root . '/code/api/v1/openapi.json'), true, 64, JSON_THROW_ON_ERROR);
    $texts = require __DIR__ . '/api_reference_texts.php';

    $documents = [];
    foreach ($texts as $language => $languageTexts) {
        $labels = $languageTexts['labels'];
        // Heredocs above are indented for readability; strip that indentation.
        $labels['intro'] = (string)preg_replace('/^ {12}/m', '', $labels['intro']);
        $documents[$language] = MarkdownRenderer::render(
            Reference::build($specification, '$BASE', $languageTexts['operations'], $languageTexts['parameters']),
            $labels
        );
    }
    return $documents;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $check = in_array('--check', $argv, true);
    $stale = [];
    foreach (build_api_reference_documents() as $language => $markdown) {
        $path = dirname(__DIR__, 2) . "/docs/{$language}/api-reference.md";
        if ($check) {
            if (!is_file($path) || file_get_contents($path) !== $markdown) {
                $stale[] = "docs/{$language}/api-reference.md";
            }
            continue;
        }
        file_put_contents($path, $markdown);
        echo "written docs/{$language}/api-reference.md (" . strlen($markdown) . " bytes)\n";
    }
    if ($stale !== []) {
        fwrite(STDERR, 'Out of date: ' . implode(', ', $stale) . ". Run php tests/tools/build_api_reference.php\n");
        exit(1);
    }
}

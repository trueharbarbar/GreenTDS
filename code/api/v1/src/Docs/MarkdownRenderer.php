<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Docs;

/**
 * Renders the endpoint reference as one Markdown document — the form that is
 * easiest to hand to a developer or to paste into a language model's context.
 */
final class MarkdownRenderer
{
    /**
     * @param array<string, list<array<string, mixed>>> $reference result of Reference::build()
     * @param array<string, mixed> $labels headings and fixed texts in the target language
     */
    public static function render(array $reference, array $labels): string
    {
        $out = ['# ' . $labels['title'], '', $labels['generated'], '', $labels['intro'], ''];

        $out[] = '## ' . $labels['contents'];
        $out[] = '';
        foreach ($reference as $section => $operations) {
            $out[] = '### ' . $labels['sections'][$section];
            $out[] = '';
            $out[] = "| {$labels['call']} | {$labels['action']} | {$labels['scope']} |";
            $out[] = '|---|---|---|';
            foreach ($operations as $operation) {
                $out[] = sprintf(
                    '| [`%s %s`](#%s) | %s | %s |',
                    $operation['method'],
                    $operation['path'],
                    $operation['anchor'],
                    self::cell($operation['summary']),
                    $operation['scope'] === null ? $labels['anyToken'] : '`' . $operation['scope'] . '`'
                );
            }
            $out[] = '';
        }

        foreach ($reference as $section => $operations) {
            $out[] = '## ' . $labels['sections'][$section];
            $out[] = '';
            foreach ($operations as $operation) {
                $out[] = '<a id="' . $operation['anchor'] . '"></a>';
                $out[] = '';
                $out[] = "### `{$operation['method']} {$operation['path']}`";
                $out[] = '';
                $out[] = $operation['summary'] . '.';
                $out[] = '';
                $out[] = '**' . $labels['scope'] . ':** '
                    . ($operation['scope'] === null ? $labels['anyToken'] : '`' . $operation['scope'] . '`');
                $out[] = '';
                if ($operation['description'] !== '') {
                    $out[] = $operation['description'];
                    $out[] = '';
                }
                if ($operation['parameters'] !== []) {
                    $out[] = "| {$labels['parameter']} | {$labels['where']} | {$labels['type']} | {$labels['description']} |";
                    $out[] = '|---|---|---|---|';
                    foreach ($operation['parameters'] as $parameter) {
                        $notes = [];
                        if ($parameter['required']) {
                            $notes[] = $labels['required'];
                        }
                        if ($parameter['description'] !== '') {
                            $notes[] = $parameter['description'];
                        }
                        if ($parameter['default'] !== null) {
                            $notes[] = $labels['default'] . ': `' . self::scalar($parameter['default']) . '`';
                        }
                        $out[] = sprintf(
                            '| `%s` | %s | %s | %s |',
                            $parameter['name'],
                            $labels['in'][$parameter['in']] ?? $parameter['in'],
                            self::cell($parameter['type']),
                            self::cell(implode(' ', $notes))
                        );
                    }
                    $out[] = '';
                }
                $out[] = '**' . $labels['request'] . '**';
                $out[] = '';
                $out[] = '```bash';
                $out[] = $operation['curl'];
                $out[] = '```';
                $out[] = '';
                $out[] = '**' . $labels['response'] . ' `' . $operation['responseStatus'] . '`**'
                    . ($operation['response'] === null ? ' — ' . $labels['noBody'] : '');
                $out[] = '';
                if ($operation['response'] !== null) {
                    $out[] = '```json';
                    $out[] = $operation['response'];
                    $out[] = '```';
                    $out[] = '';
                }
            }
        }

        return rtrim(implode("\n", $out)) . "\n";
    }

    private static function cell(string $text): string
    {
        return str_replace(['|', "\n"], ['\\|', ' '], $text);
    }

    private static function scalar(mixed $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (string)$value;
    }
}

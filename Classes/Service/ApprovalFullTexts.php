<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service;

use Closure;
use Netresearch\NrLlm\Service\Agent\Inbox\PendingCallView;

/**
 * The whole new text of each field whose preview line does not hold it.
 *
 * nr-llm's preview lines hold at most 120 characters of a value, and only the
 * section that changes where the stored or the new value is longer. A preview
 * holds at most 20 lines. The text comes from nr-llm's structured preview
 * ({@see StructuredPreview}), else from the arguments of the call: most tools
 * that create a record or set the texts of a file send no structured preview,
 * and a tool of an external MCP server sends no preview at all.
 *
 * Nothing is read out of the preview lines. They are only asked whether the
 * line of the same field holds the text in full, and then the card does not
 * repeat it. In doubt it is repeated.
 *
 * The text is raw model-chosen text, markup included: the chat renders it as
 * text only. Characters a reader cannot see are spelled out
 * ({@see VisibleText}), line breaks are kept.
 *
 * The label is '' where the arguments do not say which field the text is for.
 *
 * Short values whose line the preview has no room for stand in a list of their
 * own: numbers, dates and choices as well as short texts.
 *
 * @phpstan-import-type Entry from StructuredPreview
 *
 * @phpstan-type FullText array{label: string, text: string}
 * @phpstan-type FieldText array{label: string, lines: list<string>, text: string, isText: bool}
 */
final readonly class ApprovalFullTexts
{
    /** The table a tool writes the texts of its arguments into, where its pending target does not name it. */
    private const TEXT_TABLES = [
        'attach_file_to_content_element' => 'sys_file_reference',
        'attach_file_to_record'          => 'sys_file_reference',
        'create_content_element_draft'   => 'tt_content',
        'create_page_draft'              => 'pages',
        'create_redirect'                => 'sys_redirect',
        'set_file_alternative_text'      => 'sys_file_metadata',
        'update_fal_asset_meta'          => 'sys_file_metadata',
    ];

    /** The column types whose value is text an editor reads; the lines show the others by their item or state. */
    private const TEXT_TYPES = ['email', 'input', 'json', 'link', 'slug', 'text'];

    /** nr-llm's ApprovalPreviewComparator::MAX_LINES. One more line says how many are left out. */
    private const PREVIEW_LINES = 20;

    /** nr-llm's PREVIEW_EXCERPT_LENGTH. */
    private const PREVIEW_LENGTH = 120;

    /** The quotation marks around a value in a preview line, in German, in English and before nr-llm translated them. */
    private const QUOTATION_MARKS = [['„', '“'], ['“', '”'], ['"', '"']];

    /**
     * @param Closure(string, string, string): array{string, list<string>} $fieldLabel a column's label for a record type: for the reader, and as the preview lines can name it
     */
    public function __construct(private Closure $fieldLabel) {}

    /**
     * @param list<string>     $lines       the preview lines the card shows
     * @param string           $targetTable the table of the call's pending target, or ''
     * @param list<Entry>|null $structured
     *
     * @return array{fullTexts: list<FullText>, furtherValues: list<FullText>}
     */
    public function of(PendingCallView $call, array $lines, string $targetTable, ?array $structured): array
    {
        // Approving the card does not carry out a call a rule refused. Every
        // other call is carried out, also one whose preview failed or says
        // nothing about the text.
        if ($call->refusedByRule) {
            return ['fullTexts' => [], 'furtherValues' => []];
        }

        $arguments = json_decode($call->argumentsJson, true);
        $arguments = is_array($arguments) ? $arguments : [];
        $table     = $call->name === 'create_record_draft' && is_string($arguments['table'] ?? null)
            ? $arguments['table']
            : self::TEXT_TABLES[$call->name] ?? $targetTable;
        $type = $call->name === 'create_content_element_draft' && is_string($arguments['type'] ?? null)
            ? $arguments['type']
            : $this->recordType($table, $arguments);

        $fields = [];
        foreach ($structured ?? [] as $entry) {
            [$label, $lineLabels] = ($this->fieldLabel)($targetTable, $entry['field'], $type);
            $fields[]             = [
                'label'  => $entry['label'] !== '' ? $entry['label'] : $label,
                'lines'  => $entry['label'] !== '' ? [$entry['label'], ...$lineLabels] : $lineLabels,
                'text'   => $entry['proposed'],
                'isText' => $this->isText($this->columnConfig($targetTable, $entry['field'])['type'] ?? 'text', $entry['proposed']),
            ];
        }

        [$named, $unnamed] = $this->textsOfArguments($table, $type, $arguments, array_column($structured ?? [], 'field'), $lines);
        $cut               = count($call->previewLines) > self::PREVIEW_LINES;
        $texts             = [];
        $values            = [];
        foreach ($this->notShownWhole([...$fields, ...$named], $lines) as $entry) {
            $shown = ['label' => $entry['label'], 'text' => VisibleText::of($entry['text'])];
            if ($entry['isText'] && $entry['text'] !== '' && ($this->isLong($entry['text']) || !$cut)) {
                $texts[] = $shown;
            } elseif ($cut || $entry['lines'] === []) {
                $values[] = $shown;
            }
        }

        foreach ($unnamed as $text) {
            // A short one may be an identifier or a choice. No line can be
            // known to be the one of a text without a field.
            if ($this->isLong($text)) {
                $texts[] = ['label' => '', 'text' => VisibleText::of($text)];
            }
        }

        return ['fullTexts' => $texts, 'furtherValues' => $values];
    }

    /**
     * The texts in a call's arguments, trimmed as nr-llm's tools trim them: the
     * ones that go into a known column, with its label, and the strings whose
     * column is not known.
     *
     * nr-llm's tools name the columns they write at the top level or in
     * `fields`; a FlexForm column holds an object of its fields, and
     * `children` holds the child records of an inline column.
     *
     * @param array<mixed> $arguments
     * @param list<string> $known     the columns that are covered already
     * @param list<string> $lines     the line of a child record that holds all its texts is taken out
     *
     * @return array{list<FieldText>, list<string>}
     */
    private function textsOfArguments(string $table, string $type, array $arguments, array $known, array &$lines): array
    {
        $groups   = [$arguments];
        $children = [];
        if (is_array($arguments['fields'] ?? null)) {
            $groups[] = $arguments['fields'];
            unset($groups[0]['fields']);
        }

        if (is_array($arguments['children'] ?? null)) {
            $children = $arguments['children'];
            unset($groups[0]['children']);
        }

        $named   = [];
        $unnamed = [];
        foreach ($groups as $columns) {
            foreach ($columns as $column => $value) {
                $column = (string) $column;
                if (in_array($column, $known, true)) {
                    continue;
                }

                $columnType = $this->columnConfig($table, $column)['type'] ?? null;
                if ($columnType === null) {
                    $unnamed = [...$unnamed, ...$this->stringsIn([$column => $value])];

                    continue;
                }

                [$label, $lineLabels] = ($this->fieldLabel)($table, $column, $type);
                if (is_scalar($value)) {
                    $named[] = $this->field($label, $lineLabels, $value, $columnType);

                    continue;
                }

                if ($columnType === 'flex' && is_array($value)) {
                    foreach ($value as $name => $text) {
                        if (is_scalar($text)) {
                            $named[] = $this->field($label . ' / ' . $name, array_map(static fn (string $lineLabel): string => $lineLabel . ' / ' . $name, $lineLabels), $text, 'text');
                            unset($value[$name]);
                        }
                    }
                }

                $unnamed = [...$unnamed, ...$this->stringsIn($value)];
            }
        }

        foreach ($children as $column => $records) {
            $column = (string) $column;
            if ($this->columnConfig($table, $column) === []) {
                $unnamed = [...$unnamed, ...$this->stringsIn([$column => $records])];

                continue;
            }

            $childTable           = $this->columnConfig($table, $column)['foreign_table'] ?? null;
            $childTable           = is_string($childTable) ? $childTable : '';
            [$label, $lineLabels] = ($this->fieldLabel)($table, $column, $type);
            foreach (is_array($records) ? array_values($records) : [$records] as $index => $record) {
                if (!is_array($record)) {
                    $unnamed = [...$unnamed, ...$this->stringsIn($record)];

                    continue;
                }

                $childType = $this->recordType($childTable, $record);
                $line      = $this->lineOfChild($lineLabels, $index + 1, $childTable, $childType, $record, $lines);
                if ($line !== null) {
                    array_splice($lines, $line, 1);

                    continue;
                }

                [$texts, $rest] = $this->textsOfArguments($childTable, $childType, $record, [], $lines);
                $unnamed        = [...$unnamed, ...$rest];
                foreach ($texts as $entry) {
                    // The line of a child record holds several fields.
                    $named[] = [...$entry, 'label' => $label . ' ' . ($index + 1) . ' / ' . $entry['label'], 'lines' => []];
                }
            }
        }

        return [$named, $unnamed];
    }

    /**
     * The index of the line that is, from its first to its last character, the
     * one nr-llm writes for a child record with these values. Null in doubt:
     * for a long value, and for one with a quotation mark, which can look like
     * the end of one value and the start of the next.
     *
     * @param list<string> $names
     * @param array<mixed> $record
     * @param list<string> $lines
     */
    private function lineOfChild(array $names, int $number, string $table, string $type, array $record, array $lines): ?int
    {
        $values = [];
        foreach ($record as $column => $value) {
            $column = (string) $column;
            $value  = is_int($value) ? (string) $value : $value;
            if (!is_string($value) || $this->isLong(trim($value)) || preg_match('/["„“”]/u', $value) === 1 || $this->columnConfig($table, $column) === []) {
                return null;
            }

            $label    = implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), ($this->fieldLabel)($table, $column, $type)[1]));
            $values[] = '(?:' . $label . '): ' . (trim($value) === '' ? '\(\p{L}+\)' : '["„“]' . preg_quote(trim($value), '/') . '["“”]');
        }

        $name    = implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), $names));
        $pattern = '/\A(?:' . $name . ') ' . $number . ': ' . implode('; ', $values) . '\z/u';
        foreach ($lines as $index => $line) {
            if (preg_match($pattern, $line) === 1) {
                return $index;
            }
        }

        return null;
    }

    /**
     * The strings in a value, and the object keys that are too long for a
     * name.
     *
     * @return list<string>
     */
    private function stringsIn(mixed $value): array
    {
        $strings = [];
        $values  = [$value];
        while ($values !== []) {
            $next = array_pop($values);
            if (is_string($next)) {
                $strings[] = trim($next);
            }

            // Taken from the end, so put there in reverse.
            foreach (is_array($next) ? array_reverse($next, true) : [] as $key => $entry) {
                $values[] = $entry;
                if (is_string($key) && $this->isLong($key)) {
                    $values[] = $key;
                }
            }
        }

        return $strings;
    }

    /**
     * @param list<string> $lineLabels
     *
     * @return FieldText
     */
    private function field(string $label, array $lineLabels, bool|float|int|string $value, mixed $columnType): array
    {
        $text = is_bool($value) ? ($value ? 'true' : 'false') : trim((string) $value);

        return ['label' => $label, 'lines' => $lineLabels, 'text' => $text, 'isText' => is_string($value) && $this->isText($columnType, $text)];
    }

    /** Whether the value of such a column goes onto the card: a text, or a value too long for the name of an item. */
    private function isText(mixed $type, string $value): bool
    {
        return in_array($type, self::TEXT_TYPES, true) || $this->isLong($value);
    }

    /** Longer than a preview line holds, or with a character that a reader cannot see, a line break included. */
    private function isLong(string $text): bool
    {
        return mb_strlen($text) > self::PREVIEW_LENGTH || VisibleText::hasInvisibleCharacters($text);
    }

    /**
     * The texts that the line of their field does not hold in full.
     *
     * A line counts for one field only, and a field with a longer label comes
     * first: the line of "Block: Title" begins like one of "Block".
     *
     * @param list<FieldText> $entries
     * @param list<string>    $lines
     *
     * @return list<FieldText>
     */
    private function notShownWhole(array $entries, array $lines): array
    {
        $lengths = [];
        foreach ($entries as $index => $entry) {
            $lengths[$index] = 0;
            foreach ($entry['lines'] as $label) {
                $lengths[$index] = max($lengths[$index], mb_strlen($label));
            }
        }

        arsort($lengths);
        foreach (array_keys($lengths) as $index) {
            $line = $this->lineHolding($entries[$index], $lines);
            if ($line !== null) {
                array_splice($lines, $line, 1);
                unset($entries[$index]);
            }
        }

        return array_values($entries);
    }

    /**
     * The index of the line that holds the text in full: as it is, when a
     * reader sees every character of it, or spelled out as nr-llm writes a
     * changed section.
     *
     * @param FieldText    $entry
     * @param list<string> $lines
     */
    private function lineHolding(array $entry, array $lines): ?int
    {
        $forms = [str_replace("\n", '\n', VisibleText::spelledOut($entry['text']))];
        if (!VisibleText::hasInvisibleCharacters($entry['text'])) {
            $forms[] = $entry['text'];
        }

        foreach ($lines as $index => $line) {
            foreach ($entry['lines'] as $label) {
                // nr-llm words a number, a date, a choice and an emptied field
                // itself, so their line counts as it is.
                if (str_starts_with($line, $label . ': ')
                    && (!$entry['isText'] || $entry['text'] === '' || $this->endsWithValue($line, $label, $forms))
                ) {
                    return $index;
                }
            }
        }

        return null;
    }

    /**
     * @param list<string> $forms
     */
    private function endsWithValue(string $line, string $label, array $forms): bool
    {
        // The lines of a new redirect say "(new)" after the value.
        foreach ([$line, preg_replace('/ \(\p{L}+\)$/u', '', $line) ?? $line] as $end) {
            foreach ($forms as $form) {
                if ($end === $label . ': ' . $form) {
                    return true;
                }

                // nr-llm cuts a longer value in quotation marks.
                foreach (mb_strlen($form) > self::PREVIEW_LENGTH ? [] : self::QUOTATION_MARKS as [$open, $close]) {
                    if (str_ends_with($end, $open . $form . $close)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * The type of the record the arguments describe, which can give a column
     * a label of its own; '' where they do not name it.
     *
     * @param array<mixed> $arguments
     */
    private function recordType(string $table, array $arguments): string
    {
        $column = $this->tca($table, 'ctrl', 'type');
        if (!is_string($column)) {
            return '';
        }

        $fields = is_array($arguments['fields'] ?? null) ? $arguments['fields'] : [];
        $type   = $fields[$column] ?? $arguments[$column] ?? '';

        return is_string($type) || is_int($type) ? (string) $type : '';
    }

    /**
     * @return array<mixed> the column's TCA config, empty for a column the table does not have
     */
    private function columnConfig(string $table, string $column): array
    {
        $config = $this->tca($table, 'columns', $column, 'config');

        return is_array($config) ? $config : [];
    }

    private function tca(string ...$path): mixed
    {
        $value = $GLOBALS['TCA'] ?? null;
        foreach ($path as $key) {
            $value = is_array($value) ? ($value[$key] ?? null) : null;
        }

        return $value;
    }
}

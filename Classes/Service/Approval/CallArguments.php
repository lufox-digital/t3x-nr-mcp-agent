<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service\Approval;

use Closure;

/**
 * The values in the arguments of a call, trimmed as nr-llm's tools trim them:
 * the ones that go into a known column, with its label, and the strings whose
 * column is not known.
 *
 * nr-llm's tools name the columns they write at the top level or in `fields`; a
 * FlexForm column holds an object of its fields, and `children` holds the child
 * records of an inline column.
 */
final class CallArguments
{
    /** The column types whose value is text an editor reads; the lines show the others by their item or state. */
    private const TEXT_TYPES = ['email', 'input', 'json', 'link', 'slug', 'text'];

    /** Columns that only say which record it is. */
    private const IDENTIFIERS = ['l10n_parent', 'l10n_source', 'l18n_parent', 'pid', 'uid'];

    /** @var list<ProposedValue> */
    private array $values = [];

    /** @var list<string> */
    private array $unnamed = [];

    /**
     * @param Closure(string, string, string): array{string, list<string>} $fieldLabel a column's label for a record type: for the reader, and as the preview lines can name it
     */
    public function __construct(
        private readonly Closure $fieldLabel,
        private readonly PreviewLines $lines,
    ) {}

    /**
     * @param array<mixed> $arguments
     * @param list<string> $known     the columns whose value comes from elsewhere
     */
    public function read(string $table, string $type, array $arguments, array $known): void
    {
        $fields   = is_array($arguments['fields'] ?? null) ? $arguments['fields'] : [];
        $children = is_array($arguments['children'] ?? null) ? $arguments['children'] : [];
        $top      = array_filter(
            $arguments,
            static fn (mixed $value, int|string $column): bool => !is_array($value) || !in_array($column, ['fields', 'children'], true),
            ARRAY_FILTER_USE_BOTH,
        );

        foreach ([$top, $fields] as $columns) {
            foreach ($columns as $column => $value) {
                if (!in_array((string) $column, $known, true)) {
                    $this->readColumn($table, $type, (string) $column, $value);
                }
            }
        }

        foreach ($children as $column => $records) {
            $this->readChildren($table, $type, (string) $column, $records);
        }
    }

    /**
     * @return list<ProposedValue>
     */
    public function values(): array
    {
        return $this->values;
    }

    /**
     * The strings without a known column, and the object keys that are too
     * long for a name.
     *
     * @return list<string>
     */
    public function unnamed(): array
    {
        return $this->unnamed;
    }

    /** Whether the value of such a column is a text, or too long for the name of an item. */
    public static function isText(string $table, string $column, string $value): bool
    {
        return in_array(self::columnConfig($table, $column)['type'] ?? 'text', self::TEXT_TYPES, true) || ProposedValue::isLong($value);
    }

    /**
     * The type of the record the arguments describe, which can give a column
     * a label of its own; '' where they do not name it.
     *
     * @param array<mixed> $arguments
     */
    public static function recordType(string $table, array $arguments): string
    {
        $column = self::tca($table, 'ctrl', 'type');
        if (!is_string($column)) {
            return '';
        }

        $fields = is_array($arguments['fields'] ?? null) ? $arguments['fields'] : [];
        $type   = $fields[$column] ?? $arguments[$column] ?? '';

        return is_string($type) || is_int($type) ? (string) $type : '';
    }

    private function readColumn(string $table, string $type, string $column, mixed $value): void
    {
        $columnType = self::columnConfig($table, $column)['type'] ?? null;
        if ($columnType === null) {
            $this->readUnnamed([$column => $value]);

            return;
        }

        if (in_array($column, self::IDENTIFIERS, true)) {
            return;
        }

        [$label, $lineLabels] = ($this->fieldLabel)($table, $column, $type);
        if (is_scalar($value)) {
            $this->values[] = self::value($label, $lineLabels, $value, self::isText($table, $column, self::asText($value)));

            return;
        }

        if ($columnType === 'flex' && is_array($value)) {
            $value = $this->readFlexForm($label, $lineLabels, $value);
        }

        $this->readUnnamed($value);
    }

    /**
     * @param list<string> $lineLabels
     * @param array<mixed> $fields
     *
     * @return array<mixed> what is no value of a field
     */
    private function readFlexForm(string $label, array $lineLabels, array $fields): array
    {
        foreach ($fields as $name => $value) {
            if (is_scalar($value)) {
                $names          = array_map(static fn (string $lineLabel): string => $lineLabel . ' / ' . $name, $lineLabels);
                $this->values[] = self::value($label . ' / ' . $name, $names, $value, true);
                unset($fields[$name]);
            }
        }

        return $fields;
    }

    private function readChildren(string $table, string $type, string $column, mixed $records): void
    {
        $config = self::columnConfig($table, $column);
        if ($config === []) {
            $this->readUnnamed([$column => $records]);

            return;
        }

        $childTable           = is_string($config['foreign_table'] ?? null) ? $config['foreign_table'] : '';
        [$label, $lineLabels] = ($this->fieldLabel)($table, $column, $type);
        foreach (is_array($records) ? array_values($records) : [$records] as $index => $record) {
            if (is_array($record)) {
                $this->readChild($label, $lineLabels, $index + 1, $childTable, $record);
            } else {
                $this->readUnnamed($record);
            }
        }
    }

    /**
     * @param list<string> $lineLabels
     * @param array<mixed> $record
     */
    private function readChild(string $label, array $lineLabels, int $number, string $table, array $record): void
    {
        $child = new self($this->fieldLabel, $this->lines);
        $child->read($table, self::recordType($table, $record), $record, []);
        $this->unnamed = [...$this->unnamed, ...$child->unnamed];

        // Only when the line says something about everything in the record.
        if (count($child->values) === count($record) && $this->lines->holdRecord($lineLabels, $number, $child->values)) {
            return;
        }

        foreach ($child->values as $value) {
            $this->values[] = new ProposedValue($label . ' ' . $number . ' / ' . $value->label, [], $value->text, $value->isText);
        }
    }

    private function readUnnamed(mixed $value): void
    {
        $values = [$value];
        while ($values !== []) {
            $next = array_pop($values);
            if (is_string($next)) {
                $this->unnamed[] = trim($next);
            }

            // Taken from the end, so put there in reverse.
            foreach (is_array($next) ? array_reverse($next, true) : [] as $key => $entry) {
                $values[] = $entry;
                if (is_string($key) && ProposedValue::isLong($key)) {
                    $values[] = $key;
                }
            }
        }
    }

    /**
     * @param list<string> $lineLabels
     */
    private static function value(string $label, array $lineLabels, bool|float|int|string $value, bool $isText): ProposedValue
    {
        return new ProposedValue($label, $lineLabels, self::asText($value), is_string($value) && $isText);
    }

    private static function asText(bool|float|int|string $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return trim((string) $value);
    }

    /**
     * @return array<mixed> the column's TCA config, empty for a column the table does not have
     */
    private static function columnConfig(string $table, string $column): array
    {
        $config = self::tca($table, 'columns', $column, 'config');

        return is_array($config) ? $config : [];
    }

    private static function tca(string ...$path): mixed
    {
        $value = $GLOBALS['TCA'] ?? null;
        foreach ($path as $key) {
            $value = is_array($value) ? ($value[$key] ?? null) : null;
        }

        return $value;
    }
}

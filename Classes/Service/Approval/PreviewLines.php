<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service\Approval;

use Netresearch\NrMcpAgent\Service\VisibleText;

/**
 * nr-llm's preview lines of one call, asked whether they hold a value in full.
 *
 * Nothing is read out of a line. A line counts for the field it names, and for
 * one field only: a line that answered yes is not asked again.
 */
final class PreviewLines
{
    /** The quotation marks around a value in a line, in German, in English and before nr-llm translated them. */
    private const QUOTATION_MARKS = [['„', '“'], ['“', '”'], ['"', '"']];

    /** @var array<string, string> the label of the field each line belongs to */
    private array $labelOfLine = [];

    /**
     * @param list<string> $lines
     */
    public function __construct(private array $lines) {}

    /**
     * The values that no line holds in full, in their order.
     *
     * @param list<ProposedValue> $values
     *
     * @return list<ProposedValue>
     */
    public function without(array $values): array
    {
        foreach ($this->lines as $line) {
            $this->labelOfLine[$line] = self::longestLabel($line, $values);
        }

        return array_values(array_filter($values, fn (ProposedValue $value): bool => !$this->holds($value)));
    }

    /**
     * Whether a line is, from its first to its last character, the one nr-llm
     * writes for a child record with these values. No in doubt: for a long
     * value, and for one with a quotation mark, which can look like the end of
     * one value and the start of the next.
     *
     * @param list<string>        $names  of the column that holds the child records
     * @param list<ProposedValue> $values
     */
    public function holdRecord(array $names, int $number, array $values): bool
    {
        $patterns = [];
        foreach ($values as $value) {
            if (ProposedValue::isLong($value->text) || preg_match('/["„“”]/u', $value->text) === 1) {
                return false;
            }

            $patterns[] = self::oneOf($value->lineLabels) . ': '
                . ($value->text === '' ? '\(\p{L}+\)' : '["„“]' . preg_quote($value->text, '/') . '["“”]');
        }

        return $this->take(static fn (string $line): bool => preg_match(
            '/\A' . self::oneOf($names) . ' ' . $number . ': ' . implode('; ', $patterns) . '\z/u',
            $line,
        ) === 1);
    }

    private function holds(ProposedValue $value): bool
    {
        // As it is, when a reader sees every character of it, or spelled out
        // as nr-llm writes a changed section.
        $forms = [str_replace("\n", '\n', VisibleText::spelledOut($value->text))];
        if (!VisibleText::hasInvisibleCharacters($value->text)) {
            $forms[] = $value->text;
        }

        // nr-llm words a number, a date, a choice and an emptied field itself,
        // so their line counts as it is.
        $wordedByNrLlm = !$value->isText || $value->text === '';

        foreach ($value->lineLabels as $label) {
            if ($this->take(fn (string $line): bool => ($this->labelOfLine[$line] ?? '') === $label
                && ($wordedByNrLlm || self::endsWithOneOf($line, $label, $forms)))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The line of "Block: Title" begins like one of "Block", so the longest
     * label counts.
     *
     * @param list<ProposedValue> $values
     */
    private static function longestLabel(string $line, array $values): string
    {
        $longest = '';
        foreach ($values as $value) {
            foreach ($value->lineLabels as $label) {
                if (strlen($label) > strlen($longest) && str_starts_with($line, $label . ': ')) {
                    $longest = $label;
                }
            }
        }

        return $longest;
    }

    /**
     * @param callable(string): bool $isTheLine
     */
    private function take(callable $isTheLine): bool
    {
        foreach ($this->lines as $index => $line) {
            if ($isTheLine($line)) {
                array_splice($this->lines, $index, 1);

                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $forms
     */
    private static function endsWithOneOf(string $line, string $label, array $forms): bool
    {
        // The lines of a new redirect say "(new)" after the value.
        $ends = [$line, preg_replace('/ \(\p{L}+\)$/u', '', $line) ?? $line];
        foreach ($forms as $form) {
            if (in_array($label . ': ' . $form, $ends, true) || self::endsWithQuoted($ends, $form)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $ends
     */
    private static function endsWithQuoted(array $ends, string $form): bool
    {
        // nr-llm cuts a longer value in quotation marks.
        if (mb_strlen($form) > ProposedValue::PREVIEW_LENGTH) {
            return false;
        }

        foreach (self::QUOTATION_MARKS as [$open, $close]) {
            foreach ($ends as $end) {
                if (str_ends_with($end, $open . $form . $close)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<string> $names
     */
    private static function oneOf(array $names): string
    {
        return '(?:' . implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), $names)) . ')';
    }
}

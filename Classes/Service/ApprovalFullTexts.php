<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service;

use Closure;
use Netresearch\NrLlm\Service\Agent\Inbox\PendingCallView;
use Netresearch\NrMcpAgent\Service\Approval\CallArguments;
use Netresearch\NrMcpAgent\Service\Approval\PreviewLines;
use Netresearch\NrMcpAgent\Service\Approval\ProposedValue;

/**
 * The proposed values of a call that its preview lines do not hold in full.
 *
 * nr-llm's preview lines hold at most 120 characters of a value, and only the
 * section that changes where the stored or the new value is longer. A preview
 * holds at most 20 lines. The values come from nr-llm's structured preview
 * ({@see StructuredPreview}), else from the arguments of the call
 * ({@see CallArguments}): most tools that create a record or set the texts of
 * a file send no structured preview, and a tool of an external MCP server
 * sends no preview at all.
 *
 * The values are raw and chosen by the model, markup included: the chat
 * renders them as text only. Characters a reader cannot see are spelled out
 * ({@see VisibleText}), line breaks are kept.
 *
 * @phpstan-import-type Entry from StructuredPreview
 *
 * The label is '' for a text without a known field.
 *
 * @phpstan-type FullText array{label: string, text: string}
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

    /** nr-llm's ApprovalPreviewComparator::MAX_LINES. One more line says how many are left out. */
    private const PREVIEW_LINES = 20;

    /**
     * @param Closure(string, string, string): array{string, list<string>} $fieldLabel a column's label for a record type: for the reader, and as the preview lines can name it
     */
    public function __construct(private Closure $fieldLabel) {}

    /**
     * @param list<string>     $previewLines the preview lines the card shows
     * @param string           $targetTable  the table of the call's pending target, or ''
     * @param list<Entry>|null $structured
     *
     * @return array{fullTexts: list<FullText>, furtherValues: list<FullText>} the texts, each for a box of its own, and the short values for one list
     */
    public function of(PendingCallView $call, array $previewLines, string $targetTable, ?array $structured): array
    {
        $shown = ['fullTexts' => [], 'furtherValues' => []];

        // Approving the card does not carry out a call a rule refused. Every
        // other call is carried out, also one whose preview failed or says
        // nothing about a value.
        if ($call->refusedByRule) {
            return $shown;
        }

        $arguments = json_decode($call->argumentsJson, true);
        $arguments = is_array($arguments) ? $arguments : [];
        $table     = $this->tableOf($call->name, $arguments, $targetTable);
        $type      = $call->name === 'create_content_element_draft' && is_string($arguments['type'] ?? null)
            ? $arguments['type']
            : CallArguments::recordType($table, $arguments);

        $lines = new PreviewLines($previewLines);
        $read  = new CallArguments($this->fieldLabel, $lines);
        $read->read($table, $type, $arguments, array_column($structured ?? [], 'field'));

        $cut = count($call->previewLines) > self::PREVIEW_LINES;
        foreach ($lines->without([...$this->structuredValues($targetTable, $type, $structured ?? []), ...$read->values()]) as $value) {
            // A full preview can lack many short texts: they stand in the list.
            $inBox                                           = $value->isText && $value->text !== '' && (!$cut || ProposedValue::isLong($value->text));
            $shown[$inBox ? 'fullTexts' : 'furtherValues'][] = ['label' => $value->label, 'text' => VisibleText::of($value->text)];
        }

        foreach ($read->unnamed() as $text) {
            // A short one may be an identifier or a choice. No line can be
            // known to be the one of a text without a field.
            if (ProposedValue::isLong($text)) {
                $shown['fullTexts'][] = ['label' => '', 'text' => VisibleText::of($text)];
            }
        }

        return $shown;
    }

    /**
     * @param array<mixed> $arguments
     */
    private function tableOf(string $tool, array $arguments, string $targetTable): string
    {
        if ($tool === 'create_record_draft' && is_string($arguments['table'] ?? null)) {
            return $arguments['table'];
        }

        return self::TEXT_TABLES[$tool] ?? $targetTable;
    }

    /**
     * @param list<Entry> $structured
     *
     * @return list<ProposedValue>
     */
    private function structuredValues(string $table, string $type, array $structured): array
    {
        $values = [];
        foreach ($structured as $entry) {
            [$label, $lineLabels] = ($this->fieldLabel)($table, $entry['field'], $type);
            if ($entry['label'] !== '') {
                $label      = $entry['label'];
                $lineLabels = [$label, ...$lineLabels];
            }

            $values[] = new ProposedValue($label, $lineLabels, $entry['proposed'], CallArguments::isText($table, $entry['field'], $entry['proposed']));
        }

        return $values;
    }
}

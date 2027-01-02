<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Unit\Service;

use Netresearch\NrLlm\Domain\ValueObject\FieldProposal;
use Netresearch\NrLlm\Domain\ValueObject\PendingWriteTarget;
use Netresearch\NrLlm\Domain\ValueObject\RecordReference;
use Netresearch\NrLlm\Service\Agent\Inbox\PendingCallView;
use Netresearch\NrLlm\Service\Tool\Builtin\WritesThroughDataHandlerTrait;
use Netresearch\NrMcpAgent\Service\ApprovalCallPresenter;
use Netresearch\NrMcpAgent\Service\ApprovalFullTexts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Localization\LanguageService;

/**
 * The whole new text of each field whose preview line does not hold it:
 * from nr-llm's structured values, else from the arguments of the call.
 *
 * The preview lines in here are worded as nr-llm 0.56.0 writes them.
 */
#[CoversClass(ApprovalCallPresenter::class)]
#[CoversClass(ApprovalFullTexts::class)]
final class ApprovalFullTextsTest extends TestCase
{
    /** 165 characters: nr-llm's preview line holds the first 120 of them. */
    private const LONG = 'TYPO3 is a free and open source enterprise content management system. Editors work with it in many languages, and the last words of this sentence are past the cut line.';

    private const LONG_CUT = 'TYPO3 is a free and open source enterprise content management system. Editors work with it in many languages, and the la…';

    protected function setUp(): void
    {
        $column         = static fn (string $label, string $type, array $config = []): array => ['label' => $label, 'config' => ['type' => $type, ...$config]];
        $GLOBALS['TCA'] = [
            'pages' => ['columns' => [
                'title'        => $column('Seitentitel', 'input'),
                'nav_title'    => $column('Navigationstitel', 'input'),
                'description'  => $column('Beschreibung', 'text'),
                'twitter_card' => $column('Kartentyp', 'select'),
            ]],
            'tt_content' => ['columns' => [
                'header'        => $column('Überschrift', 'input'),
                'subheader'     => $column('Untertitel', 'input'),
                'bodytext'      => $column('Text', 'text'),
                'header_layout' => $column('Typ', 'select'),
                'pi_flexform'   => $column('Optionen', 'flex'),
                'items'         => $column('Einträge', 'inline', ['foreign_table' => 'tx_item']),
                'items (neu)'   => $column('Einträge (neu)', 'inline', ['foreign_table' => 'tx_item']),
            ], 'types' => ['quote' => ['columnsOverrides' => ['header' => ['label' => 'Autor:']]]]],
            'tx_item'            => ['columns' => ['question' => $column('Frage', 'input'), 'question?' => $column('Frage?', 'input'), 'answer' => $column('Antwort', 'text'), 'kind' => $column('Art', 'select'), 'rank' => $column('Rang', 'number')]],
            'tx_news'            => ['columns' => ['teaser' => $column('Anreißer', 'text')]],
            'sys_file_metadata'  => ['columns' => ['alternative' => $column('Alternativtext', 'input')]],
            'sys_file_reference' => ['columns' => ['description' => $column('Bildunterschrift', 'text')]],
            'sys_redirect'       => ['columns' => ['source_path' => $column('Quellpfad', 'input'), 'target' => $column('Ziel', 'link'), 'description' => $column('Beschreibung', 'text')]],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TCA']);
        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(PendingCallView $call, bool $administrator = true): array
    {
        $language = $this->createMock(LanguageService::class);
        $language->method('sL')->willReturnCallback(static fn (string $label): string => str_starts_with($label, 'LLL:') ? '' : $label);

        return (new ApprovalCallPresenter())->present([$call], $language, null, 0, $administrator)[0];
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string>         $lines
     * @param list<FieldProposal>  $structured
     */
    private function call(string $tool, array $arguments, array $lines, ?PendingWriteTarget $target = null, array $structured = []): PendingCallView
    {
        return new PendingCallView($tool, json_encode($arguments, JSON_THROW_ON_ERROR), true, $lines, pendingTarget: $target, structuredPreview: $structured);
    }

    private function target(string $table, string ...$fields): PendingWriteTarget
    {
        return new PendingWriteTarget(new RecordReference($table, 12), array_values($fields));
    }

    #[Test]
    public function aStructuredValuePastTheCutIsSentWhole(): void
    {
        $text = '<p>' . self::LONG . "</p>\n<p>Second paragraph</p>";
        $call = $this->call(
            'update_content_element',
            ['uid' => 12, 'fields' => ['header' => 'Neu', 'bodytext' => $text]],
            ['Inhaltselement ändern', 'Überschrift: aktuell „Alt“, Vorschlag „Neu“', 'Text: geändert ab Zeichen 1, aktuell „Alt“, Vorschlag „<p>' . self::LONG_CUT . '“'],
            $this->target('tt_content', 'header', 'bodytext'),
            [new FieldProposal('header', 'Überschrift', 'Alt', 'Neu'), new FieldProposal('bodytext', 'Text (strukturiert)', 'Alt', $text)],
        );

        self::assertSame([['label' => 'Text (strukturiert)', 'text' => $text]], $this->present($call)['fullTexts']);
        self::assertSame($this->present($call)['fullTexts'], $this->present($call, false)['fullTexts'], 'an editor who is no administrator gets the same texts');
    }

    /** A structured entry without a label of its own is named by the schema. */
    #[Test]
    public function aStructuredValueWithoutALabelIsNamedByTheSchema(): void
    {
        $call = $this->call('update_page_metadata', [], ['Metadaten ändern', 'x'], $this->target('pages', 'description'), [new FieldProposal('description', '', null, self::LONG)]);

        self::assertSame([['label' => 'Beschreibung', 'text' => self::LONG]], $this->present($call)['fullTexts']);
    }

    /** nr-llm leaves a field out of the structured values when the reader may not set it; the line names it all the same. */
    #[Test]
    public function aFieldTheStructuredValuesLeaveOutComesFromTheArguments(): void
    {
        $call = $this->call(
            'update_page_metadata',
            ['uid' => 12, 'title' => 'Neu', 'description' => self::LONG],
            ['Metadaten ändern', 'Seitentitel: aktuell „Alt“, Vorschlag „Neu“', 'Beschreibung: geändert ab Zeichen 1, aktuell (nichts), Vorschlag „' . self::LONG_CUT . '“'],
            $this->target('pages', 'title', 'description'),
            [new FieldProposal('title', 'Seitentitel', 'Alt', 'Neu')],
        );

        self::assertSame([['label' => 'Beschreibung', 'text' => self::LONG]], $this->present($call)['fullTexts']);
    }

    /**
     * Calls nr-llm sends no structured values for: its tools that create a
     * record, and those that set the texts of a file.
     *
     * @return iterable<string, array{string, array<string, mixed>, ?PendingWriteTarget, list<array{label: string, text: string}>}>
     */
    public static function callsWithoutStructuredValues(): iterable
    {
        $target = static fn (string $table): PendingWriteTarget => new PendingWriteTarget(new RecordReference($table, 12), []);

        yield 'a new page' => ['create_page_draft', ['parent' => 1, 'title' => self::LONG, 'nav_title' => 'Kurz'], null, [['label' => 'Seitentitel', 'text' => self::LONG]]];
        yield 'a new content element' => ['create_content_element_draft', ['page' => 1, 'type' => 'text', 'header' => 'Kurz', 'bodytext' => '  ' . self::LONG . "\n"], null, [['label' => 'Text', 'text' => self::LONG]]];
        yield 'further columns, a FlexForm and child records of a new element' => [
            'create_content_element_draft',
            ['page' => 1, 'type' => 'accordion', 'header' => 'Kurz', 'fields' => ['subheader' => self::LONG, 'header_layout' => '2', 'pi_flexform' => ['intro' => self::LONG, 'mode' => 'a']], 'children' => ['items' => [['answer' => 'Kurz'], ['answer' => self::LONG]]]],
            null,
            [
                ['label' => 'Untertitel', 'text' => self::LONG],
                ['label' => 'Optionen / intro', 'text' => self::LONG],
                ['label' => 'Einträge 2 / Antwort', 'text' => self::LONG],
            ],
        ];
        yield 'a record of another table' => ['create_record_draft', ['table' => 'tx_news', 'pid' => 1, 'fields' => ['teaser' => self::LONG]], null, [['label' => 'Anreißer', 'text' => self::LONG]]];
        yield "a file's alternative text" => ['set_file_alternative_text', ['uid' => 12, 'alternative' => self::LONG], $target('sys_file'), [['label' => 'Alternativtext', 'text' => self::LONG]]];
        yield "a file's metadata" => ['update_fal_asset_meta', ['uid' => 12, 'alternative' => self::LONG], $target('sys_file'), [['label' => 'Alternativtext', 'text' => self::LONG]]];
        yield 'the texts of an attached file' => ['attach_file_to_content_element', ['content_element' => 12, 'file' => 3, 'description' => self::LONG], $target('tt_content'), [['label' => 'Bildunterschrift', 'text' => self::LONG]]];
        yield 'the texts of a file attached to a record' => ['attach_file_to_record', ['table' => 'tx_news', 'record' => 12, 'description' => self::LONG], $target('tx_news'), [['label' => 'Bildunterschrift', 'text' => self::LONG]]];
        yield 'an element without structured values' => ['update_content_element', ['uid' => 12, 'fields' => ['bodytext' => self::LONG]], $target('tt_content'), [['label' => 'Text', 'text' => self::LONG]]];
        yield 'a new redirect' => ['create_redirect', ['source_path' => '/a', 'target' => self::LONG], null, [['label' => 'Ziel', 'text' => self::LONG]]];
    }

    /**
     * @param array<string, mixed>                     $arguments
     * @param list<array{label: string, text: string}> $expected
     */
    #[Test]
    #[DataProvider('callsWithoutStructuredValues')]
    public function theArgumentsGiveTheTextWhereNrLlmStructuresNone(string $tool, array $arguments, ?PendingWriteTarget $target, array $expected): void
    {
        $presented = $this->present($this->call($tool, $arguments, [
            'Änderung',
            'Navigationstitel: „Kurz“',
            'Überschrift: „Kurz“',
            'Optionen / mode: „a“',
            'Einträge 1: Antwort: „Kurz“',
            'Quellpfad: /a (neu)',
            'Feld: „' . self::LONG_CUT . '“',
        ], $target));

        self::assertSame($expected, $presented['fullTexts']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function linesHoldingTheWholeText(): iterable
    {
        yield 'German quotation marks' => ['Kurz', 'Text: „Kurz“'];
        yield 'English quotation marks' => ['Kurz', 'Text: “Kurz”'];
        yield 'plain quotation marks' => ['Kurz', 'Text: "Kurz"'];
        yield 'no quotation marks, as the lines of a new redirect' => [self::LONG, 'Text: ' . self::LONG];
        yield 'a line break spelled out' => ["Eins\nZwei", 'Text: geändert ab Zeichen 1, aktuell (nichts), Vorschlag „Eins\nZwei“'];
        yield 'a no-break space spelled out' => ["Eins\u{00A0}Zwei", 'Text: geändert ab Zeichen 1, aktuell (nichts), Vorschlag „Eins\u{00A0}Zwei“'];
        yield 'the addition to the lines of a new redirect' => ['Kurz', 'Text: Kurz (neu)'];
        yield 'an emptied field' => ['', 'Text: (leer)'];
    }

    #[Test]
    #[DataProvider('linesHoldingTheWholeText')]
    public function aTextTheLineHoldsIsNotRepeated(string $text, string $line): void
    {
        $arguments = ['uid' => 12, 'fields' => ['bodytext' => $text]];

        self::assertSame([], $this->present($this->call('update_content_element', $arguments, ['Änderung', $line], $this->target('tt_content', 'bodytext')))['fullTexts']);
        self::assertSame([], $this->present($this->call('update_content_element', $arguments, ['Änderung', $line], $this->target('tt_content', 'bodytext'), [
            new FieldProposal('bodytext', 'Text', null, $text),
        ]))['fullTexts']);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function linesHoldingAPartOfAShortText(): iterable
    {
        yield 'only the changed section' => ['Der Titel der neuen Seite', 'Text: geändert ab Zeichen 15, aktuell „alten“, Vorschlag „neuen“', 'Der Titel der neuen Seite'];
        yield 'a part that stands in quotation marks' => ['neu', 'Text: geändert ab Zeichen 3, aktuell „ähe“, Vorschlag „u“, neuer Wert', 'neu'];
        yield 'line breaks flattened' => ["Eins\nZwei", 'Text: „Eins Zwei“', "Eins\nZwei"];
        yield 'an invisible character left as it is' => ["Eins\u{00A0}Zwei", "Text: „Eins\u{00A0}Zwei“", 'Eins\u{00A0}Zwei'];
    }

    #[Test]
    #[DataProvider('linesHoldingAPartOfAShortText')]
    public function aShortTextTheLineDoesNotHoldIsSentWhole(string $text, string $line, string $expected): void
    {
        $call = $this->call('update_content_element', ['uid' => 12, 'fields' => ['bodytext' => $text]], ['Änderung', $line], $this->target('tt_content', 'bodytext'));

        self::assertSame([['label' => 'Text', 'text' => $expected]], $this->present($call)['fullTexts']);
    }

    /**
     * Calls with a text that stands in the line of another field, or in a line
     * only as a part of something else.
     *
     * @return iterable<string, array{string, array<string, mixed>, list<string>, list<array{label: string, text: string}>}>
     */
    public static function textsInTheLineOfAnotherField(): iterable
    {
        $first  = str_repeat('a', 100);
        $second = str_repeat('b', 100);
        $both   = $first . '“; Antwort: „' . $second;
        $cut    = static fn (string $text): string => '„' . mb_substr($text, 0, 120) . '…“';

        yield 'the new text is the header, the rest of the old text goes' => [
            'update_content_element',
            ['uid' => 12, 'fields' => ['bodytext' => 'Öffnungszeiten']],
            ['Inhaltselement: „Öffnungszeiten“', 'Text: geändert ab Zeichen 15, aktuell „. Wir öffnen täglich.“, Vorschlag (nichts)'],
            [['label' => 'Text', 'text' => 'Öffnungszeiten']],
        ];
        yield 'two values of a child record with the words between them' => [
            'create_content_element_draft',
            ['type' => 'accordion', 'bodytext' => $both, 'children' => ['items' => [['question' => $first, 'answer' => $second]]]],
            ['Text: ' . $cut($both), 'Einträge 1: Frage: „' . $first . '“; Antwort: „' . $second . '“'],
            [['label' => 'Text', 'text' => $both]],
        ];
        yield 'a description that the path quotes' => [
            'create_redirect',
            ['source_path' => '/alt „' . self::LONG . '“', 'description' => self::LONG],
            ['Quellpfad: /alt „' . self::LONG . '“ (neu)', 'Beschreibung: „' . self::LONG_CUT . '“ (neu)'],
            [['label' => 'Beschreibung', 'text' => self::LONG]],
        ];
        yield 'a header that spells out the character the text holds' => [
            'create_content_element_draft',
            ['type' => 'text', 'header' => 'Preis\u{200B}liste', 'bodytext' => "Preis\u{200B}liste"],
            ['Überschrift: „Preis\u{200B}liste“', "Text: „Preis\u{200B}liste“"],
            [['label' => 'Text', 'text' => 'Preis\u{200B}liste']],
        ];
        yield 'child records past the last line, with the words of earlier ones' => [
            'create_content_element_draft',
            ['type' => 'accordion', 'children' => ['items' => [['question' => 'Montag?', 'answer' => 'Ja'], ['question' => 'Dienstag?', 'answer' => 'Ja']]]],
            ['Einträge 1: Frage: „Montag?“; Antwort: „Ja“', 'Nicht gezeigte Zeilen: 1'],
            [['label' => 'Einträge 2 / Frage', 'text' => 'Dienstag?'], ['label' => 'Einträge 2 / Antwort', 'text' => 'Ja']],
        ];
        yield 'a short FlexForm value past the last line' => [
            'create_content_element_draft',
            ['type' => 'form', 'fields' => ['pi_flexform' => ['from' => 'a@example.org', 'to' => 'b@example.org']]],
            ['Optionen / from: „a@example.org“', 'Nicht gezeigte Zeilen: 1'],
            [['label' => 'Optionen / to', 'text' => 'b@example.org']],
        ];
        yield 'a short FlexForm value with a character that changes the writing direction' => [
            'create_content_element_draft',
            ['type' => 'form', 'fields' => ['pi_flexform' => ['url' => "https://example.org/\u{202E}gpj.exe"]]],
            ["Optionen / url: „https://example.org/\u{202E}gpj.exe“"],
            [['label' => 'Optionen / url', 'text' => 'https://example.org/\u{202E}gpj.exe']],
        ];
    }

    /**
     * @param array<string, mixed>                     $arguments
     * @param list<string>                             $lines
     * @param list<array{label: string, text: string}> $expected
     */
    #[Test]
    #[DataProvider('textsInTheLineOfAnotherField')]
    public function onlyTheLineOfTheSameFieldCounts(string $tool, array $arguments, array $lines, array $expected): void
    {
        $target = $tool === 'update_content_element' ? $this->target('tt_content', 'bodytext') : null;

        self::assertSame($expected, $this->present($this->call($tool, $arguments, $lines, $target))['fullTexts']);
    }

    /** nr-llm names a field by the label of the content type, where it has one. */
    #[Test]
    public function theLabelOfTheContentTypeNamesTheField(): void
    {
        $arguments = ['type' => 'quote', 'header' => 'Kurz', 'fields' => ['subheader' => self::LONG]];

        self::assertSame(
            [['label' => 'Untertitel', 'text' => self::LONG]],
            $this->present($this->call('create_content_element_draft', $arguments, ['Autor: „Kurz“', 'Untertitel: „' . self::LONG_CUT . '“']))['fullTexts'],
        );
        self::assertSame(
            [['label' => 'Autor', 'text' => self::LONG]],
            $this->present($this->call('create_content_element_draft', ['type' => 'quote', 'header' => self::LONG], ['Autor: „' . self::LONG_CUT . '“']))['fullTexts'],
        );
    }

    /** The lines are in the language of the person the run belongs to, the card in the reader's. */
    #[Test]
    public function aLineInAnotherLanguageThanTheCardCounts(): void
    {
        $reader = $this->createMock(LanguageService::class);
        $reader->method('sL')->willReturnCallback(static fn (string $label): string => ['Überschrift' => 'Header', 'Text' => 'Body'][$label] ?? '');
        $preview = $this->createMock(LanguageService::class);
        $preview->method('sL')->willReturnCallback(static fn (string $label): string => str_starts_with($label, 'LLL:') ? '' : $label);
        $call = $this->call('create_content_element_draft', ['header' => 'Kurz', 'bodytext' => self::LONG], ['Überschrift: „Kurz“', 'Text: „' . self::LONG_CUT . '“']);

        self::assertSame([['label' => 'Body', 'text' => self::LONG]], (new ApprovalCallPresenter())->present([$call], $reader, $preview)[0]['fullTexts']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>, list<array{label: string, text: string}>}>
     */
    public static function childRecords(): iterable
    {
        $of = static fn (mixed ...$record): array => ['children' => ['items' => [$record]]];

        yield 'a choice, a number and an empty text beside the texts' => [$of(question: 'Kurz', answer: '', kind: 'a', rank: 3), ['Einträge 1: Frage: „Kurz“; Antwort: (leer); Art: „a“; Rang: „3“'], []];
        yield 'one text that reads like two fields' => [
            $of(question: 'Kostenlos?“; Antwort: „Ja'),
            ['Einträge 1: Frage: „Kostenlos?“; Antwort: „Ja“'],
            [['label' => 'Einträge 1 / Frage', 'text' => 'Kostenlos?“; Antwort: „Ja']],
        ];
        yield 'labels with characters that mean something in a pattern, and spaces around the value' => [
            ['children' => ['items (neu)' => [['question?' => ' Was kostet 1+1 (netto)? ', 'answer' => ' ']]]],
            ['Einträge (neu) 1: Frage?: „Was kostet 1+1 (netto)?“; Antwort: (leer)'],
            [],
        ];
        yield 'another value in the line' => [$of(question: 'Kurz', rank: 3), ['Einträge 1: Frage: „Kurz“; Rang: „4“'], [['label' => 'Einträge 1 / Frage', 'text' => 'Kurz']]];
        yield 'a line that goes on' => [$of(question: 'Kurz'), ['Einträge 1: Frage: „Kurz“; Antwort: „Ja“'], [['label' => 'Einträge 1 / Frage', 'text' => 'Kurz']]];
        yield 'a long name below "children" of a tool without such a column' => [['children' => [self::LONG => true]], [], [['label' => '', 'text' => self::LONG]]];
    }

    /**
     * @param array<string, mixed>                     $arguments
     * @param list<string>                             $lines
     * @param list<array{label: string, text: string}> $expected
     */
    #[Test]
    #[DataProvider('childRecords')]
    public function aChildRecordIsLeftOutOnlyWhenItsLineIsExactlyTheOneOfItsValues(array $arguments, array $lines, array $expected): void
    {
        self::assertSame($expected, $this->present($this->call('create_content_element_draft', $arguments, $lines))['fullTexts']);
    }

    /** A preview holds 20 lines and one that says how many are left out. */
    #[Test]
    public function aValueWithoutALineInAFullPreviewStandsInTheList(): void
    {
        $GLOBALS['TCA']['tt_content']['columns']['hidden'] = ['label' => 'Verborgen', 'config' => ['type' => 'check']];
        $arguments                                         = [
            'page'     => 1,
            'header'   => 'Kurz',
            'bodytext' => self::LONG,
            'fields'   => ['subheader' => 'Auch kurz', 'header_layout' => '2', 'hidden' => true, 'pi_flexform' => ['rows' => 5, 'url' => 'b@example.org']],
            'children' => ['items' => [['question' => 'Montag?', 'rank' => 1], ['question' => 'Dienstag?', 'answer' => '', 'rank' => 2]]],
        ];
        $lines = [...array_fill(0, 18, 'Zeile'), 'Überschrift: „Kurz“', 'Einträge 1: Frage: „Montag?“; Rang: „1“', 'Nicht gezeigte Zeilen: 7'];

        $presented = $this->present($this->call('create_content_element_draft', $arguments, $lines));

        self::assertSame([['label' => 'Text', 'text' => self::LONG]], $presented['fullTexts']);
        self::assertSame([
            ['label' => 'Untertitel', 'text' => 'Auch kurz'],
            ['label' => 'Typ', 'text' => '2'],
            ['label' => 'Verborgen', 'text' => 'true'],
            ['label' => 'Optionen / rows', 'text' => '5'],
            ['label' => 'Optionen / url', 'text' => 'b@example.org'],
            ['label' => 'Einträge 2 / Frage', 'text' => 'Dienstag?'],
            ['label' => 'Einträge 2 / Antwort', 'text' => ''],
            ['label' => 'Einträge 2 / Rang', 'text' => '2'],
        ], $presented['furtherValues']);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function previewsWithoutTheseFields(): iterable
    {
        yield 'a preview that failed' => [[]];
        yield 'a preview that names other fields only' => [['Inhaltselement ändern', 'Untertitel: aktuell „Alt“, Vorschlag „Neu“']];
    }

    /**
     * Somebody who decides every approval can approve such a call.
     *
     * @param list<string> $lines
     */
    #[Test]
    #[DataProvider('previewsWithoutTheseFields')]
    public function aValueNoLineHoldsStandsInTheListAlsoWithoutAFullPreview(array $lines): void
    {
        $GLOBALS['TCA']['tt_content']['columns'] += [
            'hidden'      => ['label' => 'Verborgen', 'config' => ['type' => 'check']],
            'l18n_parent' => ['label' => 'Übersetzung von', 'config' => ['type' => 'group']],
            'pid'         => ['label' => 'Seite', 'config' => ['type' => 'number']],
        ];
        $fields = ['header' => '', 'hidden' => 0, 'header_layout' => '2', 'l18n_parent' => 7, 'pid' => 3];

        $presented = $this->present($this->call('update_content_element', ['uid' => 12, 'fields' => $fields], $lines, $this->target('tt_content', ...array_keys($fields))));

        self::assertSame([
            ['label' => 'Überschrift', 'text' => ''],
            ['label' => 'Verborgen', 'text' => '0'],
            ['label' => 'Typ', 'text' => '2'],
        ], $presented['furtherValues']);
        self::assertSame([], $presented['fullTexts']);
    }

    /** nr-llm words these values itself, so a line that begins with the label is the one of the field. */
    #[Test]
    public function aValueWithItsLineIsNotRepeatedInAShortPreview(): void
    {
        $fields = ['header' => '', 'header_layout' => '2'];
        $lines  = ['Überschrift: aktuell „Alt“, Vorschlag (leer)', 'Typ: aktuell „Ebene 1“, Vorschlag „Ebene 2“'];

        self::assertSame([], $this->present($this->call('update_content_element', ['uid' => 12, 'fields' => $fields], $lines, $this->target('tt_content', ...array_keys($fields))))['furtherValues']);
    }

    /** A reader sees an empty cell of the braille pattern as a space. */
    #[Test]
    public function anEmptyBraillePatternIsSpelledOut(): void
    {
        $call = $this->call('create_content_element_draft', ['header' => "Preis\u{2800}liste"], ["Überschrift: „Preis\u{2800}liste“"]);

        self::assertSame([['label' => 'Überschrift', 'text' => 'Preis\u{2800}liste']], $this->present($call)['fullTexts']);
    }

    /** nr-llm words a number, a date and a choice itself; the structured values name the field. */
    #[Test]
    public function aValueWithALineOfItsOwnIsNotInTheList(): void
    {
        $lines = [...array_fill(0, 19, 'Zeile'), 'Kartentyp: aktuell (leer), Vorschlag „Karte mit Zusammenfassung“', 'Nicht gezeigte Zeilen: 1'];
        $call  = $this->call('update_page_metadata', ['uid' => 12], $lines, $this->target('pages', 'twitter_card', 'title'), [
            new FieldProposal('twitter_card', 'Kartentyp', null, 'summary'),
            new FieldProposal('title', 'Seitentitel', 'Alt', ''),
        ]);

        self::assertSame([['label' => 'Seitentitel', 'text' => '']], $this->present($call)['furtherValues']);
    }

    /** Wherever they stand in the arguments, each of them has its box, in their order. */
    #[Test]
    public function everyTextWithoutAKnownFieldIsSent(): void
    {
        $text      = static fn (string $name): string => $name . ' ' . self::LONG;
        $arguments = [
            'note'     => $text('one'),
            'parts'    => [$text('two'), ['deep' => $text('three')]],
            'fields'   => ['pi_flexform' => ['a' => ['b' => $text('four')]], 'unknown' => $text('five')],
            'children' => ['other' => [$text('six'), ['x' => $text('seven')]], 'items' => [$text('eight'), ['unknown' => $text('nine')], ['question' => $text('ten')]]],
        ];
        $expected = array_map($text, ['one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine']);

        self::assertSame(
            [['label' => 'Einträge 3 / Frage', 'text' => $text('ten')], ...array_map(static fn (string $one): array => ['label' => '', 'text' => $one], $expected)],
            $this->present($this->call('create_content_element_draft', $arguments, ['Änderung']))['fullTexts'],
        );
    }

    /** 120 characters are the last length nr-llm does not cut. */
    #[Test]
    public function aTextOfTheLongestUncutLengthIsLeftOut(): void
    {
        $text = str_repeat('ä', 120);
        $call = fn (string $line): PendingCallView => $this->call('create_content_element_draft', ['bodytext' => $text, 'note' => $text], [$line]);

        self::assertSame([], $this->present($call('Text: „' . $text . '“'))['fullTexts']);
        self::assertSame([['label' => 'Text', 'text' => $text]], $this->present($call('Text: „' . $text . '…“'))['fullTexts']);
    }

    /** The line of "Block: Titel" begins like one of "Block". */
    #[Test]
    public function aLineIsTheOneOfTheFieldWithTheLongestLabel(): void
    {
        $GLOBALS['TCA']['tt_content']['columns']['left']       = ['label' => 'Block', 'config' => ['type' => 'input']];
        $GLOBALS['TCA']['tt_content']['columns']['left_title'] = ['label' => 'Block: Titel', 'config' => ['type' => 'input']];
        $call                                                  = $this->call(
            'update_content_element',
            ['uid' => 12, 'fields' => ['left' => 'Ja', 'left_title' => 'Ja']],
            ['Block: geändert ab Zeichen 3, aktuell „. Und mehr“, Vorschlag (nichts)', 'Block: Titel: aktuell (leer), Vorschlag „Ja“'],
            $this->target('tt_content', 'left', 'left_title'),
        );

        self::assertSame([['label' => 'Block', 'text' => 'Ja']], $this->present($call)['fullTexts']);
    }

    /** Also when the line of "Block: Titel" shows only the end of its value, and that is the value of "Block". */
    #[Test]
    public function theLineOfALongerLabelIsNotTheOneOfAShorterLabel(): void
    {
        $GLOBALS['TCA']['tt_content']['columns']['left']       = ['label' => 'Block', 'config' => ['type' => 'input']];
        $GLOBALS['TCA']['tt_content']['columns']['left_title'] = ['label' => 'Block: Titel', 'config' => ['type' => 'input']];
        $title                                                 = str_repeat('z', 150) . 'Ja';
        $call                                                  = $this->call(
            'update_content_element',
            ['uid' => 12, 'fields' => ['left' => 'Ja', 'left_title' => $title]],
            ['Block: Titel: geändert ab Zeichen 151, aktuell „Nein“, Vorschlag „Ja“'],
            $this->target('tt_content', 'left', 'left_title'),
        );

        self::assertSame([['label' => 'Block', 'text' => 'Ja'], ['label' => 'Block: Titel', 'text' => $title]], $this->present($call)['fullTexts']);
    }

    /** nr-llm cuts a value in quotation marks after 120 characters, so a longer match spans the old and the new value. */
    #[Test]
    public function aLongTextAcrossTheOldAndTheNewValueIsNotShown(): void
    {
        $old  = str_repeat('a', 90);
        $new  = str_repeat('b', 90);
        $text = $old . '“, Vorschlag „' . $new;
        $call = $this->call('update_content_element', ['uid' => 12, 'fields' => ['bodytext' => $text]], ['Text: geändert ab Zeichen 105, aktuell „' . $old . '“, Vorschlag „' . $new . '“'], $this->target('tt_content', 'bodytext'));

        self::assertSame([['label' => 'Text', 'text' => $text]], $this->present($call)['fullTexts']);
    }

    /** nr-llm has names of its own for the fields of a page and of a file, and uses them in its lines. */
    #[Test]
    public function aLineWithNrLlmsNameOfTheFieldCounts(): void
    {
        $language = $this->createMock(LanguageService::class);
        $language->method('sL')->willReturnCallback(static fn (string $label): string => [
            'LLL:EXT:nr_llm/Resources/Private/Language/locallang.xlf:approvalPreview.createPage.pageTitle'  => 'Titel: %s',
            'LLL:EXT:nr_llm/Resources/Private/Language/locallang.xlf:approvalPreview.pageField.navTitle'    => 'Titel in der Navigation',
            'LLL:EXT:nr_llm/Resources/Private/Language/locallang.xlf:approvalPreview.fileField.alternative' => 'Alternativtext der Datei',
        ][$label] ?? (str_starts_with($label, 'LLL:') ? '' : $label));
        $calls = [
            $this->call('create_page_draft', ['title' => 'Kurz', 'nav_title' => 'Auch kurz'], ['Titel: „Kurz“', 'Titel in der Navigation: „Auch kurz“']),
            $this->call('create_page_draft', ['nav_title' => 'Kurz'], ['Navigationstitel: „Kurz“']),
            $this->call('set_file_alternative_text', ['uid' => 12, 'alternative' => self::LONG], ['Alternativtext der Datei: „' . self::LONG_CUT . '“']),
        ];

        self::assertSame(
            [[], [], [['label' => 'Alternativtext der Datei', 'text' => self::LONG]]],
            array_column((new ApprovalCallPresenter())->present($calls, $language, $language), 'fullTexts'),
        );
    }

    /** A choice reads as its item in the line, never as the stored value. */
    #[Test]
    public function aChoiceIsNoText(): void
    {
        $arguments = ['uid' => 12, 'twitter_card' => 'summary'];
        $lines     = ['Änderung', 'Kartentyp: aktuell (leer), Vorschlag „Karte mit Zusammenfassung“'];

        self::assertSame([], $this->present($this->call('update_page_metadata', $arguments, $lines, $this->target('pages', 'twitter_card')))['fullTexts']);
        self::assertSame([], $this->present($this->call('update_page_metadata', $arguments, $lines, $this->target('pages', 'twitter_card'), [
            new FieldProposal('twitter_card', 'Kartentyp', null, 'summary'),
        ]))['fullTexts']);
    }

    /**
     * Characters a reader cannot see are spelled out as in nr-llm's preview
     * lines, a backslash is doubled as there, and line breaks stay line breaks.
     */
    #[Test]
    public function invisibleCharactersAreSpelledOutAndLineBreaksKept(): void
    {
        $text = "Eins\u{200B}Zwei\u{202E}Drei\u{2066}\tVier\r\nFünf \\n\u{FEFF}\nSechs\rSieben";
        $call = $this->call('create_content_element_draft', ['bodytext' => $text], ['Änderung', 'Text: „…“']);

        self::assertSame(
            [['label' => 'Text', 'text' => 'Eins\u{200B}Zwei\u{202E}Drei\u{2066}\tVier' . "\n" . 'Fünf \\\\n\u{FEFF}' . "\n" . 'Sechs\rSieben']],
            $this->present($call)['fullTexts'],
        );
    }

    /** The same characters as in nr-llm's own lines: its trait writes the line here. */
    #[Test]
    public function theSpellingIsTheOneOfNrLlmsPreviewLines(): void
    {
        $nrLlm = new class {
            use WritesThroughDataHandlerTrait;

            public function spelled(string $text): string
            {
                return $this->section(static fn (mixed $label, int|string ...$values): string => (string) ($values[0] ?? ''), $text);
            }
        };

        $characters = ["\t", "\r", '\\', "\u{00A0}", "\u{00AD}", "\u{034F}", "\u{061C}", "\u{115F}", "\u{17B4}", "\u{180E}", "\u{200B}", "\u{200D}", "\u{200E}", "\u{202E}", "\u{2028}", "\u{2029}", "\u{2066}", "\u{3000}", "\u{3164}", "\u{E000}", "\u{FE0F}", "\u{FEFF}", "\u{FFA0}", "\u{E0041}", "\u{E0100}", 'ä', '„', '€', '漢'];
        foreach ($characters as $character) {
            $text = 'a' . $character . 'b';

            self::assertSame($nrLlm->spelled($text), $this->present($this->call('create_content_element_draft', ['bodytext' => $text], ['Änderung', 'x']))['fullTexts'][0]['text'], bin2hex($character));
        }
    }

    /**
     * Previews that are not the lines of a change: a tool of an external MCP
     * server has none at all, a failed one carries the reason, and a tool
     * outside nr-llm may write a single line.
     *
     * @return iterable<string, array{PendingCallView}>
     */
    public static function callsWithoutLinesOfTheChange(): iterable
    {
        $json = json_encode(['bodytext' => self::LONG], JSON_THROW_ON_ERROR);

        yield 'no line' => [new PendingCallView('create_content_element_draft', $json, true)];
        yield 'a single line' => [new PendingCallView('create_content_element_draft', $json, true, ['Text: „' . self::LONG_CUT . '“'])];
        yield 'a failed preview' => [new PendingCallView('create_content_element_draft', $json, true, ['Zeile', 'Grund'], previewFailed: true)];
    }

    #[Test]
    #[DataProvider('callsWithoutLinesOfTheChange')]
    public function theTextIsSentWhateverLinesThePreviewHas(PendingCallView $call): void
    {
        self::assertSame([['label' => 'Text', 'text' => self::LONG]], $this->present($call)['fullTexts']);
    }

    /** A rule excludes the call: it is not carried out when the card is approved. */
    #[Test]
    public function aCallRefusedByARuleHasNoText(): void
    {
        $call = new PendingCallView('create_content_element_draft', json_encode(['bodytext' => self::LONG], JSON_THROW_ON_ERROR), true, ['Zeile', 'Regel'], refusedByRule: true);

        self::assertSame([], $this->present($call)['fullTexts']);
    }

    /**
     * Arguments that do not say which field a long text belongs to.
     *
     * @return iterable<string, array{string, array<string, mixed>, list<string>}>
     */
    public static function textsWithoutAKnownField(): iterable
    {
        $second = str_replace('TYPO3', 'The system', self::LONG);

        yield 'a tool of an external MCP server, which has no preview' => ['mcp_notes_create', ['id' => 7, 'title' => 'Kurz', 'body' => self::LONG], []];
        yield 'nested in an object and a list' => ['send_note', ['note' => ['parts' => [['body' => self::LONG]]]], ['Notiz', 'Text: „' . self::LONG_CUT . '“']];
        yield 'in an argument that nr-llm uses for an object' => ['send_note', ['fields' => self::LONG], ['Notiz', 'x']];
        yield 'in a list that nr-llm uses for records' => ['send_note', ['children' => ['notes' => [self::LONG]]], ['Notiz', 'x']];
        yield 'in the children of a tool without a known table' => ['send_note', ['children' => ['notes' => [['body' => self::LONG]]]], ['Notiz', 'x']];
        yield 'in an object for a column that holds a text' => ['create_content_element_draft', ['bodytext' => ['html' => self::LONG]], ['Änderung', 'x']];
        yield 'deeper in a FlexForm' => ['create_content_element_draft', ['fields' => ['pi_flexform' => ['intro' => ['text' => self::LONG]]]], ['Änderung', 'x']];
        yield 'also where a line holds it, which may be the line of another argument' => ['send_note', ['body' => self::LONG], ['Notiz', 'Text: „' . self::LONG . '“']];
        yield 'a name instead of a value' => ['send_note', ['set' => [self::LONG => true]], []];
        yield 'a short one with characters nobody sees' => ['send_note', ['body' => "Eins\rZwei\u{2028}Drei"], [], ['Eins\rZwei\u{2028}Drei']];
        yield 'two of them' => ['send_note', ['a' => self::LONG, 'b' => $second], ['Notiz', 'x'], [self::LONG, $second]];
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string>         $lines
     * @param list<string>         $texts
     */
    #[Test]
    #[DataProvider('textsWithoutAKnownField')]
    public function aLongTextWithoutAKnownFieldIsSentToEveryReader(string $tool, array $arguments, array $lines, array $texts = [self::LONG]): void
    {
        $call     = $this->call($tool, $arguments, $lines);
        $expected = array_map(static fn (string $text): array => ['label' => '', 'text' => $text], $texts);

        self::assertSame($expected, $this->present($call)['fullTexts']);
        self::assertSame($expected, $this->present($call, false)['fullTexts'], 'an editor who is no administrator');
    }

    /** A long value of a choice is no item's name: the card shows it under its field. */
    #[Test]
    public function aLongValueOfAnyKnownColumnIsNamedByItsField(): void
    {
        $arguments = ['uid' => 12, 'fields' => ['header_layout' => self::LONG, 'pi_flexform' => self::LONG]];

        self::assertSame(
            [['label' => 'Typ', 'text' => self::LONG], ['label' => 'Optionen', 'text' => self::LONG]],
            $this->present($this->call('update_content_element', $arguments, ['Änderung', 'x'], $this->target('tt_content')))['fullTexts'],
        );
        self::assertSame(
            [['label' => 'Typ', 'text' => self::LONG]],
            $this->present($this->call('update_content_element', [], ['Änderung', 'x'], $this->target('tt_content'), [new FieldProposal('header_layout', 'Typ', null, self::LONG)]))['fullTexts'],
        );
    }

    /** The same name at the top level and in "fields" stands for two texts. */
    #[Test]
    public function aTextInFieldsDoesNotReplaceOneAtTheTopLevel(): void
    {
        $second = str_replace('TYPO3', 'The system', self::LONG);

        self::assertSame(
            [self::LONG, $second],
            array_column($this->present($this->call('send_note', ['body' => self::LONG, 'fields' => ['body' => $second]], ['Notiz', 'x']))['fullTexts'], 'text'),
        );
    }

    #[Test]
    public function aShortTextWithoutAKnownFieldIsLeftOut(): void
    {
        self::assertSame([], $this->present($this->call('send_note', ['body' => 'Kurz', 'id' => 7], ['Notiz', 'x']))['fullTexts']);
        self::assertSame([], $this->present(new PendingCallView('send_note', 'no json', true, ['Notiz', 'x']))['fullTexts']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function charactersNobodySees(): iterable
    {
        yield 'an invisible character' => ["Eins\u{200B}Zwei", 'Eins\u{200B}Zwei'];
        yield 'a character that changes the writing direction' => ["Eins\u{202E}Zwei", 'Eins\u{202E}Zwei'];
    }

    #[Test]
    #[DataProvider('charactersNobodySees')]
    public function theCardSpellsOutCharactersNobodySees(string $text, string $expected): void
    {
        self::assertSame([['label' => 'Text', 'text' => $expected]], $this->present($this->call('create_content_element_draft', ['bodytext' => $text], ['Änderung', 'x']))['fullTexts']);
    }
}

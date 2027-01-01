<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Unit\Language;

use DOMDocument;
use DOMElement;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The labels of the lists of the site-wide checks (locallang_pagecheck.xlf),
 * in English and German. A key without a label renders as the key itself.
 */
#[CoversNothing]
final class LocallangPageCheckTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../';

    #[Test]
    public function everyLabelExistsInBothLanguagesWithTheSamePlaceholders(): void
    {
        $english = $this->labels('locallang_pagecheck.xlf', 'source');
        $german  = $this->labels('de.locallang_pagecheck.xlf', 'target');

        self::assertSame(array_keys($english), array_keys($german));
        self::assertNotContains('', $german);
        self::assertSame($english, $this->labels('de.locallang_pagecheck.xlf', 'source'));
        self::assertSame(array_map($this->placeholders(...), $english), array_map($this->placeholders(...), $german));
    }

    #[Test]
    public function everyKeyTheListAsksForExistsAndNoOtherOne(): void
    {
        preg_match_all('/->text\(\'([A-Za-z.]+[A-Za-z])\'/', (string) file_get_contents(self::ROOT . 'Classes/Service/Assistant/PageCheckList.php'), $php);
        preg_match_all('/\{ll\}([A-Za-z.]+[A-Za-z])\'/', (string) file_get_contents(self::ROOT . 'Resources/Private/Templates/PageCheck/List.html'), $template);
        $used = [...$php[1], ...$template[1], 'subtitle.outdated.one', 'subtitle.outdated.other', 'problem.titleShared', 'problem.descriptionShared'];
        foreach (['outdated', 'forms', 'seo'] as $check) {
            $used = [...$used, 'title.' . $check, 'column.' . $check, 'empty.' . $check];
        }

        $used = array_values(array_unique([...$used, 'subtitle.forms', 'subtitle.seo']));
        sort($used);
        $labels = array_keys($this->labels('locallang_pagecheck.xlf', 'source'));
        sort($labels);

        self::assertSame($labels, $used);
    }

    /**
     * @return list<string>
     */
    private function placeholders(string $label): array
    {
        preg_match_all('/%(?:\d\$)?[ds]/', $label, $found);
        sort($found[0]);

        return $found[0];
    }

    /**
     * @return array<string, string>
     */
    private function labels(string $file, string $element): array
    {
        $document = new DOMDocument();
        self::assertTrue($document->load(self::ROOT . 'Resources/Private/Language/' . $file));
        $labels = [];
        foreach ($document->getElementsByTagName('trans-unit') as $unit) {
            self::assertInstanceOf(DOMElement::class, $unit);
            $labels[$unit->getAttribute('id')] = trim($unit->getElementsByTagName($element)->item(0)->textContent ?? '');
        }

        self::assertNotSame([], $labels);

        return $labels;
    }
}

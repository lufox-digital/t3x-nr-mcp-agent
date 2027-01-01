<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Functional\Service\Assistant;

use DateTimeImmutable;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\DateTimeAspect;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;

/**
 * The website of the site-wide checks (page_checks.csv), looked at on
 * 1 January 2027: "Website" (page 1) in German and English, and "Zweite
 * Website" (page 40) in German.
 *
 * User 2 edits pages and content below page 1, user 3 pages only and no
 * excluded field, user 4 German content only and no form element.
 */
trait PageCheckFixture
{
    private const GERMAN = ['languageId' => 0, 'title' => 'Deutsch', 'locale' => 'de_DE.UTF-8', 'base' => '/', 'flag' => 'de'];

    private function importWebsite(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/page_checks.csv');
        $this->writeMainSite('fallback');
        $this->get(SiteWriter::class)->write('second', ['rootPageId' => 40, 'base' => 'https://second.example.com/', 'languages' => [self::GERMAN]]);
        $this->get(Context::class)->setAspect('date', new DateTimeAspect(new DateTimeImmutable('2027-01-01T00:00:00Z')));
    }

    private function writeMainSite(string $fallbackType): void
    {
        $this->get(SiteWriter::class)->write('main', [
            'rootPageId' => 1,
            'base'       => 'https://example.com/',
            'languages'  => [self::GERMAN, ['languageId' => 1, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/en/', 'flag' => 'us', 'fallbackType' => $fallbackType]],
        ]);
    }

    private function login(int $userUid, int $workspace = 0): void
    {
        // Set for the live workspace too: TYPO3 remembers the last one.
        $user = $this->setUpBackendUser($userUid);
        $user->setWorkspace($workspace);
        self::assertSame($workspace, $user->workspace);

        $GLOBALS['BE_USER'] = $user;
        $GLOBALS['LANG']    = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($user);
    }

    /**
     * A form element, with the FlexForm the form plugin stores.
     *
     * @param array<string, int|string> $fields
     */
    private function addForm(int $uid, int $page, ?string $form, array $fields = []): void
    {
        $settings = $form === null ? '' : '<?xml version="1.0" encoding="utf-8" standalone="yes" ?><T3FlexForms><data><sheet index="sDEF"><language index="lDEF"><field index="settings.persistenceIdentifier"><value index="vDEF">' . $form . '</value></field></language></sheet></data></T3FlexForms>';
        $this->get(ConnectionPool::class)->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => $uid, 'pid' => $page, 'CType' => 'form_formframework', 'header' => 'Formular ' . $uid, 'sorting' => $uid, 'tstamp' => 1798000000, 'pi_flexform' => $settings, ...$fields,
        ]);
    }
}

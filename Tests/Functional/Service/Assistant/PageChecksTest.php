<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Functional\Service\Assistant;

use DateTimeImmutable;
use Netresearch\NrMcpAgent\Configuration\ExtensionConfiguration;
use Netresearch\NrMcpAgent\Domain\Repository\EditablePageRepository;
use Netresearch\NrMcpAgent\Domain\Repository\PageContentRepository;
use Netresearch\NrMcpAgent\Service\Assistant\FormDefinitions;
use Netresearch\NrMcpAgent\Service\Assistant\PageChecks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Cache\Frontend\NullFrontend;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\DateTimeAspect;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * What the site-wide checks find, per user (PageCheckFixture).
 *
 * Changed more than twelve months ago: 2 and its translation, 6 (by one
 * second), 8 (locked for editors) and 9 (editors may only view it). Not
 * counted though the page itself is as old: 3 (a new element) and its
 * translation, which shows that element, 4 (an element was deleted lately),
 * 13 (a new element for all languages), 14 (a new element) and its translation
 * 15, whose own element was deleted long ago, 5 (exactly twelve months), 7
 * (hidden), 12 (no time known).
 */
final class PageChecksTest extends FunctionalTestCase
{
    use PageCheckFixture;

    protected array $coreExtensionsToLoad = ['dashboard', 'filelist', 'form', 'seo', 'workspaces'];

    protected array $testExtensionsToLoad = [
        'netresearch/nr-vault',
        'netresearch/nr-llm',
        'netresearch/nr-mcp-agent',
    ];

    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => ['nr_mcp_agent' => ['llmTaskUid' => '1']],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importWebsite();
    }

    /**
     * What a check finds as "page:language", or "page:language:element".
     *
     * @return list<string>|null
     */
    private function found(string $check): ?array
    {
        $findings = $this->get(PageChecks::class)->findings($check);
        if ($findings === null) {
            return null;
        }

        return array_map(static fn (array $finding): string => $finding['pageUid'] . ':' . $finding['languageUid'] . ($finding['element'] > 0 ? ':' . $finding['element'] : ''), $findings);
    }

    /**
     * @return iterable<string, array{int, list<string>|null}>
     */
    public static function outdatedPages(): iterable
    {
        yield 'administrator' => [1, ['2:0', '8:0', '9:0', '2:1', '6:0']];
        yield 'editor' => [2, ['2:0', '2:1', '6:0']];
        yield 'user without the content table' => [3, null];
        yield 'editor of German content' => [4, ['2:0', '6:0']];
    }

    /**
     * @param list<string>|null $expected the longest unchanged first
     */
    #[Test]
    #[DataProvider('outdatedPages')]
    public function contentIsOutdatedWhenNeitherThePageNorItsElementsChanged(int $user, ?array $expected): void
    {
        $this->login($user);

        self::assertSame($expected, $this->found(PageChecks::OUTDATED));
        self::assertSame($expected === null ? null : count($expected), $this->get(PageChecks::class)->count(PageChecks::OUTDATED));
    }

    /** A change in the workspace the user works in counts for them there, and only there; the English page shows the element too. */
    #[Test]
    public function aDraftOfAnElementCountsAsAChangeInItsWorkspace(): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => 310, 'pid' => 2, 'CType' => 'text', 'header' => 'Entwurf', 't3ver_wsid' => 1, 't3ver_oid' => 301, 'tstamp' => 1798000000,
        ]);

        $this->login(1, 1);
        self::assertSame(['8:0', '9:0', '6:0'], $this->found(PageChecks::OUTDATED));

        $this->login(1);
        self::assertSame(['2:0', '8:0', '9:0', '2:1', '6:0'], $this->found(PageChecks::OUTDATED));
    }

    /** The old pages were changed in November 2023, page 6 a second more than twelve months ago. */
    #[Test]
    public function theSettingDecidesFromWhenOn(): void
    {
        $this->login(1);

        self::assertCount(5, $this->checksWith([])->findings(PageChecks::OUTDATED) ?? []);
        self::assertCount(4, $this->checksWith(['outdatedContentMonths' => '36'])->findings(PageChecks::OUTDATED) ?? []);
        self::assertSame([], $this->checksWith(['outdatedContentMonths' => '48'])->findings(PageChecks::OUTDATED));
        self::assertNull($this->checksWith(['outdatedContentMonths' => '0'])->findings(PageChecks::OUTDATED));
    }

    /**
     * @param array<string, string> $settings
     */
    private function checksWith(array $settings): PageChecks
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nr_mcp_agent'] = ['llmTaskUid' => '1', ...$settings];

        return new PageChecks(
            $this->get(EditablePageRepository::class),
            $this->get(PageContentRepository::class),
            $this->get(FormDefinitions::class),
            $this->get(SiteFinder::class),
            new ExtensionConfiguration(),
            $this->get(TcaSchemaFactory::class),
            $this->get(Context::class),
            new NullFrontend('nrmcpagent_dashboard'),
        );
    }

    /**
     * 401 has no form, 402 and 404 name a file that is not there, 409 an
     * English element without one. In order: 403 and 406 have their form, 405
     * is hidden, 407 lies on a hidden page, 408 is locked for editors, 410 is
     * in a language its page has no version in, 412 translates the hidden 411,
     * which hides it too.
     */
    private function addForms(): void
    {
        // In the default storage, past TYPO3: EXT:form lets nobody but its own editor write such a file.
        $folder = Environment::getPublicPath() . '/fileadmin/form_definitions';
        GeneralUtility::mkdir_deep($folder);
        copy(__DIR__ . '/../../Fixtures/contact.form.yaml', $folder . '/da.form.yaml');

        $this->addForm(401, 1, null);
        $this->addForm(402, 1, '1:/form_definitions/weg.form.yaml');
        $this->addForm(403, 1, '1:/form_definitions/da.form.yaml');
        $this->addForm(404, 1, 'EXT:nr_mcp_agent/Tests/Functional/Fixtures/weg.form.yaml');
        $this->addForm(405, 1, null, ['hidden' => 1]);
        $this->addForm(406, 1, 'EXT:nr_mcp_agent/Tests/Functional/Fixtures/contact.form.yaml');
        $this->addForm(407, 7, null);
        $this->addForm(408, 1, '', ['editlock' => 1]);
        $this->addForm(409, 2, null, ['sys_language_uid' => 1, 'l18n_parent' => 301]);
        $this->addForm(410, 1, null, ['sys_language_uid' => 1]);
        $this->addForm(411, 2, null, ['hidden' => 1]);
        $this->addForm(412, 2, null, ['sys_language_uid' => 1, 'l18n_parent' => 411]);
    }

    /**
     * 409 translates a visible element, 412 a hidden one, 413 has no original.
     *
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function fallbackTypes(): iterable
    {
        yield 'free' => ['free', ['2:1:409', '2:1:412', '2:1:413'], ['2:1:409', '2:1:412', '2:1:413']];
        yield 'strict' => ['strict', ['2:1:409', '2:1:413'], ['2:1:409', '2:1:413']];
        yield 'fallback' => ['fallback', ['2:1:409'], ['2:1:409', '2:1:413']];
    }

    /**
     * An element in a further language counts only where the website shows it.
     *
     * @param list<string> $in13 what TYPO3 13 shows
     * @param list<string> $in14 what TYPO3 14 shows
     */
    #[Test]
    #[DataProvider('fallbackTypes')]
    public function aTranslatedFormCountsWhereTheWebsiteShowsIt(string $fallbackType, array $in13, array $in14): void
    {
        $this->addForms();
        $this->addForm(413, 2, null, ['sys_language_uid' => 1]);
        $this->writeMainSite($fallbackType);
        $this->login(1);

        $translated = array_values(array_filter($this->found(PageChecks::FORMS) ?? [], static fn (string $hit): bool => str_starts_with($hit, '2:1:')));

        self::assertSame((new Typo3Version())->getMajorVersion() >= 14 ? $in14 : $in13, $translated);
    }

    /** A partly translated page shows the new element until it has a visible translation. */
    #[Test]
    public function aNewElementCountsForTheTranslationUntilItIsTranslated(): void
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('tt_content');
        $this->get(ConnectionPool::class)->getConnectionForTable('pages')->insert('pages', ['uid' => 70, 'pid' => 1, 'title' => 'Teils', 'doktype' => 1, 'tstamp' => 1700000000]);
        $this->get(ConnectionPool::class)->getConnectionForTable('pages')->insert('pages', ['uid' => 71, 'pid' => 1, 'title' => 'Partly', 'doktype' => 1, 'tstamp' => 1700000000, 'sys_language_uid' => 1, 'l10n_parent' => 70]);
        $connection->insert('tt_content', ['uid' => 501, 'pid' => 70, 'CType' => 'text', 'tstamp' => 1700000000]);
        $connection->insert('tt_content', ['uid' => 502, 'pid' => 70, 'CType' => 'text', 'tstamp' => 1700000000, 'sys_language_uid' => 1, 'l18n_parent' => 501]);
        $connection->insert('tt_content', ['uid' => 503, 'pid' => 70, 'CType' => 'text', 'tstamp' => 1798000000]);
        $this->login(1);
        self::assertNotContains('70:1', $this->found(PageChecks::OUTDATED) ?? []);

        // Translated in a draft workspace, it is translated there only.
        $connection->insert('tt_content', ['uid' => 506, 'pid' => 70, 'CType' => 'text', 'tstamp' => 1700000000, 'sys_language_uid' => 1, 'l18n_parent' => 503, 't3ver_wsid' => 1, 't3ver_state' => 1]);
        self::assertNotContains('70:1', $this->found(PageChecks::OUTDATED) ?? []);
        $this->login(1, 1);
        self::assertContains('70:1', $this->found(PageChecks::OUTDATED) ?? []);
        $connection->delete('tt_content', ['uid' => 506]);
        $this->login(1);

        $connection->insert('tt_content', ['uid' => 504, 'pid' => 70, 'CType' => 'text', 'tstamp' => 1700000000, 'sys_language_uid' => 1, 'l18n_parent' => 503]);
        self::assertContains('70:1', $this->found(PageChecks::OUTDATED) ?? []);

        $connection->update('tt_content', ['hidden' => 1], ['uid' => 504]);
        self::assertNotContains('70:1', $this->found(PageChecks::OUTDATED) ?? []);

        // In the workspace the live element is the one that has the translation.
        $connection->update('tt_content', ['hidden' => 0], ['uid' => 504]);
        $connection->insert('tt_content', ['uid' => 505, 'pid' => 70, 'CType' => 'text', 'tstamp' => 1798000000, 't3ver_wsid' => 1, 't3ver_oid' => 503]);
        $this->login(1, 1);
        self::assertContains('70:1', $this->found(PageChecks::OUTDATED) ?? []);
    }

    /** Without a fallback the new elements of the default language are not on the English pages 3 and 14. */
    #[Test]
    #[DataProvider('typesWithoutFallback')]
    public function aTranslationIsNotKeptFreshByContentItDoesNotShow(string $fallbackType): void
    {
        $this->writeMainSite($fallbackType);
        $this->login(2);

        self::assertSame(['2:0', '3:1', '14:1', '2:1', '6:0'], $this->found(PageChecks::OUTDATED));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function typesWithoutFallback(): iterable
    {
        yield 'strict' => ['strict'];
        yield 'free' => ['free'];
    }

    /**
     * @return iterable<string, array{int, list<string>|null}>
     */
    public static function formElements(): iterable
    {
        yield 'administrator' => [1, ['1:0:401', '1:0:402', '1:0:404', '1:0:408', '2:1:409']];
        // Has no file mount: whether a file exists does not depend on that.
        yield 'editor' => [2, ['1:0:401', '1:0:402', '1:0:404', '2:1:409']];
        yield 'user without the content table' => [3, null];
        yield 'user who may not edit form elements' => [4, null];
    }

    /**
     * @param list<string>|null $expected
     */
    #[Test]
    #[DataProvider('formElements')]
    public function aFormElementWithoutAnExistingFormIsFound(int $user, ?array $expected): void
    {
        $this->addForms();
        $this->login($user);

        self::assertSame($expected, $this->found(PageChecks::FORMS));
        self::assertSame($expected === null ? null : count($expected), $this->get(PageChecks::class)->count(PageChecks::FORMS));
    }

    /**
     * In the backend an editor without a file mount may read no folder of the
     * storage. Whether the visitor gets a form does not depend on that, and the
     * storage asks for the editor's permissions again afterwards.
     */
    #[Test]
    public function aFileIsLookedUpWithoutTheEditorsFilePermissions(): void
    {
        $this->addForms();
        $this->login(2);
        $storage = $this->get(StorageRepository::class)->findByUid(1);
        self::assertNotNull($storage);
        $storage->setEvaluatePermissions(true);
        $storage->setUserPermissions([]);
        $forms = $this->get(FormDefinitions::class);

        self::assertTrue($forms->isMissing('1:/form_definitions/weg.form.yaml'));
        self::assertFalse($forms->isMissing('1:/form_definitions/da.form.yaml'));
        self::assertTrue($storage->getEvaluatePermissions());
        // A storage that does not exist holds no form; one that is offline is not asked.
        self::assertTrue($forms->isMissing('9:/form_definitions/da.form.yaml'));
        $storage->markAsTemporaryOffline();
        self::assertFalse($forms->isMissing('1:/form_definitions/weg.form.yaml'));
        // Names of another kind prove nothing.
        self::assertFalse($forms->isMissing('NEW123'));
    }

    /** One storage that cannot be opened neither reports a form nor ends the check. */
    #[Test]
    public function aStorageWithoutItsDriverProvesNothing(): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable('sys_file_storage')->insert('sys_file_storage', ['uid' => 9, 'name' => 'Gone', 'driver' => 'NotInstalled', 'is_online' => 1]);
        $this->login(1);

        self::assertFalse($this->get(FormDefinitions::class)->isMissing('9:/kontakt.form.yaml'));
    }

    /** An editor can store any name: the check does not tell whether a file that is no form exists. */
    #[Test]
    #[DataProvider('namesOfOtherFiles')]
    public function aNameThatIsNoFormFileIsNotLookedUp(string $name): void
    {
        $this->login(1);

        self::assertFalse($this->get(FormDefinitions::class)->isMissing($name));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namesOfOtherFiles(): iterable
    {
        yield 'a file in a storage' => ['1:/geheim/gehaelter.xlsx'];
        yield 'a file in an extension' => ['EXT:nr_mcp_agent/gibt-es-nicht.json'];
        yield 'a file in the public folder' => ['0:/gibt-es-nicht.form.yaml'];
    }

    #[Test]
    public function whatIsWrongWithAFormIsNamed(): void
    {
        $this->addForms();
        $this->login(2);

        $findings = $this->get(PageChecks::class)->findings(PageChecks::FORMS) ?? [];

        self::assertSame(
            [[PageChecks::FORM_NONE => ['text' => '', 'uses' => 0]], [PageChecks::FORM_MISSING => ['text' => '1:/form_definitions/weg.form.yaml', 'uses' => 0]]],
            array_column(array_slice($findings, 0, 2), 'problems'),
        );
        self::assertSame('Formular 401', $findings[0]['header']);
    }

    /** TYPO3 14 keeps forms in the database too; 13.4 has no such table, so a number proves nothing there. */
    #[Test]
    public function aFormRecordIsLookedUp(): void
    {
        $this->addForm(420, 1, '5');
        $this->addForm(421, 1, '6');
        $this->addForm(422, 1, '7');
        $isVersion14 = (new Typo3Version())->getMajorVersion() >= 14;
        if ($isVersion14) {
            $forms = $this->get(ConnectionPool::class)->getConnectionForTable('form_definition');
            $forms->insert('form_definition', ['uid' => 5, 'pid' => 0, 'identifier' => 'da', 'label' => 'Da']);
            $forms->insert('form_definition', ['uid' => 6, 'pid' => 0, 'identifier' => 'geloescht', 'label' => 'Geloescht', 'deleted' => 1]);
        }

        $this->login(1);

        self::assertSame($isVersion14 ? ['1:0:421', '1:0:422'] : [], $this->found(PageChecks::FORMS));
    }

    /** A form chosen in a draft is not read, so nothing is claimed about it. */
    #[Test]
    public function formsAreNotCheckedInADraftWorkspace(): void
    {
        $this->addForms();
        $this->login(1, 1);

        self::assertNull($this->found(PageChecks::FORMS));
    }

    /**
     * 20 and 21 differ in case and spaces only; 23 has the SEO title that is
     * the title of 24; 27 and 28 share the description, and 27 its title with
     * 30, which editors may only view; 29 has no title. Not found: the English
     * version 22 and page 41 of the other website with the title of 20, 25
     * (hidden from search engines) and 26 (names another address) with that
     * of 24. 22 and 31, the English versions of 20 and 24, share a title.
     *
     * @return iterable<string, array{int, array<string, array<string, array{text: string, uses: int}>>|null}>
     */
    public static function seoProblems(): iterable
    {
        $missing = ['29:0' => [PageChecks::TITLE_MISSING => ['text' => '', 'uses' => 0]]];
        $contact = [
            '23:0' => [PageChecks::TITLE_SHARED => ['text' => 'Kontakt', 'uses' => 2]],
            '24:0' => [PageChecks::TITLE_SHARED => ['text' => 'Kontakt', 'uses' => 2]],
        ];
        $english = [
            '20:1' => [PageChecks::TITLE_SHARED => ['text' => 'Leistungen', 'uses' => 2]],
            '24:1' => [PageChecks::TITLE_SHARED => ['text' => 'Leistungen', 'uses' => 2]],
        ];
        $services = [
            '21:0' => [PageChecks::TITLE_SHARED => ['text' => 'leistungen', 'uses' => 2]],
            '20:0' => [PageChecks::TITLE_SHARED => ['text' => 'Leistungen', 'uses' => 2]],
        ];

        yield 'administrator' => [1, [
            ...$missing,
            ...$contact,
            ...$services,
            '28:0' => [PageChecks::DESCRIPTION_SHARED => ['text' => 'unser angebot', 'uses' => 2]],
            '30:0' => [PageChecks::TITLE_SHARED => ['text' => 'Team', 'uses' => 2]],
            '27:0' => [PageChecks::TITLE_SHARED => ['text' => 'Team', 'uses' => 2], PageChecks::DESCRIPTION_SHARED => ['text' => 'Unser Angebot', 'uses' => 2]],
            ...$english,
        ]];
        // Nothing says that a page they may not edit has the title of 27.
        yield 'editor' => [2, [
            ...$missing,
            ...$contact,
            ...$services,
            '28:0' => [PageChecks::DESCRIPTION_SHARED => ['text' => 'unser angebot', 'uses' => 2]],
            '27:0' => [PageChecks::DESCRIPTION_SHARED => ['text' => 'Unser Angebot', 'uses' => 2]],
            ...$english,
        ]];
        // May write neither descriptions nor the SEO title: 23 would show them its SEO title, and
        // the description of 20 would put it after 21.
        yield 'user without the excluded fields' => [3, [...$missing, ...array_reverse($services), ...$english]];
        yield 'user without the page table' => [4, null];
    }

    /**
     * @param array<string, array<string, array{text: string, uses: int}>>|null $expected page version => problems, in list order
     */
    #[Test]
    #[DataProvider('seoProblems')]
    public function missingAndRepeatedTitlesAndDescriptionsAreFound(int $user, ?array $expected): void
    {
        $this->login($user);
        $findings = $this->get(PageChecks::class)->findings(PageChecks::SEO);

        self::assertSame($expected, $findings === null ? null : array_combine($this->found(PageChecks::SEO) ?? [], array_column($findings, 'problems')));
        self::assertSame($expected === null ? null : count($expected), $this->get(PageChecks::class)->count(PageChecks::SEO));
    }

    /** Nothing says which pages outside every site are one website; a missing title is one everywhere. */
    #[Test]
    public function pagesOutsideEverySiteAreNotCompared(): void
    {
        $pages = $this->get(ConnectionPool::class)->getConnectionForTable('pages');
        foreach ([[60, 0, 'Eins'], [61, 0, 'Zwei'], [62, 60, 'Impressum'], [63, 61, 'Impressum'], [64, 61, '']] as [$uid, $pid, $title]) {
            $pages->insert('pages', ['uid' => $uid, 'pid' => $pid, 'title' => $title, 'doktype' => 1, 'tstamp' => 1798000000, 'description' => 'Gleich']);
        }

        $this->login(1);

        self::assertSame(['64:0', '29:0'], array_slice($this->found(PageChecks::SEO) ?? [], 0, 2));
        self::assertSame([], array_intersect(['60:0', '61:0', '62:0', '63:0'], $this->found(PageChecks::SEO) ?? []));
    }

    /**
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function monthEnds(): iterable
    {
        yield 'one month before 31 March is 28 February' => ['2027-03-31T12:00:00Z', '1', '2027-02-28T12:00:00Z', false];
        yield 'a second earlier is more than a month' => ['2027-03-31T12:00:00Z', '1', '2027-02-28T11:59:59Z', true];
        yield 'a year before 29 February is 28 February' => ['2028-02-29T12:00:00Z', '12', '2027-02-28T12:00:00Z', false];
        yield 'a second earlier is more than a year' => ['2028-02-29T12:00:00Z', '12', '2027-02-28T11:59:59Z', true];
        yield 'across a new year' => ['2027-01-15T12:00:00Z', '2', '2026-11-15T12:00:00Z', false];
    }

    /** A month back from the last day of a long month ends in the month before. */
    #[Test]
    #[DataProvider('monthEnds')]
    public function aMonthIsACalendarMonth(string $today, string $months, string $changed, bool $isOutdated): void
    {
        $this->get(Context::class)->setAspect('date', new DateTimeAspect(new DateTimeImmutable($today)));
        $this->get(ConnectionPool::class)->getConnectionForTable('pages')->update('pages', ['tstamp' => (new DateTimeImmutable($changed))->getTimestamp()], ['uid' => 6]);
        $this->login(1);

        $pages = array_column($this->checksWith(['outdatedContentMonths' => $months])->findings(PageChecks::OUTDATED) ?? [], 'pageUid');

        self::assertSame($isOutdated, in_array(6, $pages, true));
    }

    /** The dashboard's number follows an edit at once, though it is kept between requests. */
    #[Test]
    public function anEditedElementIsGoneFromTheNumberAtOnce(): void
    {
        $this->login(1);
        $checks = $this->get(PageChecks::class);
        self::assertSame(5, $checks->count(PageChecks::OUTDATED));
        // Past the hook: the kept number is shown.
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('pages');
        $connection->update('pages', ['tstamp' => 1798000000], ['uid' => 8]);
        self::assertSame(5, $checks->count(PageChecks::OUTDATED));

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(['tt_content' => [301 => ['header' => 'Ueberarbeitet']]], []);
        $dataHandler->process_datamap();
        self::assertSame([], $dataHandler->errorLog);

        // Gone are 8, page 2 and its English version, which shows the element too.
        self::assertSame(2, $checks->count(PageChecks::OUTDATED));
    }

    #[Test]
    public function anUnknownCheckAndAUserWithoutAWorkspaceFindNothing(): void
    {
        $this->login(1);
        self::assertNull($this->found('unknown'));

        $GLOBALS['BE_USER']->workspace = -99;
        self::assertNull($this->found(PageChecks::OUTDATED));
    }
}

<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Functional\Dashboard;

use Netresearch\NrMcpAgent\Service\Assistant\MissingTranslations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Backend\Module\ModuleData;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Dashboard\WidgetRegistry;
use TYPO3\CMS\Info\Controller\TranslationStatusController;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * The row "Missing translations" in "Check website", with EXT:info installed.
 * Two sites (missing_translations.csv): "Website" (page 1) in German and
 * French, with Italian disabled; "Zweite Website" (page 20) in German. Page 30
 * belongs to no site.
 */
final class MissingTranslationsRowTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['dashboard', 'filelist', 'info', 'workspaces'];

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
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/missing_translations.csv');
        $english = ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'flag' => 'us'];
        $german  = ['languageId' => 1, 'title' => 'Deutsch', 'locale' => 'de_DE.UTF-8', 'base' => '/de/', 'flag' => 'de'];
        $this->get(SiteWriter::class)->write('main', [
            'rootPageId' => 1,
            'base'       => 'https://example.com/',
            'languages'  => [
                $english,
                $german,
                ['languageId' => 2, 'title' => 'Français', 'locale' => 'fr_FR.UTF-8', 'base' => '/fr/', 'flag' => 'fr'],
                ['languageId' => 3, 'title' => 'Italiano', 'locale' => 'it_IT.UTF-8', 'base' => '/it/', 'flag' => 'it', 'enabled' => false],
            ],
        ]);
        $this->get(SiteWriter::class)->write('second', [
            'rootPageId' => 20,
            'base'       => 'https://second.example.com/',
            'languages'  => [$english, $german],
        ]);
    }

    private function login(int $userUid): void
    {
        $GLOBALS['BE_USER'] = $this->setUpBackendUser($userUid);
        $GLOBALS['LANG']    = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($GLOBALS['BE_USER']);
    }

    private function widget(): string
    {
        $request = (new ServerRequest('https://example.com/typo3/module/dashboard'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('route', new Route('/module/dashboard', []));

        return $this->get(WidgetRegistry::class)->getAvailableWidget($request, 'nrMcpAgentWebsiteCheck')->renderWidgetContent();
    }

    /**
     * The missing versions as "page:language", as the localization overview offers to create them.
     *
     * @return iterable<string, array{user: int, missing: list<string>, elsewhere: int, page: string}>
     */
    public static function users(): iterable
    {
        yield 'administrator' => ['user' => 1, 'missing' => ['10:1', '10:2', '11:2', '18:1', '18:2', '22:1', '22:2', '24:1', '24:2'], 'elsewhere' => 2, 'page' => 'Website'];
        // Not the page they may not see, not the language they may not edit.
        yield 'editor of the German version' => ['user' => 2, 'missing' => ['10:1', '18:1', '24:1'], 'elsewhere' => 0, 'page' => 'Website'];
        yield 'editor with a page mount' => ['user' => 3, 'missing' => ['10:1', '10:2'], 'elsewhere' => 0, 'page' => 'Ohne Uebersetzung'];
    }

    /**
     * @param list<string> $missing
     */
    #[Test]
    #[DataProvider('users')]
    public function theNumberIsWhatThePagesTheUserSeesLack(int $user, array $missing, int $elsewhere, string $page): void
    {
        $this->login($user);

        $summary = $this->get(MissingTranslations::class)->summary();

        self::assertNotNull($summary);
        self::assertSame(
            ['count' => count($missing), 'elsewhere' => $elsewhere, 'page' => $page],
            array_intersect_key($summary, ['count' => 1, 'elsewhere' => 1, 'page' => 1]),
        );
    }

    /**
     * The row opens the overview on every level: each counted translation is
     * one it offers to create there.
     *
     * @param list<string> $missing
     */
    #[Test]
    #[DataProvider('users')]
    public function theOverviewThatOpensHoldsEveryCountedTranslation(int $user, array $missing, int $elsewhere, string $page): void
    {
        $this->login($user);
        $summary = $this->get(MissingTranslations::class)->summary();
        self::assertNotNull($summary);

        self::assertSame([], array_diff($missing, $this->offeredByTheOverview($summary['uri'])));
    }

    /**
     * @return list<string>
     */
    private function offeredByTheOverview(string $uri): array
    {
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        $module = $this->get(ModuleProvider::class)->getModule('web_info_translations');
        self::assertNotNull($module);
        $data    = array_intersect_key($query, $module->getDefaultModuleData());
        $request = (new ServerRequest('https://example.com' . $uri))
            ->withQueryParams($query)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('route', new Route('/module', [...$module->getDefaultRouteOptions()['_default'], '_identifier' => $module->getIdentifier()]))
            ->withAttribute('module', $module)
            ->withAttribute('moduleData', ModuleData::createFromModule($module, $data))
            ->withAttribute('site', $this->get(SiteFinder::class)->getSiteByPageId((int) $query['id']))
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams(['HTTP_HOST' => 'example.com']));
        $GLOBALS['TYPO3_REQUEST'] = $request;
        $html                     = (string) $this->get(TranslationStatusController::class)->handleRequest($request)->getBody();
        preg_match_all('/data-lang="(\d+)" data-uid="(\d+)"/', $html, $matches, PREG_SET_ORDER);

        return array_map(static fn (array $match): string => $match[2] . ':' . $match[1], $matches);
    }

    /**
     * The overview shows the languages of the site it is opened on. A site on
     * page 10, inside the first one, therefore counts on its own.
     *
     * @return iterable<string, array{languages: int, count: int, elsewhere: int, page: string}>
     */
    public static function languagesOfASiteInsideAnotherOne(): iterable
    {
        yield 'fewer missing there than around it' => ['languages' => 1, 'count' => 7, 'elsewhere' => 3, 'page' => 'Website'];
        yield 'more missing there' => ['languages' => 8, 'count' => 8, 'elsewhere' => 9, 'page' => 'Ohne Uebersetzung'];
    }

    #[Test]
    #[DataProvider('languagesOfASiteInsideAnotherOne')]
    public function aSiteInsideAnotherOneCountsOnItsOwn(int $languages, int $count, int $elsewhere, string $page): void
    {
        $language = static fn (int $id): array => ['languageId' => $id, 'title' => 'Language ' . $id, 'locale' => 'en_US.UTF-8', 'base' => '/' . $id . '/', 'flag' => 'us'];
        $this->get(SiteWriter::class)->write('nested', [
            'rootPageId' => 10,
            'base'       => 'https://nested.example.com/',
            'languages'  => array_map($language, [0, ...range(5, 4 + $languages)]),
        ]);
        $this->login(1);

        $summary = $this->get(MissingTranslations::class)->summary();

        self::assertNotNull($summary);
        self::assertSame(
            ['count' => $count, 'elsewhere' => $elsewhere, 'page' => $page],
            array_intersect_key($summary, ['count' => 1, 'elsewhere' => 1, 'page' => 1]),
        );
        self::assertCount($count, array_unique(array_intersect(
            $this->offeredByTheOverview($summary['uri']),
            $languages === 1 ? ['11:2', '18:1', '18:2', '22:1', '22:2', '24:1', '24:2'] : array_map(static fn (int $id): string => '10:' . $id, range(5, 12)),
        )));
    }

    /** The overview shows such a page and nothing below it, but everything below the page it is opened on. */
    #[Test]
    public function pagesBelowOneThatHidesItsChildPagesInTheTreeAreLeftOut(): void
    {
        $pages = $this->getConnectionPool()->getConnectionForTable('pages');
        $pages->update('pages', ['php_tree_stop' => 1], ['uid' => 1]);
        $this->login(1);
        self::assertSame(9, $this->get(MissingTranslations::class)->summary()['count'] ?? null);

        $pages->update('pages', ['php_tree_stop' => 1], ['uid' => 17]);
        $summary = $this->get(MissingTranslations::class)->summary();

        self::assertNotNull($summary);
        self::assertSame(7, $summary['count']);
        self::assertSame(2, $summary['elsewhere']);
        self::assertNotContains('18:1', $this->offeredByTheOverview($summary['uri']));
    }

    /** The overview cannot be opened on a site whose root page is hidden, so nothing points to its pages. */
    #[Test]
    public function aSiteWithAHiddenRootPageInsideAnotherOneIsLeftOut(): void
    {
        $this->get(SiteWriter::class)->write('hidden', [
            'rootPageId' => 13,
            'base'       => 'https://hidden.example.com/',
            'languages'  => [
                ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'flag' => 'us'],
                ['languageId' => 5, 'title' => 'Dansk', 'locale' => 'da_DK.UTF-8', 'base' => '/da/', 'flag' => 'dk'],
            ],
        ]);
        $this->getConnectionPool()->getConnectionForTable('pages')->update('pages', ['pid' => 13], ['uid' => 24]);
        $this->login(1);

        $summary = $this->get(MissingTranslations::class)->summary();

        self::assertSame(7, $summary['count'] ?? null);
        self::assertSame(2, $summary['elsewhere'] ?? null);
    }

    /** A broken page tree, outside every site, must not keep the dashboard waiting. */
    #[Test]
    public function aPageThatIsItsOwnParentDoesNotStopTheCount(): void
    {
        $this->getConnectionPool()->getConnectionForTable('pages')->update('pages', ['pid' => 30], ['uid' => 30]);
        $this->login(1);

        self::assertSame(9, $this->get(MissingTranslations::class)->summary()['count'] ?? null);
    }

    /**
     * With FE/hidePagesIfNotTranslatedByDefault the "Localization" setting
     * means the opposite: a page is only shown untranslated where it is set.
     */
    #[Test]
    public function theInstallationsDefaultForUntranslatedPagesCounts(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['FE']['hidePagesIfNotTranslatedByDefault'] = true;
        $this->login(1);

        $summary = $this->get(MissingTranslations::class)->summary();

        self::assertNotNull($summary);
        // Page 15 in German and French.
        self::assertSame(2, $summary['count']);
        self::assertSame(0, $summary['elsewhere']);
    }

    #[Test]
    public function theRowShowsTheNumberAndOpensTheOverview(): void
    {
        $this->login(1);

        self::assertMatchesRegularExpression(
            '#<a class="nr-mcp-agent-row" href="[^"]*/translations\?[^"]*id=1&amp;depth=999&amp;lang=0"><span class="nr-mcp-agent-row-text"><span class="nr-mcp-agent-row-label">Missing translations</span><span class="nr-mcp-agent-row-secondary">9 found\. Below “Website”\. Elsewhere: 2\.</span>#',
            $this->widget(),
        );
    }

    #[Test]
    public function noRowForAUserWhoMayNotOpenTheOverview(): void
    {
        $this->login(4);

        self::assertStringNotContainsString('Missing translations', $this->widget());
    }

    #[Test]
    public function noRowWhileNoTranslationIsMissing(): void
    {
        $this->getConnectionPool()->getConnectionForTable('pages')->update('pages', ['deleted' => 1], ['doktype' => 1, 'sys_language_uid' => 0]);
        $this->login(1);

        self::assertSame(0, $this->get(MissingTranslations::class)->summary()['count'] ?? null);
        self::assertStringNotContainsString('Missing translations', $this->widget());
    }

    #[Test]
    public function noRowInADraftWorkspace(): void
    {
        $this->login(1);
        $GLOBALS['BE_USER']->workspace = 1;

        self::assertNull($this->get(MissingTranslations::class)->summary());
    }
}

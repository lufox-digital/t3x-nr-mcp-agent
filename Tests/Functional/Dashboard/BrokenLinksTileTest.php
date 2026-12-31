<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Functional\Dashboard;

use Netresearch\NrMcpAgent\Service\Assistant\BrokenLinks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Backend\Module\ModuleData;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\FormProtection\FormProtectionFactory;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Dashboard\WidgetRegistry;
use TYPO3\CMS\Linkvalidator\Controller\LinkValidatorController;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * The tile "Broken links" in "Recommended for your website" and the row in
 * "Check website", with EXT:linkvalidator installed. broken_links.csv holds links on two websites
 * (pages 1 and 20): on visible, hidden and deleted pages, on pages an editor
 * may not see, in two languages, in a content type and a field the editors
 * may not edit, of a table and a link type that do not exist.
 */
final class BrokenLinksTileTest extends FunctionalTestCase
{
    // In TYPO3 13.4 linkvalidator requires EXT:info.
    protected array $coreExtensionsToLoad = ['dashboard', 'filelist', 'info', 'linkvalidator', 'workspaces'];

    protected array $testExtensionsToLoad = [
        'netresearch/nr-vault',
        'netresearch/nr-llm',
        'netresearch/nr-mcp-agent',
    ];

    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => ['nr_mcp_agent' => ['llmTaskUid' => '1']],
        'SYS'        => ['phpTimeZone' => 'UTC'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/broken_links.csv');
    }

    private function login(int $userUid): void
    {
        $GLOBALS['BE_USER'] = $this->setUpBackendUser($userUid);
        $GLOBALS['LANG']    = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($GLOBALS['BE_USER']);
    }

    private function tile(string $widget = 'nrMcpAgentRecommendations'): string
    {
        $request = (new ServerRequest('https://example.com/typo3/module/dashboard'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('route', new Route('/module/dashboard', []));
        $html = $this->get(WidgetRegistry::class)->getAvailableWidget($request, $widget)->renderWidgetContent();

        return (string) preg_replace('/\s+/', ' ', $html);
    }

    /**
     * What the user reads, and how many links the module lists for them.
     *
     * @return iterable<string, array{user: int, count: int, elsewhere: int, page: string, checked: int}>
     */
    public static function users(): iterable
    {
        // Every link on visible pages of "Website"; the other website holds one.
        yield 'administrator' => ['user' => 1, 'count' => 10, 'elsewhere' => 1, 'page' => 'Website', 'checked' => 1766966400];
        // Default language only; not the pages they may not see, not the content type and field they may not edit.
        yield 'editor of one website' => ['user' => 2, 'count' => 4, 'elsewhere' => 0, 'page' => 'Website', 'checked' => 1766966400];
        // Mounted on one page, every language: its content and its properties, with the translation.
        yield 'editor with a page mount' => ['user' => 3, 'count' => 4, 'elsewhere' => 0, 'page' => 'Startseite', 'checked' => 1767052800];
        // May not edit content: the page property only.
        yield 'editor without the content table' => ['user' => 5, 'count' => 1, 'elsewhere' => 0, 'page' => 'Website', 'checked' => 1767052807];
        yield 'editor of both websites' => ['user' => 6, 'count' => 4, 'elsewhere' => 1, 'page' => 'Website', 'checked' => 1766966400];
    }

    #[Test]
    #[DataProvider('users')]
    public function theNumberIsWhatTheUserMaySee(int $user, int $count, int $elsewhere, string $page, int $checked): void
    {
        $this->login($user);

        $summary = $this->get(BrokenLinks::class)->summary();

        self::assertNotNull($summary);
        self::assertSame(
            ['count' => $count, 'elsewhere' => $elsewhere, 'page' => $page, 'checked' => $checked],
            array_intersect_key($summary, ['count' => 1, 'elsewhere' => 1, 'page' => 1, 'checked' => 1]),
        );
    }

    /** "View" sends the module's own filter form: the module then lists as many links as the tile counts. */
    #[Test]
    #[DataProvider('users')]
    public function theNumberEqualsTheListThatOpens(int $user, int $count, int $elsewhere, string $page, int $checked): void
    {
        $this->login($user);
        $summary = $this->get(BrokenLinks::class)->summary();
        self::assertNotNull($summary);

        $listed = $this->linksListedByTheModule($summary['uri'], $summary['post']);

        self::assertCount($count, $listed);
        self::assertCount($summary['count'], $listed);
    }

    /**
     * Page TSconfig decides in the module whether links on hidden pages are
     * listed, so it decides for the number too.
     */
    #[Test]
    public function linksOnHiddenPagesCountWhereTheModuleListsThem(): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable('pages')->update('pages', ['TSconfig' => 'mod.linkvalidator.checkhidden = 1'], ['uid' => 1]);
        $this->login(1);

        $summary = $this->get(BrokenLinks::class)->summary();

        self::assertNotNull($summary);
        self::assertSame(12, $summary['count']);
        self::assertCount(12, $this->linksListedByTheModule($summary['uri'], $summary['post']));
    }

    /**
     * @param array<string, string> $post
     *
     * @return list<string>
     */
    private function linksListedByTheModule(string $uri, array $post): array
    {
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        parse_str(http_build_query($post), $body);
        $module = $this->get(ModuleProvider::class)->getModule('web_linkvalidator');
        self::assertNotNull($module);
        // As the backend's route dispatcher does, which this call goes around.
        self::assertIsString($query['token'] ?? null);
        self::assertTrue($this->get(FormProtectionFactory::class)->createForType('backend')->validateToken($query['token'], 'route', $module->getIdentifier()), 'TYPO3 refuses the token of the link.');
        $request = (new ServerRequest('https://example.com' . $uri, 'POST'))
            ->withQueryParams($query)
            ->withParsedBody($body)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('route', new Route('/module', [...$module->getDefaultRouteOptions()['_default'], '_identifier' => $module->getIdentifier()]))
            ->withAttribute('module', $module)
            ->withAttribute('moduleData', ModuleData::createFromModule($module, []))
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams(['HTTP_HOST' => 'example.com']));
        $GLOBALS['TYPO3_REQUEST'] = $request;
        $html                     = (string) $this->get(LinkValidatorController::class)($request)->getBody();
        preg_match_all('/<template id="linkvalidatorModal-broken-link_(\d+)"/', $html, $matches);

        return $matches[1];
    }

    #[Test]
    public function theTileShowsTheNumberTheAgeOfTheCheckAndTheWayToTheList(): void
    {
        $this->login(2);

        $html = $this->tile();

        self::assertStringContainsString('<li class="nr-mcp-agent-tile nr-mcp-agent-tile-brokenLinks"> <p class="nr-mcp-agent-tile-figure"><span class="nr-mcp-agent-tile-count">4</span> <span class="nr-mcp-agent-tile-label">Broken links</span></p>', $html);
        self::assertMatchesRegularExpression('#<p class="nr-mcp-agent-tile-detail">As of [^<]*(29-12-25|2025-12-29)[^<]*\.</p>#', $html);
        self::assertMatchesRegularExpression('#<form class="nr-mcp-agent-tile-form" method="post" action="[^"]*/module/[^"]*id=1"> <input type="hidden" name="report_values" value="1" /><input type="hidden" name="report_search_levels" value="999" />(<input type="hidden" name="report_SET\[[a-z]+\]" value="1" />)+ <button type="submit" class="btn btn-primary nr-mcp-agent-tile-action" aria-label="View: 4 Broken links">View</button> </form>#', $html);
        self::assertStringContainsString('I’ve found a few things on your website', $html);
    }

    #[Test]
    public function theTileNamesThePageTreeWhereAnotherOneHoldsBrokenLinksToo(): void
    {
        $this->login(6);

        self::assertStringContainsString('<p class="nr-mcp-agent-tile-detail">Below “Website”. Elsewhere: 1. As of ', $this->tile());
    }

    /** "Check website" has a row with the tile's number, age and list. */
    #[Test]
    public function theRowInCheckWebsiteShowsWhatTheTileShows(): void
    {
        $this->login(6);

        $row = $this->tile('nrMcpAgentWebsiteCheck');

        self::assertMatchesRegularExpression('#<form method="post" action="[^"]*/module/[^"]*id=1"> <input type="hidden" name="report_values" value="1" /><input type="hidden" name="report_search_levels" value="999" />(<input type="hidden" name="report_SET\[[a-z]+\]" value="1" />)+ <button type="submit" class="nr-mcp-agent-row"><span class="nr-mcp-agent-row-text"><span class="nr-mcp-agent-row-label">Broken links</span><span class="nr-mcp-agent-row-secondary">4 found\. Below “Website”\. In your other page trees: 1\. As of [^<]*(29-12-25|2025-12-29)[^<]*\.</span></span>#', $row);
    }

    #[Test]
    public function noRowInCheckWebsiteWithoutStoredLinksOrAccess(): void
    {
        $this->login(4);
        self::assertStringNotContainsString('Broken links', $this->tile('nrMcpAgentWebsiteCheck'));

        $this->get(ConnectionPool::class)->getConnectionForTable('tx_linkvalidator_link')->truncate('tx_linkvalidator_link');
        $this->login(1);
        self::assertStringNotContainsString('Broken links', $this->tile('nrMcpAgentWebsiteCheck'));
    }

    /**
     * An empty table is what a check without findings and no check at all
     * leave behind: neither the tile nor the widget calls that a success.
     */
    #[Test]
    public function withoutStoredLinksTheTileDoesNotSayThatAllIsWell(): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable('tx_linkvalidator_link')->truncate('tx_linkvalidator_link');
        $this->login(2);

        $html = $this->tile();

        self::assertMatchesRegularExpression('#<li class="nr-mcp-agent-tile nr-mcp-agent-tile-brokenLinks nr-mcp-agent-tile-done"> <p class="nr-mcp-agent-tile-done-text">I don’t know of any broken links\. I can’t see here whether TYPO3’s link check has already gone through your pages\.</p> </li>#', $html);
        self::assertStringNotContainsString('nothing is open right now', $html);
        self::assertStringNotContainsString('No open recommendations', $html);
        // The other tiles keep their success state.
        self::assertStringContainsString('nr-mcp-agent-tile-check', $html);
    }

    #[Test]
    public function noTileForAUserWhoMayNotOpenTheModule(): void
    {
        $this->login(4);

        self::assertStringNotContainsString('nr-mcp-agent-tile-brokenLinks', $this->tile());
    }

    /** The module works in the live workspace only. */
    #[Test]
    public function noTileInADraftWorkspace(): void
    {
        $this->login(1);
        $GLOBALS['BE_USER']->workspace = 1;

        self::assertNull($this->get(BrokenLinks::class)->summary());
    }
}

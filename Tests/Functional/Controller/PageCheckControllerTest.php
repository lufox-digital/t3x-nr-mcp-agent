<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Functional\Controller;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Netresearch\NrMcpAgent\Controller\PageCheckController;
use Netresearch\NrMcpAgent\Service\Assistant\PageCheckList;
use Netresearch\NrMcpAgent\Service\Assistant\PageChecks;
use Netresearch\NrMcpAgent\Tests\Functional\Service\Assistant\PageCheckFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Dashboard\WidgetRegistry;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * The lists of the site-wide checks and the dashboard entries that open them:
 * the number on the dashboard is the number of rows (PageCheckFixture).
 */
final class PageCheckControllerTest extends FunctionalTestCase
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
        $this->addForm(401, 1, null);
        $this->addForm(402, 1, 'EXT:nr_mcp_agent/Tests/Functional/Fixtures/weg.form.yaml', ['header' => '<b>Kontakt</b>']);
    }

    /**
     * @param array<string, string> $query
     */
    private function render(array $query): DOMXPath
    {
        $module = $this->get(ModuleProvider::class)->getModule('nr_mcp_agent_chat');
        self::assertNotNull($module);
        $request = (new ServerRequest('https://example.com/typo3/module/tools/nr-mcp-agent-chat/page-check', 'GET'))
            ->withQueryParams($query)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('route', new Route('path', $module->getDefaultRouteOptions()['_default'] ?? []))
            ->withAttribute('module', $module)
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams([]));
        $GLOBALS['TYPO3_REQUEST'] = $request;

        return $this->dom((string) $this->get(PageCheckController::class)->listAction($request)->getBody());
    }

    private function widget(string $identifier): DOMXPath
    {
        $request = (new ServerRequest('https://example.com/typo3/module/dashboard'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('route', new Route('/module/dashboard', []));

        return $this->dom($this->get(WidgetRegistry::class)->getAvailableWidget($request, $identifier)->renderWidgetContent());
    }

    private function dom(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        // libxml does not know every HTML5 element.
        self::assertTrue($dom->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR));

        return new DOMXPath($dom);
    }

    private function text(DOMXPath $dom, string $query): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $dom->query($query)?->item(0)?->textContent ?? ''));
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function checks(): iterable
    {
        yield 'outdated content' => [PageChecks::OUTDATED, 3, 'Outdated content3 found. Not changed for more than 12 months.'];
        yield 'forms' => [PageChecks::FORMS, 2, 'Forms with problems2 found. No form is chosen, or it does not exist.'];
        yield 'SEO problems' => [PageChecks::SEO, 9, 'SEO problems9 found. Missing titles, or titles and meta descriptions used more than once.'];
    }

    /** The row in "Check website" opens the list, and the list has as many rows as the number says. */
    #[Test]
    #[DataProvider('checks')]
    public function theNumberIsTheLengthOfTheListThatOpens(string $check, int $count, string $row): void
    {
        $this->login(2);
        $links = $this->widget('nrMcpAgentWebsiteCheck')->query('//a[contains(@href, "check=' . $check . '")]');
        self::assertNotFalse($links);
        self::assertCount(1, $links);
        $link = $links->item(0);
        self::assertInstanceOf(DOMElement::class, $link);
        self::assertSame($row, trim((string) preg_replace('/\s+/', ' ', $link->textContent)));
        parse_str((string) parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
        self::assertArrayHasKey('token', $query);

        $list = $this->render(['check' => is_string($query['check'] ?? null) ? $query['check'] : '']);

        self::assertSame((float) $count, $list->evaluate('count(//tbody/tr)'));
        self::assertSame($count . ' found.', $this->text($list, '//p[not(@class)]'));
    }

    /** The tile in "Recommended for your website" shows the number of the same check. */
    #[Test]
    public function theTileShowsTheNumberOfOutdatedPages(): void
    {
        $this->login(2);
        $tile = $this->widget('nrMcpAgentRecommendations');

        self::assertSame('3 Possibly outdated content', $this->text($tile, '//li[contains(@class, "nr-mcp-agent-tile-outdated")]/p[1]'));
        self::assertSame('Not changed for more than 12 months.', $this->text($tile, '//li[contains(@class, "nr-mcp-agent-tile-outdated")]/p[2]'));
        self::assertSame('View: 3 Possibly outdated content', $tile->evaluate('string(//li[contains(@class, "nr-mcp-agent-tile-outdated")]/a/@aria-label)'));
    }

    /** With nothing outdated the tile says so, and "Check website" has no row for it. */
    #[Test]
    public function withoutOutdatedPagesTheTileSaysSo(): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable('pages')->executeStatement('UPDATE pages SET tstamp = 1798000000');
        $this->login(2);

        self::assertStringContainsString('I don’t know of any page you may edit that hasn’t changed for more than 12 months', $this->text($this->widget('nrMcpAgentRecommendations'), '//li[contains(@class, "nr-mcp-agent-tile-outdated")]'));
        self::assertSame(0.0, $this->widget('nrMcpAgentWebsiteCheck')->evaluate('count(//a[contains(@href, "check=outdated")])'));
        self::assertSame('I don’t know of any page you may edit that hasn’t changed for that long.', $this->text($this->render(['check' => 'outdated']), '//p[not(@class)]'));
    }

    /** A user who may not edit content gets neither tile nor row, and the list says why it is empty. */
    #[Test]
    public function whoMayNotEditContentIsOfferedNoCheckOfIt(): void
    {
        $this->login(3);

        self::assertSame(0.0, $this->widget('nrMcpAgentRecommendations')->evaluate('count(//li[contains(@class, "nr-mcp-agent-tile-outdated")])'));
        $list = $this->render(['check' => 'outdated']);
        self::assertSame(0.0, $list->evaluate('count(//table)'));
        self::assertStringContainsString('you may not edit what it looks at', $this->text($list, '//p[not(@class)]'));
    }

    /** A row names the page, where it lies, its language and the last change, and opens it in the page module. */
    /** The chat's list of allowed groups binds the page that the dashboard opens, too. */
    #[Test]
    public function whoMayNotUseTheChatSeesNoPage(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nr_mcp_agent']['allowedGroups'] = '99';
        $this->login(2);

        $list = $this->render(['check' => 'seo']);

        self::assertSame('SEO problems', $this->text($list, '//h1'));
        self::assertCount(0, $list->query('//table') ?: []);
        self::assertStringNotContainsString('Kontakt', $this->text($list, '//body'));
    }

    #[Test]
    public function aRowOpensThePageInItsLanguage(): void
    {
        $this->login(1);
        $list = $this->render(['check' => 'outdated']);

        $row = '//tbody/tr[th[contains(., "Old")]]';
        self::assertSame('English', $this->text($list, $row . '/td[1]'));
        self::assertStringContainsString('2023', $this->text($list, $row . '/td[2]'));
        self::assertSame('Open page “Old”', $list->evaluate('string(' . $row . '//a/@aria-label)'));
        parse_str((string) parse_url($list->evaluate('string(' . $row . '//a/@href)'), PHP_URL_QUERY), $query);
        self::assertSame(['2', '1', ['1']], [$query['id'] ?? null, $query['language'] ?? null, $query['languages'] ?? null]);
    }

    /** Editor input is shown as text, and the link leads to the element. */
    #[Test]
    public function aFormRowNamesTheElementAndWhatIsWrong(): void
    {
        $this->login(1);
        $list = $this->render(['check' => 'forms']);

        self::assertSame('“Formular 401”: no form is chosen.', $this->text($list, '//tbody/tr[1]/td[2]'));
        self::assertSame('“<b>Kontakt</b>”: the form “EXT:nr_mcp_agent/Tests/Functional/Fixtures/weg.form.yaml” does not exist.', $this->text($list, '//tbody/tr[2]/td[2]'));
        self::assertStringEndsWith('#element-tt_content-402', $list->evaluate('string(//tbody/tr[2]//a/@href)'));
    }

    #[Test]
    public function anSeoRowSaysWhatIsWrong(): void
    {
        $this->login(1);
        $list = $this->render(['check' => 'seo']);

        self::assertSame('2 pages have the title “Team”.', $this->text($list, '//tbody/tr[th[contains(., "Team")]][last()]/td[2]/div[1]'));
        // The SEO title is the shared one, not the page's own.
        self::assertSame('2 pages have the title “Kontakt”.', $this->text($list, '//tbody/tr[th[contains(., "Anders")]]/td[2]'));
        self::assertSame('2 pages have the meta description “unser angebot”.', $this->text($list, '//tbody/tr[th[contains(., "Presse")]]/td[2]'));
        self::assertSame('The page has no title.', $this->text($list, '//tbody/tr[1]/td[2]'));
        self::assertSame('[No title]', $this->text($list, '//tbody/tr[1]/th/text()[1]'));
    }

    /** Past the last page the list shows the last one; pages link to their neighbours. */
    #[Test]
    public function aLongListIsPaged(): void
    {
        $this->login(1);
        $list = $this->get(PageCheckList::class);

        $second = $list->build(PageChecks::OUTDATED, 2, 2);
        self::assertNotNull($second);
        self::assertSame(5, $second['count']);
        self::assertSame(['Nur ansehen', 'Old'], array_column($second['rows'], 'title'));
        self::assertNotNull($second['pagination']);
        self::assertSame('Page 2 of 3', $second['pagination']['status']);
        self::assertStringNotContainsString('page=', $second['pagination']['previous']);
        self::assertStringContainsString('page=3', $second['pagination']['next']);

        $last = $list->build(PageChecks::OUTDATED, 9, 2);
        self::assertNotNull($last);
        self::assertSame(['Eine Sekunde aelter'], array_column($last['rows'], 'title'));
        self::assertSame('', $last['pagination']['next'] ?? null);
        self::assertNull($list->build(PageChecks::OUTDATED, 1)['pagination'] ?? null);
    }

    /** An unknown check opens the first one. */
    #[Test]
    public function anUnknownCheckOpensOutdatedContent(): void
    {
        $this->login(1);

        self::assertSame('Possibly outdated content', $this->text($this->render(['check' => 'x']), '//h1'));
    }
}

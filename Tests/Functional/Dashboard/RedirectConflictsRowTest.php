<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Functional\Dashboard;

use Netresearch\NrMcpAgent\Service\Assistant\RedirectConflicts;
use Netresearch\NrMcpAgent\Tests\Functional\Service\Assistant\PageCheckFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Backend\Module\ModuleData;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\FormProtection\FormProtectionFactory;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Registry;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Dashboard\WidgetRegistry;
use TYPO3\CMS\Redirects\Command\CheckIntegrityCommand;
use TYPO3\CMS\Redirects\Repository\Demand;
use TYPO3\CMS\Redirects\Repository\RedirectRepository;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * The row "Redirects" in "Check website", with EXT:redirects installed.
 *
 * Three redirects are in conflict with a page: 1 on the website of editor 2,
 * 2 there too, but it leads to a page they may not see, 3 on the other
 * website. 4 has no conflict, 6 is deleted. 5 is shadowed by another
 * redirect, a conflict only TYPO3 14 knows.
 */
final class RedirectConflictsRowTest extends FunctionalTestCase
{
    use PageCheckFixture;

    protected array $coreExtensionsToLoad = ['dashboard', 'filelist', 'redirects', 'seo', 'workspaces'];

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
        $this->get(ConnectionPool::class)->getConnectionForTable('pages')->insert('pages', ['uid' => 50, 'pid' => 1, 'title' => 'Intern', 'perms_everybody' => 0]);
        $redirects = $this->get(ConnectionPool::class)->getConnectionForTable('sys_redirect');
        foreach ([
            [1, 'example.com', 't3://page?uid=2', 'self_reference', 0],
            [2, 'example.com', 't3://page?uid=50', 'self_reference', 0],
            [3, 'second.example.com', '/', 'self_reference', 0],
            [4, 'example.com', '/', 'no_conflict', 0],
            [5, 'example.com', '/', 'shadowed', 0],
            [6, 'example.com', '/', 'self_reference', 1],
        ] as [$uid, $host, $target, $status, $deleted]) {
            $redirects->insert('sys_redirect', ['uid' => $uid, 'pid' => 0, 'source_host' => $host, 'source_path' => '/r' . $uid, 'target' => $target, 'integrity_status' => $status, 'deleted' => $deleted]);
        }
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function users(): iterable
    {
        yield 'administrator' => [1, 3];
        yield 'editor of one website' => [2, 1];
    }

    /** The row opens the redirects module, which then lists as many redirects as the number says. */
    #[Test]
    #[DataProvider('users')]
    public function theNumberIsTheLengthOfTheModulesList(int $user, int $count): void
    {
        $this->login($user);
        $summary = $this->get(RedirectConflicts::class)->summary();

        self::assertNotNull($summary);
        self::assertSame($count, $summary['count']);
        self::assertSame((new Typo3Version())->getMajorVersion() >= 14 ? 1 : 0, $summary['elsewhere']);

        parse_str((string) parse_url($summary['uri'], PHP_URL_QUERY), $query);
        $module = $this->get(ModuleProvider::class)->getModule('site_redirects');
        self::assertNotNull($module);
        // As the backend's route dispatcher does, which this call goes around.
        self::assertIsString($query['token'] ?? null);
        self::assertTrue($this->get(FormProtectionFactory::class)->createForType('backend')->validateToken($query['token'], 'route', $module->getIdentifier()), 'TYPO3 refuses the token of the link.');
        $demand = Demand::fromRequest((new ServerRequest('https://example.com' . $summary['uri']))
            ->withQueryParams($query)
            ->withAttribute('moduleData', ModuleData::createFromModule($module, [])));
        self::assertCount($count, $this->get(RedirectRepository::class)->findRedirectsByDemand($demand));
    }

    /** Without the module or the right to read redirects there is no row. */
    #[Test]
    public function whoMayNotReadRedirectsGetsNoNumber(): void
    {
        $this->login(3);
        self::assertNull($this->get(RedirectConflicts::class)->summary());

        $this->login(4);
        self::assertNull($this->get(RedirectConflicts::class)->summary());
    }

    #[Test]
    public function theRowNamesTheConflictAndTheAgeOfTheCheck(): void
    {
        $this->login(2);
        $others = (new Typo3Version())->getMajorVersion() >= 14 ? ' With another conflict: 1.' : '';
        self::assertStringContainsString('1 found. Conflict: Self reference.' . $others . '</span>', $this->widget());

        $this->get(Registry::class)->set('tx_redirects', CheckIntegrityCommand::REGISTRY_KEY_LAST_TIMESTAMP_CHECK_INTEGRITY, 1798000000);
        self::assertMatchesRegularExpression('/Self reference\.' . preg_quote($others, '/') . ' As of [^<]*(26|2026)[^<]*\.<\/span>/', $this->widget());
    }

    /** The number is kept between requests and follows a saved redirect at once. */
    #[Test]
    public function aDeletedRedirectIsGoneFromTheNumberAtOnce(): void
    {
        $this->login(1);
        $conflicts = $this->get(RedirectConflicts::class);
        self::assertSame(3, $conflicts->summary()['count'] ?? null);
        // Past DataHandler, as the integrity check writes: the kept number is shown.
        $this->get(ConnectionPool::class)->getConnectionForTable('sys_redirect')->update('sys_redirect', ['integrity_status' => 'no_conflict'], ['uid' => 2]);
        self::assertSame(3, $conflicts->summary()['count'] ?? null);
        // The end of a check is the time shown next to the number, so both are new.
        $this->get(Registry::class)->set('tx_redirects', CheckIntegrityCommand::REGISTRY_KEY_LAST_TIMESTAMP_CHECK_INTEGRITY, 1798000000);
        $summary = $conflicts->summary();
        self::assertSame([2, 1798000000], [$summary['count'] ?? null, $summary['checked'] ?? null]);

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], ['sys_redirect' => [3 => ['delete' => 1]]]);
        $dataHandler->process_cmdmap();
        self::assertSame([], $dataHandler->errorLog);

        self::assertSame(1, $conflicts->summary()['count'] ?? null);
    }

    #[Test]
    public function withoutAConflictThereIsNoRow(): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable('sys_redirect')->executeStatement("UPDATE sys_redirect SET integrity_status = 'no_conflict'");
        $this->login(1);

        self::assertSame(['count' => 0, 'elsewhere' => 0, 'kind' => '', 'checked' => 0, 'uri' => ''], $this->get(RedirectConflicts::class)->summary());
        self::assertStringNotContainsString('Redirects', $this->widget());
    }

    private function widget(): string
    {
        $request = (new ServerRequest('https://example.com/typo3/module/dashboard'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('route', new Route('/module/dashboard', []));

        return $this->get(WidgetRegistry::class)->getAvailableWidget($request, 'nrMcpAgentWebsiteCheck')->renderWidgetContent();
    }
}

<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Unit\Dashboard;

use Netresearch\NrMcpAgent\Backend\ToolbarItems\ChatToolbarItem;
use Netresearch\NrMcpAgent\Configuration\ExtensionConfiguration;
use Netresearch\NrMcpAgent\Dashboard\RecommendationsWidget;
use Netresearch\NrMcpAgent\Dashboard\WebsiteCheckWidget;
use Netresearch\NrMcpAgent\Domain\Repository\PageChoiceRepository;
use Netresearch\NrMcpAgent\Service\AltText\MissingAltTextList;
use Netresearch\NrMcpAgent\Service\Assistant\ChatStartUriBuilder;
use Netresearch\NrMcpAgent\Service\Assistant\NullOpenPointReader;
use Netresearch\NrMcpAgent\Service\Assistant\PageCheckList;
use Netresearch\NrMcpAgent\Service\Assistant\PageChecks;
use Netresearch\NrMcpAgent\Service\Assistant\RedirectConflicts;
use Netresearch\NrMcpAgent\Service\Assistant\SkillResolverInterface;
use Netresearch\NrMcpAgent\Tests\Unit\Service\Assistant\SkillLabelsStub;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\View\BackendViewFactory;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Dashboard\Widgets\WidgetConfigurationInterface;

/**
 * The checks with a list of this extension, and the redirects, in "Recommended
 * for your website" and "Check website". Labels are not loaded here, so a
 * label reads as its key, without its numbers.
 */
final class PageCheckWidgetsTest extends TestCase
{
    use SkillLabelsStub;

    private function chatAccess(): ChatToolbarItem
    {
        $config = $this->createMock(ExtensionConfiguration::class);
        $config->method('getLlmTaskUid')->willReturn(1);
        $config->method('getAllowedGroupIds')->willReturn([]);

        return new ChatToolbarItem($config, $this->createMock(PageRenderer::class));
    }

    private function viewFactory(): BackendViewFactory
    {
        // Final, and only needed for rendering.
        return (new ReflectionClass(BackendViewFactory::class))->newInstanceWithoutConstructor();
    }

    /**
     * @param array<string, int|null> $counts check => number
     */
    private function checks(array $counts, int $months = 12): PageChecks
    {
        $checks = $this->createMock(PageChecks::class);
        $checks->method('count')->willReturnCallback(static fn (string $check): ?int => $counts[$check] ?? null);
        $checks->method('months')->willReturn($months);

        return $checks;
    }

    private function list(): PageCheckList
    {
        $list = $this->createMock(PageCheckList::class);
        $list->method('uri')->willReturnCallback(static fn (string $check): string => '/list?check=' . $check);

        return $list;
    }

    /**
     * @return array{available: bool, intro: string, tiles: list<array<string, mixed>>, points: list<array<string, mixed>>}
     */
    private function recommendations(PageChecks $checks): array
    {
        return (new RecommendationsWidget(
            $this->createMock(WidgetConfigurationInterface::class),
            $this->viewFactory(),
            $this->chatAccess(),
            new NullOpenPointReader(),
            $this->createMock(PageChoiceRepository::class),
            $this->skillLabels([]),
            $this->createMock(SkillResolverInterface::class),
            new ChatStartUriBuilder($this->createMock(UriBuilder::class)),
            pageChecks: $checks,
            pageCheckList: $this->list(),
        ))->templateVariables();
    }

    /**
     * @param array{count: int, elsewhere: int, kind: string, checked: int, uri: string}|null $redirects
     *
     * @return list<array<string, mixed>> the rows after "Missing alt texts"
     */
    private function rows(PageChecks $checks, ?array $redirects = null): array
    {
        $conflicts = $this->createMock(RedirectConflicts::class);
        $conflicts->method('summary')->willReturn($redirects);

        return array_slice((new WebsiteCheckWidget(
            $this->createMock(WidgetConfigurationInterface::class),
            $this->viewFactory(),
            $this->chatAccess(),
            $this->createMock(MissingAltTextList::class),
            new ChatStartUriBuilder($this->createMock(UriBuilder::class)),
            pageChecks: $checks,
            pageCheckList: $this->list(),
            redirects: $conflicts,
        ))->templateVariables()['checks'], 1);
    }

    /**
     * @return iterable<string, array{int, int, string, string}>
     */
    public static function outdatedCounts(): iterable
    {
        yield 'several' => [3, 12, 'outdated.label', 'outdated.detail'];
        yield 'one page, one month' => [1, 1, 'outdated.labelOne', 'outdated.detailOne'];
    }

    #[Test]
    #[DataProvider('outdatedCounts')]
    public function theTileOfOutdatedContentOpensItsList(int $count, int $months, string $label, string $detail): void
    {
        $variables = $this->recommendations($this->checks([PageChecks::OUTDATED => $count], $months));

        self::assertSame('recommendations.intro', $variables['intro']);
        self::assertSame([[
            'key'    => 'outdated',
            'count'  => $count,
            'label'  => $label,
            'detail' => $detail,
            'done'   => '',
            'action' => ['text' => 'altTexts.view', 'name' => 'tile.actionName', 'uri' => '/list?check=outdated', 'start' => null],
        ]], $variables['tiles']);
    }

    #[Test]
    public function withNothingOutdatedTheTileIsDone(): void
    {
        $variables = $this->recommendations($this->checks([PageChecks::OUTDATED => 0]));

        self::assertSame('recommendations.allDone', $variables['intro']);
        self::assertSame([['key' => 'outdated', 'count' => 0, 'label' => 'outdated.label', 'detail' => '', 'done' => 'outdated.done', 'action' => null]], $variables['tiles']);
    }

    /** Switched off, or not the user's to fix: no tile, and no claim that all is done. */
    #[Test]
    public function withoutTheCheckThereIsNoTile(): void
    {
        $variables = $this->recommendations($this->checks([]));

        self::assertSame([], $variables['tiles']);
        self::assertSame('recommendations.empty', $variables['intro']);
    }

    /** Only the checks that found something are rows, in a fixed order. */
    #[Test]
    public function everyCheckThatFoundSomethingIsARow(): void
    {
        self::assertSame([
            ['label' => 'websiteCheck.outdated', 'uri' => '/list?check=outdated', 'start' => null, 'secondary' => 'websiteCheck.found outdated.detail'],
            ['label' => 'websiteCheck.forms', 'uri' => '/list?check=forms', 'start' => null, 'secondary' => 'websiteCheck.found websiteCheck.forms.detail'],
            ['label' => 'websiteCheck.seo', 'uri' => '/list?check=seo', 'start' => null, 'secondary' => 'websiteCheck.found websiteCheck.seo.detail'],
        ], $this->rows($this->checks([PageChecks::SEO => 1, PageChecks::FORMS => 2, PageChecks::OUTDATED => 3])));

        self::assertSame(['websiteCheck.forms'], array_column($this->rows($this->checks([PageChecks::SEO => 0, PageChecks::FORMS => 2])), 'label'));
    }

    /**
     * @return iterable<string, array{int, int, string}>
     */
    public static function redirectDetails(): iterable
    {
        yield 'one kind, age unknown' => [0, 0, 'websiteCheck.found websiteCheck.redirects.kind'];
        yield 'another kind' => [2, 0, 'websiteCheck.found websiteCheck.redirects.kind websiteCheck.redirects.elsewhere'];
    }

    #[Test]
    #[DataProvider('redirectDetails')]
    public function conflictingRedirectsAreARow(int $elsewhere, int $checked, string $secondary): void
    {
        self::assertSame(
            [['label' => 'websiteCheck.redirects', 'uri' => '/redirects', 'start' => null, 'secondary' => $secondary]],
            $this->rows($this->checks([]), ['count' => 4, 'elsewhere' => $elsewhere, 'kind' => 'Self reference', 'checked' => $checked, 'uri' => '/redirects']),
        );
    }

    #[Test]
    public function withoutAConflictThereIsNoRedirectsRow(): void
    {
        self::assertSame([], $this->rows($this->checks([]), ['count' => 0, 'elsewhere' => 0, 'kind' => '', 'checked' => 1798000000, 'uri' => '']));
        self::assertSame([], $this->rows($this->checks([])));
    }
}

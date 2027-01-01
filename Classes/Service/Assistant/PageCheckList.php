<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service\Assistant;

use Throwable;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\Bitmask\Permission;

/**
 * What the list of a site-wide check (PageChecks) shows: one row per finding,
 * with a link that opens the page in the page module, and the guided tour that
 * helps with it, where the chat can start it for the user.
 *
 * Titles and headers are editor input and are rendered escaped.
 *
 * @phpstan-import-type Finding from PageChecks
 */
readonly class PageCheckList
{
    /** Rows per page of the list. */
    public const PAGE_SIZE = 50;

    /** The list's route: a sub-route of the module nr_mcp_agent_chat. */
    public const ROUTE = 'nr_mcp_agent_chat.pageCheck';

    /** How much of a shared title or description a row quotes. */
    private const MAX_TEXT = 120;

    /** The guided tour each check offers; a form element is mended in its own form. */
    private const TOURS = [
        PageChecks::OUTDATED => 'inhalt-verbessern',
        PageChecks::SEO      => DescriptionTour::SKILL,
    ];

    private const PAGE_MODULE = 'web_layout';

    private const LL = 'LLL:EXT:nr_mcp_agent/Resources/Private/Language/locallang_pagecheck.xlf:';

    public function __construct(
        private PageChecks $checks,
        private SkillLabels $labels,
        private SkillResolverInterface $resolver,
        private ChatStartUriBuilder $chatStart,
        private SiteFinder $siteFinder,
        private ModuleProvider $modules,
        private UriBuilder $uriBuilder,
    ) {}

    /** The address of a check's list, on the given page of it. */
    public function uri(string $check, int $page = 1): string
    {
        return (string) $this->uriBuilder->buildUriFromRoute(self::ROUTE, ['check' => $check] + ($page > 1 ? ['page' => $page] : []));
    }

    /** "Outdated content", the name of the check; the first check's for an unknown one. */
    public function title(string $check): string
    {
        return $this->text('title.' . $this->known($check));
    }

    /**
     * The view data of a check's list; null where the check is not available
     * to the user.
     *
     * @return array{check: string, title: string, count: int, countText: string, subtitle: string, rows: list<array<string, mixed>>, pagination: array{status: string, previous: string, next: string}|null}|null
     */
    public function build(string $check, int $page, int $pageSize = self::PAGE_SIZE): ?array
    {
        $check    = $this->known($check);
        $findings = $this->checks->findings($check);
        if ($findings === null) {
            return null;
        }

        $count = count($findings);
        $last  = max(1, (int) ceil($count / max(1, $pageSize)));
        $page  = max(1, min($page, $last));
        $tour  = $this->tour($check);

        return [
            'check'      => $check,
            'title'      => $this->title($check),
            'count'      => $count,
            'countText'  => $count === 1 ? $this->text('count.one') : sprintf($this->text('count.other'), $count),
            'subtitle'   => $check === PageChecks::OUTDATED ? $this->months('subtitle.outdated') : $this->text('subtitle.' . $check),
            'rows'       => array_map(fn (array $finding): array => $this->row($finding, $tour), array_slice($findings, ($page - 1) * $pageSize, $pageSize)),
            'pagination' => $last === 1 ? null : $this->pagination($check, $page, $last),
        ];
    }

    /**
     * @return array{status: string, previous: string, next: string}
     */
    private function pagination(string $check, int $page, int $last): array
    {
        return [
            'status'   => sprintf($this->text('pagination.status'), $page, $last),
            'previous' => $page > 1 ? $this->uri($check, $page - 1) : '',
            'next'     => $page < $last ? $this->uri($check, $page + 1) : '',
        ];
    }

    /** A text with the number of months, which has its own form for one. */
    public function months(string $key): string
    {
        $months = $this->checks->months();

        return $months === 1 ? $this->text($key . '.one') : sprintf($this->text($key . '.other'), $months);
    }

    private function known(string $check): string
    {
        return in_array($check, [PageChecks::FORMS, PageChecks::SEO], true) ? $check : PageChecks::OUTDATED;
    }

    /**
     * The check's tour as the chat's catalogue knows it, and its title.
     *
     * @return array{skill: string, title: string}|null
     */
    private function tour(string $check): ?array
    {
        $name  = self::TOURS[$check] ?? null;
        $title = $name === null ? null : $this->labels->title($name);
        $skill = $name === null || $title === null ? null : $this->resolver->resolve($name);

        return $title === null || $skill === null ? null : ['skill' => $skill, 'title' => $title];
    }

    /**
     * @param Finding                                  $finding
     * @param array{skill: string, title: string}|null $tour
     *
     * @return array<string, mixed>
     */
    private function row(array $finding, ?array $tour): array
    {
        $title = $finding['title'] !== '' ? $finding['title'] : BackendUtility::getNoRecordTitle();

        return [
            'title'    => $title,
            'path'     => $this->path($finding['pageUid']),
            'language' => $this->languageTitle($finding['pageUid'], $finding['languageUid']),
            'findings' => $this->describe($finding),
            'uri'      => $this->pageUri($finding),
            'openName' => sprintf($this->text('action.openName'), $title),
            'tour'     => $tour === null ? null : [
                'label'    => $tour['title'],
                'name'     => sprintf($this->text('action.tourName'), $tour['title'], $title),
                'uri'      => $this->chatStart->build($tour['skill'], $finding['pageUid'], $finding['languageUid']),
                'skill'    => $tour['skill'],
                'page'     => $finding['pageUid'],
                'language' => $finding['languageUid'],
            ],
        ];
    }

    /**
     * What was found on the page, one sentence each.
     *
     * @param Finding $finding
     *
     * @return list<string>
     */
    private function describe(array $finding): array
    {
        if ($finding['changed'] > 0) {
            return [BackendUtility::date($finding['changed'])];
        }

        $sentences = [];
        foreach ($finding['problems'] as $problem => ['text' => $text, 'uses' => $uses]) {
            $sentences[] = match ($problem) {
                PageChecks::TITLE_MISSING                                => $this->text('problem.titleMissing'),
                PageChecks::TITLE_SHARED, PageChecks::DESCRIPTION_SHARED => sprintf($this->text('problem.' . $problem), $uses, mb_strimwidth($text, 0, self::MAX_TEXT, '…')),
                PageChecks::FORM_NONE                                    => sprintf($this->text('problem.formNone'), $this->elementName($finding)),
                default                                                  => sprintf($this->text('problem.formMissing'), $this->elementName($finding), $text),
            };
        }

        return $sentences;
    }

    /**
     * @param Finding $finding
     */
    private function elementName(array $finding): string
    {
        return trim($finding['header']) !== '' ? trim($finding['header']) : '#' . $finding['element'];
    }

    /**
     * The page in the page module, in the language and at the element of the
     * finding; empty for a user without that module. The module reads
     * `language` in TYPO3 13 and `languages` in 14; each ignores the other.
     *
     * @param Finding $finding
     */
    private function pageUri(array $finding): string
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        if (!$user instanceof BackendUserAuthentication || !$this->modules->accessGranted(self::PAGE_MODULE, $user)) {
            return '';
        }

        $uri = $this->uriBuilder->buildUriFromRoute(self::PAGE_MODULE, [
            'id'        => $finding['pageUid'],
            'language'  => $finding['languageUid'],
            'languages' => [$finding['languageUid']],
        ]);

        return (string) ($finding['element'] > 0 ? $uri->withFragment('element-tt_content-' . $finding['element']) : $uri);
    }

    /** Where the page lies, as far as the user may see the pages above it. */
    private function path(int $pageUid): string
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        $path = $user instanceof BackendUserAuthentication ? BackendUtility::getRecordPath($pageUid, $user->getPagePermsClause(Permission::PAGE_SHOW), 0) : '';

        return is_string($path) ? $path : '';
    }

    /** The language's title in the site ("Deutsch"); empty for a page outside every site. */
    private function languageTitle(int $pageUid, int $languageUid): string
    {
        try {
            return $this->siteFinder->getSiteByPageId($pageUid)->getLanguageById($languageUid)->getTitle();
        } catch (Throwable) {
            return '';
        }
    }

    private function text(string $key): string
    {
        $language = $GLOBALS['LANG'] ?? null;
        $label    = $language instanceof LanguageService ? $language->sL(self::LL . $key) : '';

        return $label !== '' ? $label : $key;
    }
}

<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service\Assistant;

use Netresearch\NrMcpAgent\Domain\Repository\PageTreeRepository;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\Bitmask\PageTranslationVisibility;

/**
 * The page translations the websites lack, as "Check website" shows them.
 * One is missing for a page and a language when all of this holds:
 * - the page is a standard page (doktype 1) in the default language, not
 *   deleted, not hidden, and not below a page that hides its subpages; its
 *   publishing dates are not considered;
 * - the user sees the page in their page tree;
 * - the page belongs to a site, and the language is a further language of
 *   that site, enabled in the site configuration, that the user may edit;
 * - the page's "Localization" setting (l18n_cfg) does not limit it to the
 *   languages it is translated into: neither "Hide default language of page"
 *   nor "Hide page if no translation for current language exists" applies,
 *   the latter as the frontend evaluates it, with the installation's default
 *   FE/hidePagesIfNotTranslatedByDefault;
 * - the page has no version in the language. A hidden version is one: the
 *   translation is in progress.
 * Every page and language counts once.
 *
 * The list is the module "Localization overview" of EXT:info, opened on every
 * level below one start page (StartPages). It shows every page below it with
 * its languages, translated or not, so it is longer than this number. As with
 * the broken links the number is that of the start page with the most of
 * them.
 *
 * Null where the user may not open that module (EXT:info may be missing) and
 * in a draft workspace, whose changes the count does not read.
 *
 * @phpstan-import-type TreePage from PageTreeRepository
 */
readonly class MissingTranslations
{
    private const MODULE = 'web_info_translations';

    /** The module's value for "infinite" depth. */
    private const ALL_LEVELS = 999;

    public function __construct(
        private PageTreeRepository $pages,
        private SiteFinder $siteFinder,
        private ModuleProvider $modules,
        private UriBuilder $uriBuilder,
    ) {}

    /**
     * @return array{count: int, elsewhere: int, page: string, uri: string}|null
     */
    public function summary(): ?array
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        if (!$user instanceof BackendUserAuthentication || $user->workspace !== 0 || !$this->modules->accessGranted(self::MODULE, $user)) {
            return null;
        }

        $pages   = $this->pages->findTree($user);
        $missing = $this->missingPerPage($pages, $this->languagesByRoot($user));
        $starts  = new StartPages($pages, $user);
        $best    = 0;
        $counts  = [];
        $total   = [];
        foreach ($starts->all() as $start) {
            $listed         = array_filter($missing, static fn (int $uid): bool => $starts->lists($start, $uid), ARRAY_FILTER_USE_KEY);
            $counts[$start] = array_sum($listed);
            $total += $listed;
            if ($counts[$start] > ($counts[$best] ?? 0)) {
                $best = $start;
            }
        }

        $count = $counts[$best] ?? 0;

        return [
            'count'     => $count,
            'elsewhere' => array_sum($total) - $count,
            'page'      => $starts->title($best),
            'uri'       => $count === 0 ? '' : (string) $this->uriBuilder->buildUriFromRoute(self::MODULE, ['id' => $best, 'depth' => self::ALL_LEVELS, 'lang' => 0]),
        ];
    }

    /**
     * The languages a page of each site should have a version in.
     *
     * @return array<int, array<int, true>> root page uid => language id => true
     */
    private function languagesByRoot(BackendUserAuthentication $user): array
    {
        $languages = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            $languages[$site->getRootPageId()] = [];
            foreach ($site->getLanguages() as $language) {
                $id = $language->getLanguageId();
                if ($id > 0 && $user->checkLanguageAccess($id)) {
                    $languages[$site->getRootPageId()][$id] = true;
                }
            }
        }

        return $languages;
    }

    /**
     * How many languages each page lacks, whoever may see it; pages that lack
     * none are left out.
     *
     * @param array<int, TreePage>         $pages
     * @param array<int, array<int, true>> $languages
     *
     * @return array<int, int>
     */
    private function missingPerPage(array $pages, array $languages): array
    {
        $translated = $this->pages->findTranslatedLanguages();
        $missing    = [];
        foreach ($pages as $uid => $page) {
            $visibility = new PageTranslationVisibility($page['translationSetting']);
            if ($page['doktype'] !== PageRepository::DOKTYPE_DEFAULT || $visibility->shouldBeHiddenInDefaultLanguage() || $visibility->shouldHideTranslationIfNoTranslatedRecordExists()) {
                continue;
            }

            // The nearest site root decides, as in SiteFinder::getSiteByPageId().
            $root = $uid;
            while (!isset($languages[$root]) && isset($pages[$root])) {
                $root = $pages[$root]['pid'];
            }

            $count = count(array_diff_key($languages[$root] ?? [], $translated[$uid] ?? []));
            if ($count > 0) {
                $missing[$uid] = $count;
            }
        }

        return $missing;
    }
}

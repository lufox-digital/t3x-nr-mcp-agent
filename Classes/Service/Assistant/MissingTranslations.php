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
 * - the user may see the page, and the overview shows it below a start page:
 *   "Hide child pages in page tree" ends that list, the User TSconfig option
 *   hideRecords.pages does not shorten it;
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
 * them; a site inside another one counts on its own. Below a hidden start page
 * nothing is counted. For a user who may not edit the default language the
 * overview opens with one language, and its menu offers the others.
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

        $languages = $this->languagesByRoot($user);
        if (array_filter($languages) === []) {
            return ['count' => 0, 'elsewhere' => 0, 'page' => '', 'uri' => ''];
        }

        $pages  = $this->pages->findTree($user);
        $starts = new StartPages($pages, $user);
        $sites  = [];
        foreach ($this->openablePages($starts, array_keys($languages)) as $start) {
            $sites[$start] = $this->siteRoot($start, $languages, $starts);
        }

        $counts = array_fill_keys(array_keys($sites), 0);
        $total  = 0;
        foreach ($this->missingPerPage($pages, $languages, $starts) as $uid => $missing) {
            $isListed = false;
            foreach ($starts->upwards($uid) as $start => $page) {
                if (($sites[$start] ?? null) === $missing['site'] && $starts->lists($start, $uid)) {
                    $isListed = true;
                    $counts[$start] += $missing['count'];
                }

                // The overview shows nothing below such a page, unless it is opened on it.
                if ($start !== $uid && $page['hidesChildPages']) {
                    break;
                }
            }

            $total += $isListed ? $missing['count'] : 0;
        }

        $count = $counts === [] ? 0 : max($counts);
        $best  = (int) array_search($count, $counts, true);

        return [
            'count'     => $count,
            'elsewhere' => $total - $count,
            'page'      => $count === 0 ? '' : $starts->title($best),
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
     * Where the overview can be opened: on the user's start pages, and on the
     * root page of a site inside one of them. The overview shows the languages
     * of the site it is opened on for every page below, so a site inside
     * another one needs a list of its own.
     *
     * @param list<int> $siteRoots
     *
     * @return list<int>
     */
    private function openablePages(StartPages $starts, array $siteRoots): array
    {
        $pages = $starts->all();
        $own   = array_fill_keys($pages, true);
        foreach ($siteRoots as $root) {
            foreach ($starts->upwards($root) as $start => $page) {
                if (isset($own[$start]) && $starts->lists($start, $root)) {
                    $pages[] = $root;
                    break;
                }
            }
        }

        return array_values(array_unique($pages));
    }

    /**
     * The root page of the site a page belongs to, the nearest one as in
     * SiteFinder::getSiteByPageId(); 0 without a site.
     *
     * @param array<int, array<int, true>> $languages
     */
    private function siteRoot(int $uid, array $languages, StartPages $starts): int
    {
        foreach ($starts->upwards($uid) as $current => $page) {
            if (isset($languages[$current])) {
                return $current;
            }
        }

        return 0;
    }

    /**
     * How many languages each page lacks, whoever may see it, and the root
     * page of its site; pages that lack none are left out.
     *
     * @param array<int, TreePage>         $pages
     * @param array<int, array<int, true>> $languages
     *
     * @return array<int, array{count: int, site: int}>
     */
    private function missingPerPage(array $pages, array $languages, StartPages $starts): array
    {
        $translated = $this->pages->findTranslatedLanguages();
        $missing    = [];
        foreach ($pages as $uid => $page) {
            $visibility = new PageTranslationVisibility($page['translationSetting']);
            if ($page['doktype'] !== PageRepository::DOKTYPE_DEFAULT || $visibility->shouldBeHiddenInDefaultLanguage() || $visibility->shouldHideTranslationIfNoTranslatedRecordExists()) {
                continue;
            }

            $site  = $this->siteRoot($uid, $languages, $starts);
            $count = count(array_diff_key($languages[$site] ?? [], $translated[$uid] ?? []));
            if ($count > 0) {
                $missing[$uid] = ['count' => $count, 'site' => $site];
            }
        }

        return $missing;
    }
}

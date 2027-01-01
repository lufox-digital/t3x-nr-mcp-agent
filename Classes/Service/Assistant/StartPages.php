<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service\Assistant;

use Netresearch\NrMcpAgent\Domain\Repository\PageTreeRepository;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

/**
 * Where a backend module that lists "this page and everything below it" has
 * to be opened for a user, and which pages it then lists. Such a module shows
 * one part of the page tree at a time, so a number that has to equal its list
 * is counted per start page.
 *
 * Start pages are the user's web mounts; for admins, and for a mount on the
 * root of the page tree, the pages directly below that root.
 *
 * @phpstan-import-type TreePage from PageTreeRepository
 */
final readonly class StartPages
{
    /**
     * @param array<int, TreePage> $pages the pages asked about and everything above them
     */
    public function __construct(
        private array $pages,
        private BackendUserAuthentication $user,
    ) {}

    /**
     * The start pages among the given pages, by uid.
     *
     * @return list<int>
     */
    public function all(): array
    {
        $mounts    = array_fill_keys($this->user->getWebmounts(), true);
        $wholeTree = $this->user->isAdmin() || isset($mounts[0]);
        $starts    = [];
        foreach ($this->pages as $uid => $page) {
            if ($page['translationOf'] === 0 && (isset($mounts[$uid]) || ($wholeTree && $page['pid'] === 0))) {
                $starts[] = $uid;
            }
        }

        sort($starts);

        return $starts;
    }

    public function title(int $start): string
    {
        return $this->pages[$start]['title'] ?? '';
    }

    /**
     * Whether the list opened on the start page holds the page: the start
     * page itself, its translations, and every page below it that is reached
     * through pages the user may see. Without $withHidden a hidden page is
     * left out, and so is everything below a page that passes its hidden
     * state on; a start page hidden in one of these ways lists nothing.
     */
    public function lists(int $start, int $uid, bool $withHidden = false): bool
    {
        $page = $this->pages[$uid] ?? null;
        if ($page === null || !$page['readable'] || !($this->pages[$start]['readable'] ?? false) || (!$withHidden && $this->isHidden($start))) {
            return false;
        }

        if ($uid === $start) {
            return true;
        }

        return ($withHidden || !$page['hidden'])
            && ($page['translationOf'] === $start || $this->isReached($start, $page['pid'], $withHidden));
    }

    /** Whether every page from the given one up to the start page is one the user may see. */
    private function isReached(int $start, int $uid, bool $withHidden): bool
    {
        foreach ($this->upwards($uid) as $current => $page) {
            if ($current === $start) {
                return true;
            }

            if (!$page['readable'] || (!$withHidden && $page['hidden'] && $page['extendToSubpages'])) {
                return false;
            }
        }

        return false;
    }

    /** Hidden itself, or below a page that passes its hidden state on. */
    private function isHidden(int $uid): bool
    {
        foreach ($this->upwards($uid) as $current => $page) {
            if ($page['hidden'] && ($current === $uid || $page['extendToSubpages'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The page and the pages above it, the nearest first. Pages whose parents
     * form a circle end the way at the first repeated page.
     *
     * @return iterable<int, TreePage>
     */
    public function upwards(int $uid): iterable
    {
        for ($seen = []; isset($this->pages[$uid]) && !isset($seen[$uid]); $uid = $this->pages[$uid]['pid']) {
            $seen[$uid] = true;
            yield $uid => $this->pages[$uid];
        }
    }
}

<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Hooks;

use Netresearch\NrMcpAgent\Service\Assistant\DescriptionTour;
use Netresearch\NrMcpAgent\Service\Assistant\PageChecks;
use Netresearch\NrMcpAgent\Service\Assistant\RedirectConflicts;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Exception\NoSuchCacheException;
use TYPO3\CMS\Core\DataHandling\DataHandler;

/**
 * Drops the dashboard's cached page counts (DescriptionTour::CACHE) when
 * DataHandler writes a page: a description added, a page hidden, moved,
 * deleted, translated or published, in any workspace. A write to a content
 * element drops the counts that read content elements (PageChecks), one to a
 * redirect the count of redirects (RedirectConflicts). A count is per user, so every user's entry goes; the next dashboard reads it anew.
 *
 * The hook runs inside whatever transaction the caller of DataHandler opened,
 * so it drops the counts by their tag: the database backend deletes the rows,
 * which stay part of that transaction. flush() would truncate the cache
 * tables, and on MySQL and MariaDB a TRUNCATE commits the open transaction
 * implicitly; the caller could then neither roll back nor release its
 * savepoint.
 */
final readonly class DashboardCountInvalidation
{
    public function __construct(
        private CacheManager $cacheManager,
    ) {}

    public function processDatamap_afterAllOperations(DataHandler $dataHandler): void
    {
        $this->flushFor($dataHandler->datamap);
    }

    public function processCmdmap_afterFinish(DataHandler $dataHandler): void
    {
        $this->flushFor($dataHandler->cmdmap);
    }

    /**
     * @param array<mixed> $map DataHandler's datamap or cmdmap
     */
    private function flushFor(array $map): void
    {
        if (($map['pages'] ?? []) !== []) {
            // Every count carries the tag, so this drops them all.
            $this->flush(DescriptionTour::CACHE_TAG);

            return;
        }

        foreach (['tt_content' => PageChecks::CONTENT_TAG, 'sys_redirect' => RedirectConflicts::CACHE_TAG] as $table => $tag) {
            if (($map[$table] ?? []) !== []) {
                $this->flush($tag);
            }
        }
    }

    private function flush(string $tag): void
    {
        try {
            $this->cacheManager->getCache(DescriptionTour::CACHE)->flushByTag($tag);
        } catch (NoSuchCacheException) {
            // Not configured (an override removed it): nothing is cached.
        }
    }
}

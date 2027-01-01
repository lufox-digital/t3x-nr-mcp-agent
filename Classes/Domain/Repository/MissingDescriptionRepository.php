<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Domain\Repository;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\Bitmask\Permission;

/**
 * The pages without a meta description the current backend user could add
 * one to: the number the dashboard shows, and the page the SEO tour starts on.
 *
 * A page version counts when the website shows it and the user may edit it
 * (EditablePageRepository, with "edit page"), the table `pages` and its field
 * `description` (where the TCA excludes it) are granted, and its
 * `description`, as the user sees it in their workspace, is empty or holds
 * only spaces: a description written in the workspace counts as written and
 * one emptied there as empty. Every language version counts on its own: each
 * needs its own description.
 *
 * The count is exact.
 */
readonly class MissingDescriptionRepository
{
    private EditablePageRepository $pages;

    public function __construct(ConnectionPool $connectionPool, SiteFinder $siteFinder)
    {
        $this->pages = new EditablePageRepository($connectionPool, $siteFinder);
    }

    /**
     * How many page versions lack a meta description, how many of them are
     * translations, and the most recently changed of them; null when the user
     * may not write a meta description at all, so there is nothing to count.
     *
     * @return array{count: int, translations: int, first: array{pageUid: int, languageUid: int, title: string}|null}|null
     */
    public function summary(): ?array
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        // A workspace below 0 is none: the user may work in no workspace.
        if (!$user instanceof BackendUserAuthentication || $user->workspace < 0 || !$this->mayWriteDescriptions($user)) {
            return null;
        }

        $count        = 0;
        $translations = 0;
        $first        = null;
        $firstKey     = null;
        foreach ($this->pages->findVersions($user, Permission::PAGE_EDIT, ['description']) as $version) {
            $row = $version['row'];
            if (trim($this->string($row['description'] ?? ''), " \t\n\r\0\x0B") !== '') {
                continue;
            }

            ++$count;
            if ($version['languageUid'] > 0) {
                ++$translations;
            }

            // The most recently changed, as the user sees it; the higher uid on a tie.
            $key = [$this->int($row['tstamp'] ?? 0), $this->int($row['uid'] ?? 0)];
            if ($firstKey === null || $key > $firstKey) {
                $firstKey = $key;
                $first    = ['pageUid' => $version['pageUid'], 'languageUid' => $version['languageUid'], 'title' => $this->string($row['title'] ?? '')];
            }
        }

        return ['count' => $count, 'translations' => $translations, 'first' => $first];
    }

    /**
     * Whether the user may write a page's meta description anywhere: the
     * table, and the field where the TCA makes it an excluded field.
     */
    private function mayWriteDescriptions(BackendUserAuthentication $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if (!$user->check('tables_modify', 'pages')) {
            return false;
        }

        $tca     = $GLOBALS['TCA'] ?? null;
        $pages   = is_array($tca) ? ($tca['pages'] ?? null) : null;
        $columns = is_array($pages) ? ($pages['columns'] ?? null) : null;
        $column  = is_array($columns) ? ($columns['description'] ?? null) : null;
        if (!is_array($column)) {
            return false;
        }

        return !(bool) ($column['exclude'] ?? false) || $user->check('non_exclude_fields', 'pages:description');
    }

    private function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}

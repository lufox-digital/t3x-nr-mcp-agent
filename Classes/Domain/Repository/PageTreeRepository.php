<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Domain\Repository;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\QueryHelper;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Type\Bitmask\Permission;

/**
 * Pages with what decides whether a list of the page tree shows them to a
 * user (StartPages): their place in the tree, whether they are hidden, and
 * whether the user has "show page" on them; and with their type, their
 * translation setting and "Hide child pages in page tree" (php_tree_stop). Live rows; deleted pages are left out.
 *
 * @phpstan-type TreePage array{pid: int, title: string, translationOf: int, readable: bool, hidden: bool, extendToSubpages: bool, hidesChildPages: bool, doktype: int, translationSetting: int}
 */
readonly class PageTreeRepository
{
    /** Uids per IN() list, below every database's parameter limit. */
    private const CHUNK = 500;

    public function __construct(
        private ConnectionPool $connectionPool,
    ) {}

    /**
     * The given pages, the pages translations belong to, and everything above
     * them, one query per level of the page tree.
     *
     * @param list<int> $uids
     *
     * @return array<int, TreePage> keyed by uid
     */
    public function findWithAncestors(array $uids, BackendUserAuthentication $user): array
    {
        $pages  = [];
        $asked  = [0 => true];
        $wanted = array_fill_keys($uids, true);
        while (($wanted = array_diff_key($wanted, $asked)) !== []) {
            $asked += $wanted;
            $next = [];
            foreach (array_chunk(array_keys($wanted), self::CHUNK) as $chunk) {
                $qb = $this->queryBuilder($user);
                $qb->where($qb->expr()->in('uid', $qb->createNamedParameter($chunk, Connection::PARAM_INT_ARRAY)));
                foreach ($qb->executeQuery()->iterateAssociative() as $row) {
                    $page = $this->page($row);
                    $next += [$page['pid'] => true, $page['translationOf'] => true];

                    $pages[$this->int($row['uid'] ?? 0)] = $page;
                }
            }

            $wanted = $next;
        }

        return $pages;
    }

    /**
     * Every page in the default language.
     *
     * @return array<int, TreePage> keyed by uid
     */
    public function findTree(BackendUserAuthentication $user): array
    {
        $qb = $this->queryBuilder($user);
        $qb->where(
            $qb->expr()->eq('sys_language_uid', $qb->createNamedParameter(0, Connection::PARAM_INT)),
            $qb->expr()->eq('t3ver_wsid', $qb->createNamedParameter(0, Connection::PARAM_INT)),
        );

        $pages = [];
        foreach ($qb->executeQuery()->iterateAssociative() as $row) {
            $pages[$this->int($row['uid'] ?? 0)] = $this->page($row);
        }

        return $pages;
    }

    /**
     * The languages each page has a version in besides the default language,
     * a hidden version included.
     *
     * @return array<int, array<int, true>> page uid => language id => true
     */
    public function findTranslatedLanguages(): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('pages');
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $result = $qb
            ->select('l10n_parent', 'sys_language_uid')
            ->from('pages')
            ->where(
                $qb->expr()->gt('sys_language_uid', $qb->createNamedParameter(0, Connection::PARAM_INT)),
                $qb->expr()->eq('t3ver_wsid', $qb->createNamedParameter(0, Connection::PARAM_INT)),
            )
            ->executeQuery();

        $languages = [];
        foreach ($result->iterateAssociative() as $row) {
            $languages[$this->int($row['l10n_parent'] ?? 0)][$this->int($row['sys_language_uid'] ?? 0)] = true;
        }

        return $languages;
    }

    private function queryBuilder(BackendUserAuthentication $user): QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('pages');
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());

        return $qb
            ->select('uid', 'pid', 'title', 'hidden', 'extendToSubpages', 'php_tree_stop', 'sys_language_uid', 'l10n_parent', 'doktype', 'l18n_cfg')
            ->addSelectLiteral(sprintf(
                'CASE WHEN %s THEN 1 ELSE 0 END AS %s',
                QueryHelper::stripLogicalOperatorPrefix($user->getPagePermsClause(Permission::PAGE_SHOW)),
                $qb->quoteIdentifier('readable'),
            ))
            ->from('pages');
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return TreePage
     */
    private function page(array $row): array
    {
        return [
            'pid'                => $this->int($row['pid'] ?? 0),
            'title'              => is_string($row['title'] ?? null) ? $row['title'] : '',
            'translationOf'      => $this->int($row['sys_language_uid'] ?? 0) > 0 ? $this->int($row['l10n_parent'] ?? 0) : 0,
            'readable'           => (bool) ($row['readable'] ?? false),
            'hidden'             => (bool) ($row['hidden'] ?? false),
            'extendToSubpages'   => (bool) ($row['extendToSubpages'] ?? false),
            'hidesChildPages'    => (bool) ($row['php_tree_stop'] ?? false),
            'doktype'            => $this->int($row['doktype'] ?? 0),
            'translationSetting' => $this->int($row['l18n_cfg'] ?? 0),
        ];
    }

    private function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}

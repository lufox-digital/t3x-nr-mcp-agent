<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Domain\Repository;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * What the site-wide checks (PageChecks) read about the content elements of
 * pages. Rights are not asked here: the caller keeps what lies on a page
 * version the user may edit (EditablePageRepository).
 */
readonly class PageContentRepository
{
    /** The content type of EXT:form's plugin. */
    public const FORM_TYPE = 'form_formframework';

    public function __construct(
        private ConnectionPool $connectionPool,
    ) {}

    /**
     * When a content element of each page and language was last changed, live
     * and in the given workspace. Hidden and deleted elements count: hiding
     * or deleting one is a change of the page's content, and DataHandler
     * writes its time to the element's own row.
     *
     * @return array<int, array<int, int>> page uid => language id (-1: all languages) => timestamp
     */
    public function findLastChanges(int $workspace): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('tt_content');
        $qb->getRestrictions()->removeAll();
        $result = $qb
            ->select('pid', 'sys_language_uid')
            ->addSelectLiteral($qb->expr()->max('tstamp', 'changed'))
            ->from('tt_content')
            ->where($qb->expr()->in('t3ver_wsid', $qb->createNamedParameter($this->workspaces($workspace), Connection::PARAM_INT_ARRAY)))
            ->groupBy('pid', 'sys_language_uid')
            ->executeQuery();

        $changes = [];
        foreach ($result->iterateAssociative() as $row) {
            $changes[$this->int($row['pid'] ?? 0)][$this->int($row['sys_language_uid'] ?? 0)] = $this->int($row['changed'] ?? 0);
        }

        return $changes;
    }

    /**
     * The same for the elements of the default language that have no visible
     * translation into the language: those a language with a fallback to the
     * default language shows in place of one.
     *
     * @return array<int, int> page uid => timestamp
     */
    public function findLastUntranslatedChanges(int $language, int $workspace): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('tt_content');
        $qb->getRestrictions()->removeAll();
        // A workspace version is translated where its live element is.
        $live   = sprintf('CASE WHEN %1$s > 0 THEN %1$s ELSE %2$s END', $qb->quoteIdentifier('element.t3ver_oid'), $qb->quoteIdentifier('element.uid'));
        $result = $qb
            ->select('element.pid')
            ->addSelectLiteral($qb->expr()->max('element.tstamp', 'changed'))
            ->from('tt_content', 'element')
            ->leftJoin('element', 'tt_content', 'translation', (string) $qb->expr()->and(
                $qb->quoteIdentifier('translation.l18n_parent') . ' = ' . $live,
                $qb->expr()->eq('translation.sys_language_uid', $qb->createNamedParameter($language, Connection::PARAM_INT)),
                // A translation drafted in another workspace is not shown here.
                $qb->expr()->in('translation.t3ver_wsid', $qb->createNamedParameter($this->workspaces($workspace), Connection::PARAM_INT_ARRAY)),
                $qb->expr()->eq('translation.deleted', $qb->createNamedParameter(0, Connection::PARAM_INT)),
                $qb->expr()->eq('translation.hidden', $qb->createNamedParameter(0, Connection::PARAM_INT)),
            ))
            ->where(
                $qb->expr()->eq('element.sys_language_uid', $qb->createNamedParameter(0, Connection::PARAM_INT)),
                $qb->expr()->in('element.t3ver_wsid', $qb->createNamedParameter($this->workspaces($workspace), Connection::PARAM_INT_ARRAY)),
                $qb->expr()->isNull('translation.uid'),
            )
            ->groupBy('element.pid')
            ->executeQuery();

        $changes = [];
        foreach ($result->iterateAssociative() as $row) {
            $changes[$this->int($row['pid'] ?? 0)] = $this->int($row['changed'] ?? 0);
        }

        return $changes;
    }

    /**
     * The live form elements that are not hidden, by page, language and
     * position. Publishing times are not considered, as for pages.
     * "original" is the element a translation was made from, 0 for none;
     * "originalGone" says that it is hidden or deleted.
     *
     * @return list<array{uid: int, page: int, language: int, header: string, settings: string, locked: bool, original: int, originalGone: bool}>
     */
    public function findFormElements(): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('tt_content');
        $qb->getRestrictions()->removeAll();
        $rows = $qb
            ->select('element.uid', 'element.pid', 'element.sys_language_uid', 'element.l18n_parent', 'element.header', 'element.pi_flexform', 'element.editlock', 'original.uid AS visible_original')
            ->from('tt_content', 'element')
            ->leftJoin('element', 'tt_content', 'original', (string) $qb->expr()->and(
                $qb->expr()->eq('original.uid', $qb->quoteIdentifier('element.l18n_parent')),
                $qb->expr()->eq('original.deleted', $qb->createNamedParameter(0, Connection::PARAM_INT)),
                $qb->expr()->eq('original.hidden', $qb->createNamedParameter(0, Connection::PARAM_INT)),
            ))
            ->where(
                $qb->expr()->eq('element.CType', $qb->createNamedParameter(self::FORM_TYPE)),
                $qb->expr()->eq('element.deleted', $qb->createNamedParameter(0, Connection::PARAM_INT)),
                $qb->expr()->eq('element.hidden', $qb->createNamedParameter(0, Connection::PARAM_INT)),
                $qb->expr()->eq('element.t3ver_wsid', $qb->createNamedParameter(0, Connection::PARAM_INT)),
            )
            ->orderBy('element.pid')
            ->addOrderBy('element.sys_language_uid')
            ->addOrderBy('element.sorting')
            ->addOrderBy('element.uid')
            ->executeQuery()
            ->fetchAllAssociative();

        return array_map(fn (array $row): array => [
            'uid'          => $this->int($row['uid'] ?? 0),
            'page'         => $this->int($row['pid'] ?? 0),
            'language'     => $this->int($row['sys_language_uid'] ?? 0),
            'header'       => is_string($row['header'] ?? null) ? $row['header'] : '',
            'settings'     => is_string($row['pi_flexform'] ?? null) ? $row['pi_flexform'] : '',
            'locked'       => (bool) ($row['editlock'] ?? false),
            'original'     => $this->int($row['l18n_parent'] ?? 0),
            'originalGone' => $this->int($row['l18n_parent'] ?? 0) > 0 && $row['visible_original'] === null,
        ], $rows);
    }

    /**
     * @return list<int> the live workspace and the given one
     */
    private function workspaces(int $workspace): array
    {
        return $workspace === 0 ? [0] : [0, $workspace];
    }

    private function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}

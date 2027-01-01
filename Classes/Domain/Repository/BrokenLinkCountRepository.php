<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Domain\Repository;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\HiddenRestriction;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Linkvalidator\QueryRestrictions\EditableRestriction;

/**
 * The broken links EXT:linkvalidator has stored, counted per page. Reads the
 * table as its module does (BrokenLinkRepository::getAllBrokenLinksForPages()
 * of the core extension, 13.4 and 14.3): the page a record lies on must exist
 * and be within its publishing time, hidden or not, and for an editor
 * linkvalidator's own EditableRestriction decides on table, field, content
 * type, language and page rights.
 *
 * Only to be called where EXT:linkvalidator is installed.
 */
readonly class BrokenLinkCountRepository
{
    private const TABLE = 'tx_linkvalidator_link';

    private const RECORD_TABLE = self::TABLE . '.table_name';

    public function __construct(
        private ConnectionPool $connectionPool,
    ) {}

    /**
     * One entry per table, field and page with the number of broken links and
     * the time the oldest of them was checked. The page of a link in a page
     * property is that page itself, a translation included; of any other
     * link the page its record lies on.
     *
     * @param list<string>                     $linkTypes
     * @param array<string, list<string>>|null $editableFields the fields linkvalidator searches, of which the user sees those they may edit; null for no restriction (admins)
     *
     * @return list<array{table: string, field: string, page: int, count: int, checked: int}>
     */
    public function countByPage(array $linkTypes, ?array $editableFields): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeByType(HiddenRestriction::class);
        if ($editableFields !== null) {
            $qb->getRestrictions()->add(GeneralUtility::makeInstance(EditableRestriction::class, $editableFields, $qb));
        }

        $page = sprintf(
            'CASE WHEN %s = %s THEN %s ELSE %s END',
            $qb->quoteIdentifier(self::RECORD_TABLE),
            $qb->quote('pages'),
            $qb->quoteIdentifier(self::TABLE . '.record_uid'),
            $qb->quoteIdentifier(self::TABLE . '.record_pid'),
        );
        $rows = $qb
            ->select(self::RECORD_TABLE, self::TABLE . '.field')
            ->addSelectLiteral(
                $page . ' AS ' . $qb->quoteIdentifier('page_uid'),
                $qb->expr()->count(self::TABLE . '.uid', 'amount'),
                $qb->expr()->min(self::TABLE . '.last_check', 'checked'),
            )
            ->from(self::TABLE)
            ->join(self::TABLE, 'pages', 'pages', $qb->expr()->eq(self::TABLE . '.record_pid', $qb->quoteIdentifier('pages.uid')))
            ->where($qb->expr()->in(self::TABLE . '.link_type', $qb->createNamedParameter($linkTypes, Connection::PARAM_STR_ARRAY)))
            ->groupBy(self::RECORD_TABLE, self::TABLE . '.field', 'page_uid')
            ->executeQuery()
            ->fetchAllAssociative();

        return array_map(fn (array $row): array => [
            'table'   => is_string($row['table_name'] ?? null) ? $row['table_name'] : '',
            'field'   => is_string($row['field'] ?? null) ? $row['field'] : '',
            'page'    => $this->int($row['page_uid'] ?? 0),
            'count'   => $this->int($row['amount'] ?? 0),
            'checked' => $this->int($row['checked'] ?? 0),
        ], $rows);
    }

    private function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}

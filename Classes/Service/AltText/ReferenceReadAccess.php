<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service\AltText;

use Netresearch\NrMcpAgent\Service\ChangeList\ChangePresenter;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

/**
 * Whether a user may see the record an image is used in (ADR-027). Reading
 * only: what may be written there is ReferenceWriteAccess's.
 */
class ReferenceReadAccess
{
    private const TABLE = 'sys_file_reference';

    public function __construct(
        private readonly ChangePresenter $records,
    ) {}

    /** False only for a record without the right. A deleted record, or a deleted use of the image, is not one. */
    public function mayRead(BackendUserAuthentication $user, int $referenceUid): bool
    {
        $reference = BackendUtility::getRecord(self::TABLE, $referenceUid);
        $table     = $reference['tablenames'] ?? null;
        $uid       = $reference['uid_foreign'] ?? null;
        $record    = is_string($table) && $table !== '' && is_numeric($uid) ? BackendUtility::getRecord($table, (int) $uid) : null;

        return !is_string($table) || !is_array($record) || $this->records->mayRead($user, $table, $record);
    }
}

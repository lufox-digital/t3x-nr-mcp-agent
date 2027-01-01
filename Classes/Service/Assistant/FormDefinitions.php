<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service\Assistant;

use Throwable;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\MathUtility;
use TYPO3\CMS\Core\Utility\PathUtility;

/**
 * Whether the form a form element names is there. It looks at the record or
 * the file the name stands for; it loads no form, and EXT:form's own listing
 * is not used, because that creates a missing storage folder and reads every
 * form file.
 */
readonly class FormDefinitions
{
    /** The table of forms kept in the database, TYPO3 14 only. */
    private const TABLE = 'form_definition';

    /** How the name of every form file ends. */
    private const EXTENSION = '.form.yaml';

    public function __construct(
        private StorageRepository $storages,
        private TcaSchemaFactory $schemas,
    ) {}

    /**
     * True only when the form is known to be gone: the record, the file in
     * the extension or the file in the storage does not exist. A name of
     * another kind, and a storage that cannot be asked, prove nothing.
     *
     * An editor can store any name, so only names of form files are looked up,
     * as EXT:form loads no other: the answer must not tell whether some other
     * file exists. For the same reason the storage 0, which is the public
     * folder itself, is not asked.
     *
     * @param string $identifier the form element's `settings.persistenceIdentifier`, not empty
     */
    public function isMissing(string $identifier): bool
    {
        if (MathUtility::canBeInterpretedAsInteger($identifier)) {
            return $this->schemas->has(self::TABLE) && BackendUtility::getRecord(self::TABLE, (int) $identifier, 'uid') === null;
        }

        if (!str_ends_with($identifier, self::EXTENSION)) {
            return false;
        }

        if (PathUtility::isExtensionPath($identifier)) {
            $file = GeneralUtility::getFileAbsFileName($identifier);

            return $file === '' || !is_file($file);
        }

        return preg_match('#^([1-9]\d*):(/.+)$#', $identifier, $parts) === 1 && $this->isMissingInStorage((int) $parts[1], $parts[2]);
    }

    /**
     * The storage is asked without the user's file permissions: whether the
     * visitor gets a form does not depend on the editor who looks.
     */
    private function isMissingInStorage(int $storageUid, string $path): bool
    {
        try {
            $storage = $this->storages->findByUid($storageUid);
        } catch (Throwable) {
            // Its driver is not available, for example: nobody can say what it holds.
            return false;
        }

        if (!$storage instanceof ResourceStorage) {
            return true;
        }

        if (!$storage->isOnline()) {
            return false;
        }

        $evaluatePermissions = $storage->getEvaluatePermissions();
        $storage->setEvaluatePermissions(false);
        try {
            return !$storage->hasFile($path);
        } catch (Throwable) {
            return false;
        } finally {
            $storage->setEvaluatePermissions($evaluatePermissions);
        }
    }
}

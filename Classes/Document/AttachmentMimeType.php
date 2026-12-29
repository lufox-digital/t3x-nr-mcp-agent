<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Document;

use finfo;
use TYPO3\CMS\Core\Resource\File;

/**
 * The MIME type an attached file is read as.
 *
 * TYPO3 refines the type it detects by the file name: it stores notes.md as
 * text/markdown and photo.jfif as image/pjpeg. The upload checks what the
 * content is, and so do the extractors and the AI providers. Where nobody
 * reads the stored type, the content decides.
 */
final readonly class AttachmentMimeType
{
    /**
     * @param list<string> $accepted
     *
     * @return string|null null if the file is of none of the accepted types
     */
    public static function of(File $file, array $accepted): ?string
    {
        $stored = $file->getMimeType();
        if (in_array($stored, $accepted, true)) {
            return $stored;
        }

        $path     = $file->getForLocalProcessing(false);
        $detected = is_file($path) ? (new finfo(FILEINFO_MIME_TYPE))->file($path) : false;

        return is_string($detected) && in_array($detected, $accepted, true) ? $detected : null;
    }
}

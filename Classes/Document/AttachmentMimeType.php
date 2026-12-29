<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Document;

use finfo;
use Throwable;
use TYPO3\CMS\Core\Resource\File;

/**
 * The MIME type an attached file is read as.
 *
 * TYPO3 refines the type it detects by the file name: it stores notes.md as
 * text/markdown and photo.jfif as image/pjpeg. The upload checks what the
 * content is, and so do the extractors and the AI providers. Where nobody
 * reads the stored type, the content decides.
 *
 * A .txt file is plain text whatever format PHP recognises in it, such as
 * text/csv for lines with commas: the file list offers it by its extension.
 */
final readonly class AttachmentMimeType
{
    private const PLAIN_TEXT = 'text/plain';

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

        try {
            $path = $file->getForLocalProcessing(false);
        } catch (Throwable) {
            // The storage does not hand the file out, so nobody can read it.
            return null;
        }

        if (!is_file($path)) {
            return null;
        }

        $detected = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        if (is_string($detected) && in_array($detected, $accepted, true)) {
            return $detected;
        }

        $isText = strtolower($file->getExtension()) === 'txt'
            && (new finfo(FILEINFO_MIME_ENCODING))->file($path) !== 'binary';

        return $isText && in_array(self::PLAIN_TEXT, $accepted, true) ? self::PLAIN_TEXT : null;
    }
}

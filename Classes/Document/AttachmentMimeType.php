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
 * What an attached file is read as.
 *
 * TYPO3 refines the type it detects by the file name: it stores notes.md as
 * text/markdown and photo.jfif as image/pjpeg. The upload checks what the
 * content is, and so do the extractors and the AI providers. Where nobody
 * reads the stored type, the content decides.
 */
final readonly class AttachmentMimeType
{
    private const IMAGE_PREFIX = 'image/';

    private const PLAIN_TEXT = 'text/plain';

    private const SVG = 'image/svg+xml';

    /**
     * A .txt file is plain text also when PHP recognises a format in it, such
     * as text/csv for lines with commas: the file list offers it by its
     * extension.
     *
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

        $detected = self::detect($file, FILEINFO_MIME_TYPE);
        if ($detected === null || in_array($detected, $accepted, true)) {
            return $detected;
        }

        $isText = strtolower($file->getExtension()) === 'txt'
            && self::detect($file, FILEINFO_MIME_ENCODING) !== 'binary';

        return $isText && in_array(self::PLAIN_TEXT, $accepted, true) ? self::PLAIN_TEXT : null;
    }

    /**
     * The image type of a file, or null if it is no image. The stored type, the
     * name and the content each count, because one alone misses some: an SVG that
     * starts with a comment can read as text/plain, and a remote storage can
     * report a photo as binary data.
     */
    public static function image(File $file): ?string
    {
        $stored = $file->getMimeType();
        if (str_starts_with($stored, self::IMAGE_PREFIX)) {
            return $stored;
        }

        if (strtolower($file->getExtension()) === 'svg') {
            return self::SVG;
        }

        $detected = self::detect($file, FILEINFO_MIME_TYPE) ?? '';

        return str_starts_with($detected, self::IMAGE_PREFIX) ? $detected : null;
    }

    /**
     * @return string|null null if the storage does not hand the file out
     */
    private static function detect(File $file, int $flags): ?string
    {
        try {
            $path = $file->getForLocalProcessing(false);
        } catch (Throwable) {
            return null;
        }

        $detected = is_file($path) ? (new finfo($flags))->file($path) : false;

        return is_string($detected) ? $detected : null;
    }
}

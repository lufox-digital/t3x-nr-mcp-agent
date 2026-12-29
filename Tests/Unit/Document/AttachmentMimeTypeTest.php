<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Unit\Document;

use Netresearch\NrMcpAgent\Document\AttachmentMimeType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Resource\File;

#[CoversClass(AttachmentMimeType::class)]
final class AttachmentMimeTypeTest extends TestCase
{
    private const TEXT = __DIR__ . '/../../Fixtures/Documents/sample.txt';

    #[Test]
    public function anAcceptedStoredTypeIsTakenWithoutReadingTheFile(): void
    {
        $file = $this->createMock(File::class);
        $file->method('getMimeType')->willReturn('application/pdf');
        $file->expects(self::never())->method('getForLocalProcessing');

        self::assertSame('application/pdf', AttachmentMimeType::of($file, ['text/plain', 'application/pdf']));
    }

    #[Test]
    public function theContentDecidesWhereNobodyReadsTheStoredType(): void
    {
        self::assertSame('text/plain', AttachmentMimeType::of($this->stored('text/markdown', self::TEXT), ['text/plain']));
    }

    #[Test]
    public function aFileOfNoAcceptedTypeHasNone(): void
    {
        self::assertNull(AttachmentMimeType::of($this->stored('text/markdown', self::TEXT), ['image/png']));
    }

    /** A record whose file is gone. */
    #[Test]
    public function aMissingFileHasNone(): void
    {
        self::assertNull(AttachmentMimeType::of($this->stored('text/markdown', self::TEXT . '.gone'), ['text/plain']));
    }

    private function stored(string $mimeType, string $path): File
    {
        $file = $this->createMock(File::class);
        $file->method('getMimeType')->willReturn($mimeType);
        $file->method('getForLocalProcessing')->with(false)->willReturn($path);

        return $file;
    }
}

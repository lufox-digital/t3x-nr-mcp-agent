<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Unit\Document;

use Netresearch\NrMcpAgent\Document\AttachmentMimeType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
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

    /** PHP names the format inside a text file, here lines with commas. */
    #[Test]
    #[DataProvider('contentsOfATextFile')]
    public function aTxtFileIsPlainTextWhateverFormatItsContentHas(string $extension, string $content, ?string $expected): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'nr_test_');
        file_put_contents($path, $content);
        try {
            self::assertSame($expected, AttachmentMimeType::of($this->stored('text/csv', $path, $extension), ['text/plain']));
        } finally {
            unlink($path);
        }
    }

    /**
     * @return iterable<string, array{string, string, string|null}>
     */
    public static function contentsOfATextFile(): iterable
    {
        yield 'comma-separated' => ['txt', "a,b,c\n1,2,3\n4,5,6\n", 'text/plain'];
        yield 'an upper-case extension' => ['TXT', "a,b,c\n1,2,3\n4,5,6\n", 'text/plain'];
        yield 'JSON' => ['txt', '{"a": [1, 2, 3]}', 'text/plain'];
        yield 'another extension' => ['csv', "a,b,c\n1,2,3\n4,5,6\n", null];
        yield 'binary data' => ['txt', "\x7fELF\x02\x01\x01\x00\x00\x00\x00\x00\x00\x00\x00\x00", null];
    }

    #[Test]
    public function aTxtFileHasNoTypeWhereNobodyReadsPlainText(): void
    {
        self::assertNull(AttachmentMimeType::of($this->stored('text/csv', self::TEXT, 'txt'), ['image/png']));
    }

    /** A remote storage that does not answer. */
    #[Test]
    public function aFileTheStorageDoesNotHandOutHasNone(): void
    {
        $file = $this->createMock(File::class);
        $file->method('getMimeType')->willReturn('text/markdown');
        $file->method('getForLocalProcessing')->willThrowException(new RuntimeException('No connection'));

        self::assertNull(AttachmentMimeType::of($file, ['text/plain']));
    }

    #[Test]
    #[DataProvider('imageSources')]
    public function theStoredTypeTheNameAndTheContentEachMakeAnImage(string $mimeType, string $extension, string $path, ?string $expected): void
    {
        self::assertSame($expected, AttachmentMimeType::image($this->stored($mimeType, $path, $extension)));
    }

    /**
     * @return iterable<string, array{string, string, string, string|null}>
     */
    public static function imageSources(): iterable
    {
        yield 'the stored type' => ['image/webp', 'bin', self::TEXT, 'image/webp'];
        yield 'the name' => ['text/plain', 'svg', self::TEXT, 'image/svg+xml'];
        yield 'an upper-case name' => ['text/plain', 'SVG', self::TEXT, 'image/svg+xml'];
        yield 'the content' => ['application/octet-stream', 'bin', __DIR__ . '/../../../Documentation/Images/ToolbarButton.png', 'image/png'];
        yield 'none of them' => ['text/plain', 'txt', self::TEXT, null];
        yield 'a missing file' => ['text/plain', 'txt', self::TEXT . '.gone', null];
    }

    /** A record whose file is gone. */
    #[Test]
    public function aMissingFileHasNone(): void
    {
        self::assertNull(AttachmentMimeType::of($this->stored('text/markdown', self::TEXT . '.gone'), ['text/plain']));
    }

    private function stored(string $mimeType, string $path, string $extension = 'md'): File
    {
        $file = $this->createMock(File::class);
        $file->method('getMimeType')->willReturn($mimeType);
        $file->method('getExtension')->willReturn($extension);
        $file->method('getForLocalProcessing')->with(false)->willReturn($path);

        return $file;
    }
}

<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Unit\Controller;

use InvalidArgumentException;
use Netresearch\NrMcpAgent\Configuration\ExtensionConfiguration;
use Netresearch\NrMcpAgent\Controller\ChatApiController;
use Netresearch\NrMcpAgent\Document\DocumentExtractorInterface;
use Netresearch\NrMcpAgent\Document\DocumentExtractorRegistry;
use Netresearch\NrMcpAgent\Document\UploadMimeTypeMap;
use Netresearch\NrMcpAgent\Domain\Repository\ConversationRepository;
use Netresearch\NrMcpAgent\Service\ChatApprovalInterface;
use Netresearch\NrMcpAgent\Service\ChatCapabilitiesInterface;
use Netresearch\NrMcpAgent\Service\ChatProcessorInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use stdClass;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Resource\Exception\FileDoesNotExistException;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\StorageRepository;

class ChatApiControllerFileInfoTest extends TestCase
{
    private ChatApiController $subject;

    private ResourceFactory $resourceFactory;

    private ChatCapabilitiesInterface&MockObject $chatService;

    /** @var list<string> */
    private array $supportedFormats = [];

    protected function setUp(): void
    {
        parent::setUp();
        $config = $this->createMock(ExtensionConfiguration::class);
        $config->method('getAllowedGroupIds')->willReturn([]);

        $this->chatService = $this->createMock(ChatCapabilitiesInterface::class);
        $this->chatService->method('getProviderCapabilities')->willReturnCallback(fn (): array => [
            'visionSupported'  => $this->supportedFormats !== [],
            'maxFileSize'      => 0,
            'supportedFormats' => $this->supportedFormats,
        ]);

        $this->resourceFactory = $this->createMock(ResourceFactory::class);

        $extractor = $this->createMock(DocumentExtractorInterface::class);
        $extractor->method('isAvailable')->willReturn(true);
        $extractor->method('getSupportedMimeTypes')->willReturn(['application/pdf', 'image/jpeg']);
        $extractor->method('getSupportedFileExtensions')->willReturn(['pdf', 'jpg']);

        $this->subject = new ChatApiController(
            $this->createMock(ConversationRepository::class),
            $this->createMock(ChatProcessorInterface::class),
            $config,
            $this->chatService,
            $this->createMock(ChatApprovalInterface::class),
            $this->resourceFactory,
            $this->createMock(StorageRepository::class),
            new DocumentExtractorRegistry([$extractor]),
            new UploadMimeTypeMap(),
            $this->createMock(UriBuilder::class),
        );

        $GLOBALS['BE_USER']       = new stdClass();
        $GLOBALS['BE_USER']->user = ['uid' => 1, 'usergroup' => ''];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['BE_USER']);
        parent::tearDown();
    }

    private function makeRequest(array $params = []): ServerRequestInterface
    {
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn($params);

        return $request;
    }

    #[Test]
    public function fileInfoReturnsMissingFileUidAs400(): void
    {
        $response = $this->subject->fileInfo($this->makeRequest([]));
        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function fileInfoReturnsInvalidFileUidAs400(): void
    {
        $response = $this->subject->fileInfo($this->makeRequest(['fileUid' => 'abc']));
        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function fileInfoReturnsNotFoundWhenResourceFactoryThrows(): void
    {
        $this->resourceFactory
            ->method('getFileObject')
            ->willThrowException(new InvalidArgumentException());

        $response = $this->subject->fileInfo($this->makeRequest(['fileUid' => '99']));
        self::assertSame(404, $response->getStatusCode());
    }

    #[Test]
    public function fileInfoReturnsNotFoundWhenFileDoesNotExist(): void
    {
        $this->resourceFactory
            ->method('getFileObject')
            ->willThrowException(new FileDoesNotExistException());

        $response = $this->subject->fileInfo($this->makeRequest(['fileUid' => '99']));
        self::assertSame(404, $response->getStatusCode());
    }

    #[Test]
    public function fileInfoReturnsForbiddenWhenNoReadPermission(): void
    {
        $file = $this->createMock(File::class);
        $file->method('checkActionPermission')->with('read')->willReturn(false);

        $this->resourceFactory->method('getFileObject')->willReturn($file);

        $response = $this->subject->fileInfo($this->makeRequest(['fileUid' => '42']));
        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function fileInfoReturnsUnsupportedTypeAs422(): void
    {
        $file = $this->createMock(File::class);
        $file->method('checkActionPermission')->with('read')->willReturn(true);
        $file->method('getExtension')->willReturn('exe');

        $this->resourceFactory->method('getFileObject')->willReturn($file);

        $response = $this->subject->fileInfo($this->makeRequest(['fileUid' => '42']));
        self::assertSame(422, $response->getStatusCode());
    }

    #[Test]
    public function fileInfoReturnsFileMetadataOnSuccess(): void
    {
        $file = $this->createMock(File::class);
        $file->method('checkActionPermission')->with('read')->willReturn(true);
        $file->method('getExtension')->willReturn('pdf');
        $file->method('getUid')->willReturn(42);
        $file->method('getName')->willReturn('report.pdf');
        $file->method('getMimeType')->willReturn('application/pdf');
        $file->method('getSize')->willReturn(102400);

        $this->resourceFactory->method('getFileObject')->willReturn($file);

        $response = $this->subject->fileInfo($this->makeRequest(['fileUid' => '42']));
        self::assertSame(200, $response->getStatusCode());

        $body = json_decode((string) $response->getBody(), true);
        self::assertSame(42, $body['fileUid']);
        self::assertSame('report.pdf', $body['name']);
        self::assertSame('application/pdf', $body['mimeType']);
        self::assertSame(102400, $body['size']);
    }

    /** The file list offers the formats of the provider, so each of them is accepted. */
    #[Test]
    public function fileInfoAcceptsAnImageFormatOfTheProvider(): void
    {
        $this->supportedFormats = ['png', 'webp'];
        $this->resourceFactory->method('getFileObject')->willReturn($this->imageFile('webp', 'image/webp', 1024));

        $response = $this->subject->fileInfo($this->makeRequest(['fileUid' => '42']));
        self::assertSame(200, $response->getStatusCode());

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertSame('image/webp', $body['mimeType']);
    }

    /**
     * The privacy notice shows for a type that starts with image/, so the
     * response names the type the file is read as and not the stored one.
     */
    #[Test]
    public function fileInfoNamesTheTypeTheFileIsReadAs(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'nr_test_');
        // The smallest PNG, a transparent pixel.
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true));
        $file = $this->createMock(File::class);
        $file->method('checkActionPermission')->with('read')->willReturn(true);
        $file->method('getMimeType')->willReturn('application/octet-stream');
        $file->method('getForLocalProcessing')->with(false)->willReturn($path);
        $this->supportedFormats = ['png'];
        $this->resourceFactory->method('getFileObject')->willReturn($file);

        try {
            $body = json_decode((string) $this->subject->fileInfo($this->makeRequest(['fileUid' => '42']))->getBody(), true);
        } finally {
            unlink($path);
        }

        self::assertIsArray($body);
        self::assertSame('image/png', $body['mimeType'] ?? $body);
    }

    /** Without a provider that sees images the list holds none, and a forged request gets none in. */
    #[Test]
    public function fileInfoRefusesAnImageThatTheProviderDoesNotTake(): void
    {
        $this->resourceFactory->method('getFileObject')->willReturn($this->imageFile('webp', 'image/webp', 1024));

        $response = $this->subject->fileInfo($this->makeRequest(['fileUid' => '42']));
        self::assertSame(422, $response->getStatusCode());
    }

    /** The manual states one limit for every file, and the upload applies the same one. */
    #[Test]
    #[DataProvider('fileSizes')]
    public function fileInfoAppliesTheSizeLimitOfTheUpload(int $size, int $expectedStatus): void
    {
        $this->supportedFormats = ['webp'];
        $this->resourceFactory->method('getFileObject')->willReturn($this->imageFile('webp', 'image/webp', $size));

        $response = $this->subject->fileInfo($this->makeRequest(['fileUid' => '42']));
        self::assertSame($expectedStatus, $response->getStatusCode());
        if ($expectedStatus === 400) {
            self::assertStringContainsString('File too large (max 20 MB)', (string) $response->getBody());
        }
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function fileSizes(): iterable
    {
        yield 'exactly 20 MB' => [20 * 1024 * 1024, 200];
        yield 'one byte more' => [20 * 1024 * 1024 + 1, 400];
    }

    private function imageFile(string $extension, string $mimeType, int $size): File
    {
        $file = $this->createMock(File::class);
        $file->method('checkActionPermission')->with('read')->willReturn(true);
        $file->method('getExtension')->willReturn($extension);
        $file->method('getMimeType')->willReturn($mimeType);
        $file->method('getSize')->willReturn($size);

        return $file;
    }

    /** The notice beside the image depends on this field, as after an upload. */
    #[Test]
    #[DataProvider('imageWithheldValues')]
    public function fileInfoSaysWhetherThePrivacySettingKeepsTheImageBack(bool $withheld): void
    {
        $file = $this->createMock(File::class);
        $file->method('checkActionPermission')->with('read')->willReturn(true);
        $file->method('getExtension')->willReturn('jpg');
        $file->method('getMimeType')->willReturn('image/jpeg');

        $this->resourceFactory->method('getFileObject')->willReturn($file);
        $this->chatService->expects(self::once())->method('withholdsImage')->with($file)->willReturn($withheld);

        $body = json_decode((string) $this->subject->fileInfo($this->makeRequest(['fileUid' => '42']))->getBody(), true);
        self::assertIsArray($body);
        self::assertSame($withheld, $body['imageWithheld']);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function imageWithheldValues(): iterable
    {
        yield 'sent to the provider' => [false];
        yield 'kept back' => [true];
    }
}

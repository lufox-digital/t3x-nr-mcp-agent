<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Functional\Controller;

use Netresearch\NrMcpAgent\Configuration\ExtensionConfiguration;
use Netresearch\NrMcpAgent\Controller\ChatApiController;
use Netresearch\NrMcpAgent\Document\DocumentExtractorRegistry;
use Netresearch\NrMcpAgent\Document\UploadMimeTypeMap;
use Netresearch\NrMcpAgent\Domain\Repository\ConversationRepository;
use Netresearch\NrMcpAgent\Service\ChatApprovalInterface;
use Netresearch\NrMcpAgent\Service\ChatCapabilitiesInterface;
use Netresearch\NrMcpAgent\Service\ChatProcessorInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\UploadedFile;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * An upload into a real TYPO3 storage, which has rules of its own about file
 * names.
 */
final class ChatFileUploadTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['filelist'];

    protected array $testExtensionsToLoad = [
        'netresearch/nr-vault',
        'netresearch/nr-llm',
        'netresearch/nr-mcp-agent',
    ];

    /**
     * TYPO3 stores no file whose name says something else than its content.
     * That is the user's to correct, so it is an answer and no server error.
     */
    #[Test]
    #[DataProvider('fileNames')]
    public function anUploadedJpegIsStoredOnlyUnderAFittingName(string $name, int $expectedStatus): void
    {
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/be_users.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/chat_attachment_image_analysis.csv');
        $this->setUpBackendUser(1);

        $path = $this->instancePath . '/typo3temp/upload.tmp';
        imagejpeg(imagecreatetruecolor(8, 8), $path);
        $upload = new UploadedFile($path, (int) filesize($path), UPLOAD_ERR_OK, $name);

        $response = $this->controller()->fileUpload((new ServerRequest())->withUploadedFiles(['file' => $upload]));

        self::assertSame($expectedStatus, $response->getStatusCode(), (string) $response->getBody());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function fileNames(): iterable
    {
        yield 'a fitting extension' => ['photo.jpg', 200];
        yield 'the extension of another image format' => ['photo.png', 422];
        yield 'an extension that TYPO3 never stores' => ['photo.php', 422];
    }

    private function controller(): ChatApiController
    {
        $config = $this->createStub(ExtensionConfiguration::class);
        $config->method('getAllowedGroupIds')->willReturn([]);
        $capabilities = $this->createStub(ChatCapabilitiesInterface::class);
        $capabilities->method('getProviderCapabilities')->willReturn([
            'visionSupported'  => true,
            'maxFileSize'      => 0,
            'supportedFormats' => ['jpg'],
        ]);

        return new ChatApiController(
            $this->get(ConversationRepository::class),
            $this->createStub(ChatProcessorInterface::class),
            $config,
            $capabilities,
            $this->get(ChatApprovalInterface::class),
            $this->get(ResourceFactory::class),
            $this->get(StorageRepository::class),
            new DocumentExtractorRegistry([]),
            new UploadMimeTypeMap(),
            $this->get(UriBuilder::class),
        );
    }
}

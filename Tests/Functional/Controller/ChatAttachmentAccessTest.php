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
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * A request names a file by its uid, so an editor can name any file. This
 * editor has a file mount on fileadmin/news/ and none on fileadmin/team/.
 *
 * File 1 is fileadmin/team/flyer.pdf, file 2 fileadmin/news/flyer.pdf.
 */
final class ChatAttachmentAccessTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['filelist'];

    protected array $testExtensionsToLoad = [
        'netresearch/nr-vault',
        'netresearch/nr-llm',
        'netresearch/nr-mcp-agent',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['fileadmin/team/flyer.pdf', 'fileadmin/news/flyer.pdf'] as $path) {
            $target = $this->instancePath . '/' . $path;
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0o775, true);
            }

            copy(__DIR__ . '/../../Fixtures/Documents/sample.pdf', $target);
        }

        $this->importCSVDataSet(__DIR__ . '/../Fixtures/chat_attachment_image_analysis.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/chat_attachment_access.csv');
        $this->setUpBackendUser(21);
        // Core applies the file mounts to a storage in a backend request only.
        $GLOBALS['TYPO3_REQUEST'] = (new ServerRequest('/typo3/'))->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TYPO3_REQUEST']);
        parent::tearDown();
    }

    #[Test]
    #[DataProvider('files')]
    public function onlyAFileInsideTheEditorsMountsIsAttached(int $fileUid, int $statusOfInfo, int $statusOfSend): void
    {
        $info = $this->controller(0)->fileInfo((new ServerRequest())->withQueryParams(['fileUid' => (string) $fileUid]));
        self::assertSame($statusOfInfo, $info->getStatusCode(), (string) $info->getBody());

        $body = (new StreamFactory())->createStream((string) json_encode(['conversationUid' => 21, 'content' => 'Summarise this.', 'fileUid' => $fileUid]));
        $send = $this->controller($statusOfSend === 202 ? 1 : 0)->sendMessage((new ServerRequest('/', 'POST'))->withBody($body));
        self::assertSame($statusOfSend, $send->getStatusCode(), (string) $send->getBody());

        $stored = $this->get(ConversationRepository::class)->findByUid(21)?->getDecodedMessages();
        self::assertSame($statusOfSend === 202 ? [$fileUid] : [], array_column($stored ?? [], 'fileUid'));
    }

    /**
     * @return iterable<string, array{int, int, int}>
     */
    public static function files(): iterable
    {
        yield 'inside the mount' => [2, 200, 202];
        yield 'outside the mount' => [1, 403, 404];
    }

    private function controller(int $turns): ChatApiController
    {
        $config = $this->createStub(ExtensionConfiguration::class);
        $config->method('getAllowedGroupIds')->willReturn([]);
        $config->method('getMaxMessageLength')->willReturn(10000);
        $config->method('getMaxActiveConversationsPerUser')->willReturn(3);
        $capabilities = $this->createStub(ChatCapabilitiesInterface::class);
        $capabilities->method('getProviderCapabilities')->willReturn([
            'visionSupported'  => true,
            'maxFileSize'      => 0,
            'supportedFormats' => ['pdf'],
        ]);
        $processor = $this->createMock(ChatProcessorInterface::class);
        $processor->expects(self::exactly($turns))->method('dispatch');

        return new ChatApiController(
            $this->get(ConversationRepository::class),
            $processor,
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

<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Functional\Service;

use Netresearch\NrLlm\Domain\Model\CompletionResponse;
use Netresearch\NrLlm\Domain\Model\UsageStatistics;
use Netresearch\NrLlm\Domain\ValueObject\ToolCall;
use Netresearch\NrLlm\Service\Agent\Inbox\PendingCallView;
use Netresearch\NrLlm\Service\LlmServiceManager;
use Netresearch\NrLlm\Service\LlmServiceManagerInterface;
use Netresearch\NrMcpAgent\Controller\ChatApiController;
use Netresearch\NrMcpAgent\Domain\Model\Conversation;
use Netresearch\NrMcpAgent\Domain\Repository\ConversationRepository;
use Netresearch\NrMcpAgent\Enum\ConversationStatus;
use Netresearch\NrMcpAgent\Enum\MessageRole;
use Netresearch\NrMcpAgent\Service\ChatService;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * A turn of the chat through nr-llm's own runtime, tools and workspace, with a
 * scripted model: what the model proposes is stored, and the card links to its
 * preview or says why there is none (ADR-036, nr-llm ADR-327).
 */
final class ChatProposalPreviewTest extends FunctionalTestCase
{
    private const WORKSPACE = 1;

    protected array $coreExtensionsToLoad = ['filelist', 'workspaces'];

    protected array $testExtensionsToLoad = [
        'netresearch/nr-vault',
        'netresearch/nr-llm',
        'netresearch/nr-mcp-agent',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        if (!property_exists(PendingCallView::class, 'proposalAddress')) {
            self::markTestSkipped('The installed nr-llm has no preview of a proposal (nr-llm ADR-327).');
        }

        foreach (['be_users', 'tx_nrllm_configuration', 'tx_nrllm_model', 'tx_nrllm_task', 'chat_proposal_preview'] as $fixture) {
            $this->importCSVDataSet(__DIR__ . '/../Fixtures/' . $fixture . '.csv');
        }

        $this->get(ConnectionPool::class)->getConnectionForTable('tx_nrllm_model')->update('tx_nrllm_model', ['provider_uid' => 1], ['uid' => 1]);
        $sites = Environment::getConfigPath() . '/sites/main';
        if (!is_dir($sites)) {
            mkdir($sites, 0o775, true);
        }

        file_put_contents($sites . '/config.yaml', "rootPageId: 1\nbase: 'http://localhost/'\nlanguages:\n  -\n    title: English\n    enabled: true\n    languageId: 0\n    base: /\n    locale: en_US.UTF-8\n");
        $this->setUpBackendUser(1);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->create('default');
        $this->get(ExtensionConfiguration::class)->set('nr_mcp_agent', ['llmTaskUid' => 1]);
        $this->nameTheWorkspace(self::WORKSPACE);
    }

    #[Test]
    public function theCardLinksToTheStoredProposalAndTheApprovalPublishesIt(): void
    {
        $conversation = $this->turn([$this->change(30)]);

        self::assertSame(ConversationStatus::AwaitingApproval, $conversation->getStatus(), $conversation->getErrorMessage());
        $proposal = $this->card($conversation)['calls'][0]['proposal'];
        self::assertStringEndsWith('/second?tx_nrllm_proposal=' . $conversation->getApprovalRunUuid(), $proposal['address']);
        self::assertStringContainsString('Second', $proposal['linkText']);
        self::assertSame([], $proposal['notices']);
        self::assertSame(['Old 30', 'Proposed'], $this->headers());

        $chat = $this->get(ChatService::class);
        self::assertTrue($chat->recordDecision($conversation, true, $this->card($conversation)['turnDigest']));
        $chat->resumeConversation($conversation);

        self::assertSame(ConversationStatus::Idle, $conversation->getStatus(), $conversation->getErrorMessage());
        self::assertSame(['Proposed'], $this->headers());
    }

    #[Test]
    public function theCardSaysWhyThereIsNoPreview(): void
    {
        $proposal = $this->card($this->turn([$this->change(30), $this->change(33)]))['calls'][0]['proposal'];

        self::assertSame('', $proposal['address']);
        self::assertCount(1, $proposal['notices']);
        self::assertStringContainsString('several changes at once', $proposal['notices'][0]);
    }

    #[Test]
    public function withoutAWorkspaceForProposalsTheCardStaysAsItIs(): void
    {
        $this->nameTheWorkspace(0);

        self::assertSame(['address' => '', 'linkText' => '', 'notices' => []], $this->card($this->turn([$this->change(30)]))['calls'][0]['proposal']);
        self::assertSame(['Old 30'], $this->headers());
    }

    private function nameTheWorkspace(int $uid): void
    {
        $this->get(ExtensionConfiguration::class)->set('nr_llm', ['tools' => ['proposalWorkspace' => $uid]]);
    }

    private function change(int $element): ToolCall
    {
        return new ToolCall('call-' . $element, 'update_content_element', ['uid' => $element, 'fields' => ['header' => 'Proposed']]);
    }

    /**
     * One message of the user, answered by a model that calls the tools and says "Done." afterwards.
     *
     * @param list<ToolCall> $calls
     */
    private function turn(array $calls): Conversation
    {
        $answers = [new CompletionResponse('', 'scripted', UsageStatistics::fromTokens(1, 1), toolCalls: $calls)];
        $model   = $this->createStub(LlmServiceManagerInterface::class);
        $model->method('chatWithToolsForConfiguration')->willReturnCallback(
            static function () use (&$answers): CompletionResponse {
                return array_shift($answers) ?? new CompletionResponse('Done.', 'scripted', UsageStatistics::fromTokens(1, 1));
            },
        );
        $this->getContainer()->set(LlmServiceManager::class, $model);

        $conversation = new Conversation();
        $conversation->setBeUser(1);
        // As the controller hands the message over: the user works in live.
        $conversation->setWorkspace(0);
        $conversation->appendMessage(MessageRole::User, 'Change the heading');

        $repository = $this->get(ConversationRepository::class);
        $uid        = $repository->add($conversation);
        $stored     = $repository->findByUid($uid);
        self::assertInstanceOf(Conversation::class, $stored);
        $this->get(ChatService::class)->processConversation($stored);

        return $stored;
    }

    /**
     * The card as the browser gets it.
     *
     * @return array{turnDigest: string, calls: list<array{proposal: array{address: string, linkText: string, notices: list<string>}}>}
     */
    private function card(Conversation $conversation): array
    {
        $request = (new ServerRequest())->withQueryParams(['conversationUid' => $conversation->getUid(), 'after' => 0]);
        $body    = json_decode((string) $this->get(ChatApiController::class)->getMessages($request)->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body['pendingApproval'] ?? null, json_encode($body, JSON_THROW_ON_ERROR));

        return $body['pendingApproval'];
    }

    /**
     * The heading of element 30 in live and, when it has one, of its version.
     *
     * @return list<string>
     */
    private function headers(): array
    {
        $query = $this->get(ConnectionPool::class)->getQueryBuilderForTable('tt_content');
        $query->getRestrictions()->removeAll();

        return $query->select('header')->from('tt_content')
            ->where($query->expr()->or($query->expr()->eq('uid', 30), $query->expr()->eq('t3ver_oid', 30)))
            ->orderBy('t3ver_wsid')
            ->executeQuery()
            ->fetchFirstColumn();
    }
}

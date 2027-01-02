<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Unit\Service;

use Netresearch\NrLlm\Domain\Enum\AgentRunOutcome;
use Netresearch\NrLlm\Domain\Enum\AgentRunStatus;
use Netresearch\NrLlm\Domain\Enum\AgentRunTerminationReason;
use Netresearch\NrLlm\Domain\Model\LlmConfiguration;
use Netresearch\NrLlm\Domain\Model\Model as LlmModel;
use Netresearch\NrLlm\Domain\Model\Task;
use Netresearch\NrLlm\Domain\Model\UsageStatistics;
use Netresearch\NrLlm\Domain\Repository\TaskRepository;
use Netresearch\NrLlm\Domain\ValueObject\AgentRun;
use Netresearch\NrLlm\Domain\ValueObject\ChatMessage;
use Netresearch\NrLlm\Domain\ValueObject\ToolLoopResult;
use Netresearch\NrLlm\Provider\Contract\ProviderInterface;
use Netresearch\NrLlm\Provider\ProviderAdapterRegistryInterface;
use Netresearch\NrLlm\Service\Agent\AgentRunRequest;
use Netresearch\NrLlm\Service\Agent\AgentRunResult;
use Netresearch\NrLlm\Service\Agent\AgentRuntimeInterface;
use Netresearch\NrLlm\Service\Tool\AgentRunRepositoryInterface;
use Netresearch\NrMcpAgent\Configuration\ExtensionConfiguration;
use Netresearch\NrMcpAgent\Document\DocumentExtractorRegistry;
use Netresearch\NrMcpAgent\Document\UploadMimeTypeMap;
use Netresearch\NrMcpAgent\Domain\Model\Conversation;
use Netresearch\NrMcpAgent\Domain\Repository\ConversationRepository;
use Netresearch\NrMcpAgent\Enum\ConversationStatus;
use Netresearch\NrMcpAgent\Enum\MessageRole;
use Netresearch\NrMcpAgent\Service\ChatService;
use Netresearch\NrMcpAgent\Service\PendingApprovalReaderInterface;
use Netresearch\NrMcpAgent\Service\RunActivityRecorder;
use Netresearch\NrMcpAgent\Service\SkillCatalogueInterface;
use Netresearch\NrMcpAgent\Service\UserContextPrompt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * A run nr-llm ended because the request is too long for the model.
 *
 * nr-llm drops older messages by itself. When the rest is still too long, it
 * makes no model call and ends the run as completed, with an empty answer and
 * the termination reason context_truncated (nr-llm ADR-107).
 */
#[CoversClass(ChatService::class)]
final class ChatContextLimitTest extends TestCase
{
    private const RUN = 'run-context-1';

    private const TOUR = 'tour';

    /** @var list<AgentRunRequest> */
    private array $runs = [];

    /** A chat service whose every nr-llm call ends with the request being too long. */
    private function service(): ChatService
    {
        $answer = new AgentRunResult(
            AgentRunOutcome::COMPLETED,
            self::RUN,
            [],
            new ToolLoopResult('', [], 1, true, new UsageStatistics(0, 0, 0), AgentRunTerminationReason::CONTEXT_TRUNCATED),
        );
        $runtime = $this->createMock(AgentRuntimeInterface::class);
        $runtime->method('run')->willReturnCallback(function (AgentRunRequest $request) use ($answer): AgentRunResult {
            $this->runs[] = $request;

            return $answer;
        });
        $runtime->method('approve')->willReturn($answer);

        $repository = $this->createMock(ConversationRepository::class);
        $repository->method('updateIf')->willReturn(true);

        $config = $this->createStub(ExtensionConfiguration::class);
        $config->method('getLlmTaskUid')->willReturn(1);
        $config->method('getProcessRunMaxIterations')->willReturn(12);

        $configuration = $this->createMock(LlmConfiguration::class);
        $configuration->method('isActive')->willReturn(true);
        $configuration->method('getLlmModel')->willReturn($this->createMock(LlmModel::class));
        $task = $this->createMock(Task::class);
        $task->method('getConfiguration')->willReturn($configuration);
        $taskRepository = $this->createMock(TaskRepository::class);
        $taskRepository->method('findByUid')->willReturn($task);
        $adapterRegistry = $this->createMock(ProviderAdapterRegistryInterface::class);
        $adapterRegistry->method('createAdapterFromModel')->willReturn($this->createMock(ProviderInterface::class));

        $runRepository = $this->createMock(AgentRunRepositoryInterface::class);
        $runRepository->method('findByUuid')->willReturn($this->storedRun());

        $skills = $this->createMock(SkillCatalogueInterface::class);
        $skills->method('find')->willReturnCallback(static fn (string $identifier): ?array => $identifier === self::TOUR
            ? ['identifier' => self::TOUR, 'name' => 'Tour', 'description' => '', 'uid' => 9423, 'process' => true]
            : null);

        return new ChatService(
            $repository,
            $config,
            $runtime,
            $this->createMock(PendingApprovalReaderInterface::class),
            $runRepository,
            $taskRepository,
            $adapterRegistry,
            $this->createMock(ResourceFactory::class),
            $this->createMock(SiteFinder::class),
            new DocumentExtractorRegistry([]),
            new UploadMimeTypeMap(),
            $this->createMock(UserContextPrompt::class),
            $this->createMock(RunActivityRecorder::class),
            skills: $skills,
        );
    }

    /** The run as nr-llm's worker leaves it when it ends this way. */
    private function storedRun(): AgentRun
    {
        $run        = (new ReflectionClass(AgentRun::class))->newInstanceWithoutConstructor();
        $reflection = new ReflectionClass($run);
        $values     = [
            'uuid'              => self::RUN,
            'beUser'            => 3,
            'status'            => AgentRunStatus::COMPLETED->value,
            'terminationReason' => 'context_truncated',
            'answer'            => null,
        ];
        foreach ($values as $name => $value) {
            $reflection->getProperty($name)->setValue($run, $value);
        }

        return $run;
    }

    private function conversation(ConversationStatus $status = ConversationStatus::Idle, string $skill = ''): Conversation
    {
        $conversation = new Conversation();
        $conversation->setBeUser(3);
        if ($skill !== '') {
            $conversation->setSkillIdentifier($skill, 9423);
            $conversation->setGuidedState(['label' => 'Seite', 'current' => 1, 'total' => 3, 'completed' => false], null);
        }

        $conversation->appendMessage(MessageRole::User, 'Ein sehr langer Text');
        $conversation->setStatus($status);
        if ($status !== ConversationStatus::Idle) {
            $conversation->setApprovalRunUuid(self::RUN);
        }

        return $conversation;
    }

    /** The one line the chat added is the notice, without an argument, and the conversation is open for a message. */
    private function assertSaysTheRequestIsTooLong(Conversation $conversation): void
    {
        $lines = [];
        foreach ($conversation->getDecodedMessages() as $message) {
            if (($message['role'] ?? null) === MessageRole::Assistant->value) {
                $lines[] = [$message['notice'] ?? null, $message['noticeArgs'] ?? []];
            }
        }

        self::assertSame([['contextLimit', []]], $lines);
        self::assertSame(ConversationStatus::Idle, $conversation->getStatus());
        self::assertSame('', $conversation->getErrorMessage());
    }

    #[Test]
    public function aRequestThatIsTooLongSaysSo(): void
    {
        $conversation = $this->conversation();

        $this->service()->processConversation($conversation);

        $this->assertSaysTheRequestIsTooLong($conversation);
    }

    /** "The assistant is waiting for you" would be wrong in a guided process. */
    #[Test]
    public function aGuidedProcessGetsNoStepOpenLine(): void
    {
        $conversation = $this->conversation(skill: self::TOUR);

        $this->service()->processConversation($conversation);

        $this->assertSaysTheRequestIsTooLong($conversation);
    }

    /** The turn the chat would start by itself after an approval would be too long as well. */
    #[Test]
    public function aRunResumedByAnApprovalIsNotContinued(): void
    {
        $conversation = $this->conversation(ConversationStatus::AwaitingApproval, self::TOUR);
        $service      = $this->service();

        $service->recordDecision($conversation, true, 'digest');
        $service->processConversation($conversation);

        self::assertSame([], $this->runs, 'no continuation turn');
        $this->assertSaysTheRequestIsTooLong($conversation);
    }

    /** nr-llm's worker continues a run that waited for a remote agent; the chat reads only how it ended. */
    #[Test]
    public function aRunContinuedByTheWorkerSaysSoInsteadOfAnAnswerThatWasNotKept(): void
    {
        $conversation = $this->conversation(ConversationStatus::AwaitingDependency);

        $this->service()->reconcile($conversation);

        $this->assertSaysTheRequestIsTooLong($conversation);
    }

    /** The line is the reader's: the next turn does not send it to the model. */
    #[Test]
    public function theModelIsNotSentTheLine(): void
    {
        $conversation = $this->conversation();
        $conversation->appendMessage(MessageRole::Assistant, '[The run stopped because the request is too long for the model.]', 'contextLimit');
        $conversation->appendMessage(MessageRole::User, 'Kurz');
        $this->service()->processConversation($conversation);

        $wire = array_values(array_filter(
            $this->runs[0]->messages,
            static fn (mixed $message): bool => !$message instanceof ChatMessage,
        ));
        self::assertSame(
            [['user', 'Ein sehr langer Text'], ['user', 'Kurz']],
            array_map(static fn (array $message): array => [$message['role'], $message['content']], $wire),
        );
    }

    /**
     * The line in place of deleted messages is the reader's too. Only before
     * an answer whose question is gone does the model read it, in the user's
     * place: some providers refuse a transcript that starts with an answer.
     *
     * @param list<array{string, string, string}> $messages role, text and notice
     * @param list<array{string, string}>         $expected
     */
    #[Test]
    #[DataProvider('transcriptsWithoutTheirStart')]
    public function aTranscriptWhoseStartWasDeletedStartsWithTheUser(array $messages, array $expected): void
    {
        $conversation = $this->conversation();
        $conversation->setMessages([]);
        foreach ($messages as [$role, $text, $notice]) {
            $conversation->appendMessage(MessageRole::from($role), $text, $notice);
        }

        $this->service()->processConversation($conversation);

        $wire = array_values(array_filter($this->runs[0]->messages, static fn (mixed $message): bool => !$message instanceof ChatMessage));
        self::assertSame($expected, array_map(static fn (array $message): array => [$message['role'], $message['content']], $wire));
    }

    /**
     * @return iterable<string, array{list<array{string, string, string}>, list<array{string, string}>}>
     */
    public static function transcriptsWithoutTheirStart(): iterable
    {
        yield 'a question follows' => [
            [['assistant', '[deleted]', 'olderMessagesDeleted'], ['user', 'New', ''], ['assistant', '[cancelled]', 'openStepCancelled'], ['user', 'Again', '']],
            [['user', 'New'], ['user', 'Again']],
        ];
        yield 'the lines about instructions and a cancelled run' => [
            [['assistant', '[deleted]', 'instructionsDeleted'], ['user', 'New', ''], ['assistant', '[cancelled]', 'runCancelled'], ['user', 'Again', '']],
            [['user', 'New'], ['user', 'Again']],
        ];
        yield 'both went, and an answer follows' => [
            [['assistant', '[deleted]', 'olderMessagesAndInstructionsDeleted'], ['assistant', 'Answer', ''], ['user', 'New', '']],
            [['user', '[deleted]'], ['assistant', 'Answer'], ['user', 'New']],
        ];
        yield 'an answer follows' => [
            [['assistant', '[deleted]', 'olderMessagesDeleted'], ['assistant', 'Answer', ''], ['user', 'New', '']],
            [['user', '[deleted]'], ['assistant', 'Answer'], ['user', 'New']],
        ];
    }
}

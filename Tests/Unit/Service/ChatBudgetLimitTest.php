<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Unit\Service;

use Netresearch\NrLlm\Domain\DTO\BudgetCheckResult;
use Netresearch\NrLlm\Domain\Enum\AgentRunOutcome;
use Netresearch\NrLlm\Domain\Enum\AgentRunStatus;
use Netresearch\NrLlm\Domain\Enum\AgentRunTerminationReason;
use Netresearch\NrLlm\Domain\Model\LlmConfiguration;
use Netresearch\NrLlm\Domain\Model\Model as LlmModel;
use Netresearch\NrLlm\Domain\Model\Task;
use Netresearch\NrLlm\Domain\Model\UsageStatistics;
use Netresearch\NrLlm\Domain\Repository\LlmConfigurationRepository;
use Netresearch\NrLlm\Domain\Repository\TaskRepository;
use Netresearch\NrLlm\Domain\ValueObject\AgentRun;
use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Domain\ValueObject\ChatMessage;
use Netresearch\NrLlm\Domain\ValueObject\ToolLoopResult;
use Netresearch\NrLlm\Exception\BudgetExceededException;
use Netresearch\NrLlm\Provider\Contract\ProviderInterface;
use Netresearch\NrLlm\Provider\ProviderAdapterRegistryInterface;
use Netresearch\NrLlm\Service\Agent\AgentRunRequest;
use Netresearch\NrLlm\Service\Agent\AgentRunResult;
use Netresearch\NrLlm\Service\Agent\AgentRuntimeInterface;
use Netresearch\NrLlm\Service\Agent\ApprovalDecision;
use Netresearch\NrLlm\Service\Agent\InputSubmission;
use Netresearch\NrLlm\Service\BudgetServiceInterface;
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
use RuntimeException;
use Throwable;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * A run nr-llm stopped because a request, token or cost limit is reached.
 *
 * nr-llm ends such a run as completed, with an empty answer and the
 * termination reason budget_exhausted. The chat adds no message for an empty
 * answer, so without a line of its own the reader sees nothing at all.
 */
#[CoversClass(ChatService::class)]
final class ChatBudgetLimitTest extends TestCase
{
    private const RUN = 'run-budget-1';

    private const CONFIGURATION = 7;

    private const TOUR = 'tour';

    /** @var list<AgentRunRequest> */
    private array $runs = [];

    /** @var list<ApprovalDecision|InputSubmission> what the paused runs were resumed with */
    private array $resumedWith = [];

    /** @var list<array{int, float, int|null}> what nr-llm's budget was asked */
    private array $asked = [];

    /**
     * @param AgentRunResult                          $answer what nr-llm answers every call with
     * @param BudgetCheckResult|RuntimeException|null $budget what nr-llm's budget says afterwards; null: no budget service
     */
    private function service(AgentRunResult $answer, BudgetCheckResult|RuntimeException|null $budget = null, string $terminationReason = ''): ChatService
    {
        $runtime = $this->createMock(AgentRuntimeInterface::class);
        $runtime->method('run')->willReturnCallback(function (AgentRunRequest $request) use ($answer): AgentRunResult {
            $this->runs[] = $request;

            return $answer;
        });
        $resume = function (AiActorContext $actor, string $runUuid, ApprovalDecision|InputSubmission $with) use ($answer): AgentRunResult {
            $this->resumedWith[] = $with;

            return $answer;
        };
        $runtime->method('approve')->willReturnCallback($resume);
        $runtime->method('submitInput')->willReturnCallback($resume);

        $repository = $this->createMock(ConversationRepository::class);
        $repository->method('updateIf')->willReturn(true);

        $config = $this->createStub(ExtensionConfiguration::class);
        $config->method('getLlmTaskUid')->willReturn(1);
        $config->method('getProcessRunMaxIterations')->willReturn(12);

        $configuration = $this->createMock(LlmConfiguration::class);
        $configuration->method('getUid')->willReturn(self::CONFIGURATION);
        $configuration->method('isActive')->willReturn(true);
        $configuration->method('getLlmModel')->willReturn($this->createMock(LlmModel::class));
        $task = $this->createMock(Task::class);
        $task->method('getConfiguration')->willReturn($configuration);
        $taskRepository = $this->createMock(TaskRepository::class);
        $taskRepository->method('findByUid')->willReturn($task);
        $adapterRegistry = $this->createMock(ProviderAdapterRegistryInterface::class);
        $adapterRegistry->method('createAdapterFromModel')->willReturn($this->createMock(ProviderInterface::class));

        $runRepository = $this->createMock(AgentRunRepositoryInterface::class);
        $runRepository->method('findByUuid')->willReturn($this->storedRun($terminationReason));
        $configurations = $this->createMock(LlmConfigurationRepository::class);
        $configurations->method('findByUid')->willReturnCallback(
            static fn (mixed $uid): ?LlmConfiguration => $uid === self::CONFIGURATION ? $configuration : null,
        );

        $skills = $this->createMock(SkillCatalogueInterface::class);
        $skills->method('find')->willReturnCallback(static fn (string $identifier): ?array => $identifier === self::TOUR
            ? ['identifier' => self::TOUR, 'name' => 'Tour', 'description' => '', 'uid' => 9423, 'process' => true]
            : null);

        $budgetService = null;
        if ($budget !== null) {
            $budgetService = $this->createMock(BudgetServiceInterface::class);
            $budgetService->method('check')->willReturnCallback(
                function (int $beUserUid, float $plannedCost, ?LlmConfiguration $configuration) use ($budget): BudgetCheckResult {
                    $this->asked[] = [$beUserUid, $plannedCost, $configuration?->getUid()];
                    if ($budget instanceof RuntimeException) {
                        throw $budget;
                    }

                    return $budget;
                },
            );
        }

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
            configurations: $configurations,
            skills: $skills,
            budget: $budgetService,
        );
    }

    private function storedRun(string $terminationReason): AgentRun
    {
        $run        = (new ReflectionClass(AgentRun::class))->newInstanceWithoutConstructor();
        $reflection = new ReflectionClass($run);
        $values     = [
            'uuid'              => self::RUN,
            'beUser'            => 3,
            'status'            => AgentRunStatus::COMPLETED->value,
            'configurationUid'  => self::CONFIGURATION,
            'terminationReason' => $terminationReason,
            'answer'            => null,
        ];
        foreach ($values as $name => $value) {
            $reflection->getProperty($name)->setValue($run, $value);
        }

        return $run;
    }

    /** The result nr-llm's tool loop builds when its budget check denies a model call. */
    private function stoppedByBudget(): AgentRunResult
    {
        return new AgentRunResult(
            AgentRunOutcome::COMPLETED,
            self::RUN,
            [],
            new ToolLoopResult('', [], 2, true, new UsageStatistics(10, 20, 30), AgentRunTerminationReason::BUDGET_EXHAUSTED),
        );
    }

    private function failedWith(Throwable $error): AgentRunResult
    {
        return new AgentRunResult(AgentRunOutcome::FAILED, self::RUN, [], error: $error);
    }

    private function conversation(ConversationStatus $status = ConversationStatus::Idle, string $skill = ''): Conversation
    {
        $conversation = new Conversation();
        $conversation->setBeUser(3);
        if ($skill !== '') {
            $conversation->setSkillIdentifier($skill, 9423);
            $conversation->setGuidedState(['label' => 'Seite', 'current' => 1, 'total' => 3, 'completed' => false], null);
        }

        $conversation->appendMessage(MessageRole::User, 'Diese Seite prüfen');
        $conversation->setStatus($status);
        if ($status !== ConversationStatus::Idle) {
            $conversation->setApprovalRunUuid(self::RUN);
        }

        return $conversation;
    }

    /**
     * The lines the chat added, each as its notice and the notice's arguments.
     *
     * @return list<array{mixed, mixed}>
     */
    private function lines(Conversation $conversation): array
    {
        $lines = [];
        foreach ($conversation->getDecodedMessages() as $message) {
            if (($message['role'] ?? null) === MessageRole::Assistant->value) {
                $lines[] = [$message['notice'] ?? null, $message['noticeArgs'] ?? []];
            }
        }

        return $lines;
    }

    #[Test]
    public function aRunStoppedByTheBudgetSaysSoAndNamesTheLimit(): void
    {
        $conversation = $this->conversation();

        $this->service($this->stoppedByBudget(), BudgetCheckResult::denied(BudgetCheckResult::LIMIT_MONTHLY_COST, 20.0, 20.0))
            ->processConversation($conversation);

        self::assertSame([[ChatService::NOTICE_BUDGET_LIMIT, ['monthly_cost']]], $this->lines($conversation));
        self::assertSame(ConversationStatus::Idle, $conversation->getStatus());
        self::assertSame('', $conversation->getErrorMessage());
    }

    /** The limits of the configuration count for all its users, so nr-llm is asked about both. */
    #[Test]
    public function theLimitIsReadForTheUserAndTheConfigurationOfTheRun(): void
    {
        $this->service($this->stoppedByBudget(), BudgetCheckResult::denied(BudgetCheckResult::LIMIT_CONFIGURATION_DAILY_TOKENS, 9.0, 8.0))
            ->processConversation($this->conversation());

        self::assertSame([[3, 0.0, self::CONFIGURATION]], $this->asked);
    }

    /**
     * @return iterable<string, array{BudgetCheckResult|RuntimeException|null}>
     */
    public static function unnamedLimits(): iterable
    {
        yield 'the budget allows calls again' => [BudgetCheckResult::allowed()];
        yield 'the budget cannot be read' => [new RuntimeException('no database')];
        yield 'no budget service' => [null];
    }

    /** What nr-llm does not say is not guessed: the line stays, without a limit. */
    #[Test]
    #[DataProvider('unnamedLimits')]
    public function aLimitNobodyNamesIsNotGuessed(BudgetCheckResult|RuntimeException|null $budget): void
    {
        $conversation = $this->conversation();

        $this->service($this->stoppedByBudget(), $budget)->processConversation($conversation);

        self::assertSame([[ChatService::NOTICE_BUDGET_LIMIT, []]], $this->lines($conversation));
        self::assertSame(ConversationStatus::Idle, $conversation->getStatus());
    }

    /** "The assistant is waiting for you" would be wrong: no reply lets the process go on. */
    #[Test]
    public function aGuidedProcessStoppedByTheBudgetGetsNoStepOpenLine(): void
    {
        $conversation = $this->conversation(skill: self::TOUR);

        $this->service($this->stoppedByBudget())->processConversation($conversation);

        self::assertSame([[ChatService::NOTICE_BUDGET_LIMIT, []]], $this->lines($conversation));
    }

    /** The approved change is written, then the next model call is denied: no turn is started on top. */
    #[Test]
    public function aRunResumedByAnApprovalSaysSoAndIsNotContinued(): void
    {
        $conversation = $this->conversation(ConversationStatus::AwaitingApproval, self::TOUR);
        $service      = $this->service($this->stoppedByBudget(), BudgetCheckResult::denied(BudgetCheckResult::LIMIT_DAILY_REQUESTS, 5.0, 5.0));

        $service->recordDecision($conversation, true, 'digest');
        $service->processConversation($conversation);

        self::assertSame([], $this->runs, 'no continuation turn');
        self::assertSame([[ChatService::NOTICE_BUDGET_LIMIT, ['daily_requests']]], $this->lines($conversation));
        self::assertSame(ConversationStatus::Idle, $conversation->getStatus());
    }

    #[Test]
    public function aRunResumedByADenialSaysSo(): void
    {
        $conversation = $this->conversation(ConversationStatus::AwaitingApproval);
        $service      = $this->service($this->stoppedByBudget());

        $service->recordDecision($conversation, false, 'digest');
        $service->processConversation($conversation);

        self::assertSame([[ChatService::NOTICE_BUDGET_LIMIT, []]], $this->lines($conversation));
    }

    #[Test]
    public function aRunResumedByAnAnswerSaysSo(): void
    {
        $conversation = $this->conversation(ConversationStatus::AwaitingInput);
        $service      = $this->service($this->stoppedByBudget());

        $service->recordInput($conversation, ['start' => 'meta'], 'digest', 'Meta Description');
        $service->processConversation($conversation);

        self::assertSame([[ChatService::NOTICE_BUDGET_LIMIT, []]], $this->lines($conversation));
    }

    /** nr-llm's worker continues a run that waited for a remote agent; the chat reads only how it ended. */
    #[Test]
    public function aRunContinuedByTheWorkerSaysSoInsteadOfAnAnswerThatWasNotKept(): void
    {
        $conversation = $this->conversation(ConversationStatus::AwaitingDependency);

        $this->service($this->stoppedByBudget(), BudgetCheckResult::denied(BudgetCheckResult::LIMIT_DAILY_COST, 2.0, 1.0), AgentRunTerminationReason::BUDGET_EXHAUSTED->value)
            ->reconcile($conversation);

        self::assertSame([[ChatService::NOTICE_BUDGET_LIMIT, ['daily_cost']]], $this->lines($conversation));
        self::assertSame(ConversationStatus::Idle, $conversation->getStatus());
    }

    /**
     * Without a tool on offer nr-llm's loop does not catch the denial: the run
     * fails with it, and the exception names the limit itself.
     */
    #[Test]
    public function aRunThatFailsWithTheDenialSaysTheSame(): void
    {
        $conversation = $this->conversation();
        $denial       = new BudgetExceededException(BudgetCheckResult::denied(BudgetCheckResult::LIMIT_DAILY_TOKENS, 9.0, 8.0));

        $this->service($this->failedWith(new RuntimeException('wrapped', 0, $denial)), BudgetCheckResult::allowed())
            ->processConversation($conversation);

        self::assertSame([[ChatService::NOTICE_BUDGET_LIMIT, ['daily_tokens']]], $this->lines($conversation));
        self::assertSame(ConversationStatus::Idle, $conversation->getStatus());
        self::assertSame('', $conversation->getErrorMessage());
    }

    #[Test]
    public function anyOtherFailureStaysAFailure(): void
    {
        $conversation = $this->conversation();

        $this->service($this->failedWith(new RuntimeException('provider down, sent Bearer placeholder-token')), BudgetCheckResult::denied(BudgetCheckResult::LIMIT_DAILY_COST, 2.0, 1.0))
            ->processConversation($conversation);

        self::assertSame([], $this->lines($conversation));
        self::assertSame(ConversationStatus::Failed, $conversation->getStatus());
        self::assertSame('provider down, sent Bearer [REDACTED]', $conversation->getErrorMessage());
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function startedRuns(): iterable
    {
        yield 'a message' => ['', '', false];
        yield 'a repeated turn' => ['', '', true];
        yield 'the start of a guided process' => [self::TOUR, '', false];
        yield 'a later turn of a guided process' => [self::TOUR, 'run-0', false];
        yield 'a turn with a skill that is gone' => ['gone', 'run-0', false];
    }

    /** nr-llm books a call on the user the options name, and checks that user's limits. */
    #[Test]
    #[DataProvider('startedRuns')]
    public function aStartedRunNamesTheUserOfTheConversation(string $skill, string $lastRun, bool $repeated): void
    {
        $conversation = $this->conversation(skill: $skill);
        $conversation->setLastRunUuid($lastRun);
        $service = $this->service($this->stoppedByBudget());

        if ($repeated) {
            $conversation->setStatus(ConversationStatus::Failed);
            $service->resumeConversation($conversation);
        } else {
            $service->processConversation($conversation);
        }

        self::assertSame([3], array_map(static fn (AgentRunRequest $run): ?int => $run->options?->getBeUserUid(), $this->runs));
    }

    /** A paused run goes on for the user its decision or answer names. */
    #[Test]
    public function aResumedRunNamesTheUserOfTheConversation(): void
    {
        $service = $this->service($this->stoppedByBudget());

        foreach ([true, false] as $approved) {
            $conversation = $this->conversation(ConversationStatus::AwaitingApproval);
            $service->recordDecision($conversation, $approved, 'digest');
            $service->processConversation($conversation);
        }

        $conversation = $this->conversation(ConversationStatus::AwaitingInput);
        $service->recordInput($conversation, ['start' => 'meta'], 'digest', 'Meta Description');
        $service->processConversation($conversation);

        self::assertSame([3, 3, 3], array_map(
            static fn (ApprovalDecision|InputSubmission $with): int => $with instanceof ApprovalDecision ? $with->decidedByBeUser : $with->submittedByBeUser,
            $this->resumedWith,
        ));
    }

    /** The line is the reader's: the next turn does not send it to the model. */
    #[Test]
    public function theModelIsNotSentTheLine(): void
    {
        $conversation = $this->conversation();
        $conversation->appendMessage(MessageRole::Assistant, '[The run stopped because an AI budget limit is reached.]', ChatService::NOTICE_BUDGET_LIMIT);
        $conversation->appendMessage(MessageRole::User, 'Noch einmal');
        $this->service($this->stoppedByBudget())->processConversation($conversation);

        $wire = array_values(array_filter(
            $this->runs[0]->messages,
            static fn (mixed $message): bool => !$message instanceof ChatMessage,
        ));
        self::assertSame(
            [['user', 'Diese Seite prüfen'], ['user', 'Noch einmal']],
            array_map(static fn (array $message): array => [$message['role'], $message['content']], $wire),
        );
    }
}

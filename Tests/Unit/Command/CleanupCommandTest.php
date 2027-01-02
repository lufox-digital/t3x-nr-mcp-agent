<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Unit\Command;

use Doctrine\DBAL\Result;
use Netresearch\NrLlm\Domain\Enum\AgentRunStatus;
use Netresearch\NrLlm\Domain\ValueObject\AgentRun;
use Netresearch\NrLlm\Service\Agent\AgentRuntimeInterface;
use Netresearch\NrLlm\Service\Tool\AgentRunRepositoryInterface;
use Netresearch\NrMcpAgent\Command\CleanupCommand;
use Netresearch\NrMcpAgent\Configuration\ExtensionConfiguration;
use Netresearch\NrMcpAgent\Domain\Repository\ConversationRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionParameter;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Expression\ExpressionBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\QueryRestrictionContainerInterface;

class CleanupCommandTest extends TestCase
{
    /** @var list<mixed> the conversations the command deleted, in order */
    private array $deletedUids = [];

    #[Test]
    public function classHasAsCommandAttribute(): void
    {
        $reflection = new ReflectionClass(CleanupCommand::class);
        $attributes = $reflection->getAttributes(AsCommand::class);

        self::assertCount(1, $attributes);

        $instance = $attributes[0]->newInstance();
        self::assertSame('ai-chat:cleanup', $instance->name);
        self::assertSame('Clean up stuck, inactive and archived conversations', $instance->description);
    }

    #[Test]
    public function classIsFinal(): void
    {
        $reflection = new ReflectionClass(CleanupCommand::class);
        self::assertTrue($reflection->isFinal());
    }

    #[Test]
    public function constructorParametersAreTheServicesTheCommandNeeds(): void
    {
        $reflection  = new ReflectionClass(CleanupCommand::class);
        $constructor = $reflection->getConstructor();

        self::assertNotNull($constructor);
        $parameters = $constructor->getParameters();
        self::assertSame(
            ['connectionPool', 'extensionConfiguration', 'agentRuntime', 'agentRunRepository', 'logger', 'conversations'],
            array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), $parameters),
        );
    }

    #[Test]
    public function configureAddsDeleteAfterDaysOption(): void
    {
        [$command]  = $this->createCommand([0]);
        $definition = $command->getDefinition();

        self::assertTrue($definition->hasOption('delete-after-days'));

        $option = $definition->getOption('delete-after-days');
        self::assertTrue($option->isValueOptional());
        self::assertSame('90', $option->getDefault());
    }

    #[Test]
    public function executeTimeoutsStuckConversations(): void
    {
        // autoArchiveDays=0 skips archive -> 2 DB calls: timeout(3) + delete(0)
        [$command, , $extensionConfig] = $this->createCommand([3, 0]);
        $extensionConfig->method('getAutoArchiveDays')->willReturn(0);

        $input = new ArrayInput([]);
        $input->bind($command->getDefinition());

        $output = new BufferedOutput();

        $result = $command->run($input, $output);

        self::assertSame(0, $result);
        $text = $output->fetch();
        self::assertStringContainsString('Timed out 3 stuck conversation(s)', $text);
        self::assertStringContainsString('Timed out stuck conversations: 3', $text);
    }

    #[Test]
    public function executeAutoArchivesInactiveConversations(): void
    {
        // autoArchiveDays=30 -> 3 DB calls: timeout(0) + archive(5) + delete(0)
        [$command, , $extensionConfig] = $this->createCommand([0, 5, 0]);
        $extensionConfig->method('getAutoArchiveDays')->willReturn(30);

        $input = new ArrayInput([]);
        $input->bind($command->getDefinition());

        $output = new BufferedOutput();

        $result = $command->run($input, $output);

        self::assertSame(0, $result);
        $text = $output->fetch();
        self::assertStringContainsString('Auto-archived 5 inactive conversation(s)', $text);
        self::assertStringContainsString('Auto-archived inactive conversations: 5', $text);
    }

    #[Test]
    public function executeSkipsArchiveWhenAutoArchiveDaysIsZero(): void
    {
        // autoArchiveDays=0 skips archive -> 2 DB calls: timeout(0) + delete(0)
        [$command, , $extensionConfig] = $this->createCommand([0, 0]);
        $extensionConfig->method('getAutoArchiveDays')->willReturn(0);

        $input = new ArrayInput([]);
        $input->bind($command->getDefinition());

        $output = new BufferedOutput();

        $result = $command->run($input, $output);

        self::assertSame(0, $result);
        $text = $output->fetch();
        self::assertStringContainsString('Auto-archived inactive conversations: 0', $text);
    }

    #[Test]
    public function executeDeletesOldArchivedConversations(): void
    {
        // autoArchiveDays=0 skips archive -> timeout(0), then 7 conversations to delete
        [$command, , $extensionConfig] = $this->createCommand([0], array_fill(0, 7, []));
        $extensionConfig->method('getAutoArchiveDays')->willReturn(0);

        $input = new ArrayInput([]);
        $input->bind($command->getDefinition());

        $output = new BufferedOutput();

        $result = $command->run($input, $output);

        self::assertSame(0, $result);
        $text = $output->fetch();
        self::assertStringContainsString('Deleted 7 old archived conversation(s)', $text);
        self::assertStringContainsString('Deleted old archived conversations: 7', $text);
    }

    #[Test]
    public function executeSkipsDeleteWhenDeleteAfterDaysIsZero(): void
    {
        // autoArchiveDays=0 skips archive, delete-after-days=0 skips delete -> 1 DB call: timeout(0)
        [$command, , $extensionConfig] = $this->createCommand([0]);
        $extensionConfig->method('getAutoArchiveDays')->willReturn(0);

        $input = new ArrayInput(['--delete-after-days' => '0']);
        $input->bind($command->getDefinition());

        $output = new BufferedOutput();

        $result = $command->run($input, $output);

        self::assertSame(0, $result);
        $text = $output->fetch();
        self::assertStringContainsString('Deleted old archived conversations: 0', $text);
    }

    #[Test]
    public function executeShowsCleanupSummary(): void
    {
        // autoArchiveDays=30 -> timeout(2) + archive(4), then 6 conversations to delete
        [$command, , $extensionConfig] = $this->createCommand([2, 4], array_fill(0, 6, []));
        $extensionConfig->method('getAutoArchiveDays')->willReturn(30);

        $input = new ArrayInput([]);
        $input->bind($command->getDefinition());

        $output = new BufferedOutput();

        $result = $command->run($input, $output);

        self::assertSame(0, $result);
        $text = $output->fetch();
        self::assertStringContainsString('Cleanup summary:', $text);
        self::assertStringContainsString('Timed out stuck conversations: 2', $text);
        self::assertStringContainsString('Auto-archived inactive conversations: 4', $text);
        self::assertStringContainsString('Deleted old archived conversations: 6', $text);
    }

    #[Test]
    public function executeReturnsSuccessCode(): void
    {
        // autoArchiveDays=0 skips archive -> 2 DB calls: timeout(0) + delete(0)
        [$command, , $extensionConfig] = $this->createCommand([0, 0]);
        $extensionConfig->method('getAutoArchiveDays')->willReturn(0);

        $input = new ArrayInput([]);
        $input->bind($command->getDefinition());

        $output = new BufferedOutput();

        $result = $command->run($input, $output);

        self::assertSame(0, $result);
    }

    /**
     * nr-llm answers "not cancelled" for a run that has ended, for one that
     * does not exist and for one it could not end, and its status() is null
     * also where the run could not be read. Only a run that has ended or does
     * not exist for sure lets the conversation go: it is what names the run
     * for the next clean-up.
     *
     * @return iterable<string, array{string, int}>
     */
    public static function runsNotCancelled(): iterable
    {
        yield 'the run still waits' => ['waiting', 0];
        yield 'the run cannot be read' => ['unreadable', 0];
        yield 'the run has ended' => ['ended', 1];
        yield 'the run does not exist' => ['unknown', 1];
    }

    #[Test]
    #[DataProvider('runsNotCancelled')]
    public function aConversationGoesOnlyWhenItsRunHasEndedForSure(string $runUuid, int $deleted): void
    {
        $agentRuntime = $this->createMock(AgentRuntimeInterface::class);
        $agentRuntime->method('cancel')->willReturn(false);
        $agentRuntime->method('status')->willReturn(null);

        $runs = $this->createMock(AgentRunRepositoryInterface::class);
        $runs->method('findByUuid')->willReturnCallback(static fn (string $uuid): ?AgentRun => match ($uuid) {
            'waiting'    => self::agentRun($uuid, AgentRunStatus::WAITING_FOR_APPROVAL),
            'ended'      => self::agentRun($uuid, AgentRunStatus::CANCELLED),
            'unreadable' => throw new RuntimeException('The database is gone', 1798864301),
            default      => null,
        });

        $warnings = [];
        $logger   = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$warnings): void {
            $warnings[] = $context['conversation'] ?? null;
        });

        // The second conversation has no run: it goes, whatever became of the first.
        [$command, , $extensionConfig] = $this->createCommand([0], [['uid' => 7, 'approval_run_uuid' => $runUuid], ['uid' => 8]], $agentRuntime, $runs, $logger);
        $extensionConfig->method('getAutoArchiveDays')->willReturn(0);

        $input = new ArrayInput([]);
        $input->bind($command->getDefinition());

        $output = new BufferedOutput();

        self::assertSame(0, $command->run($input, $output));
        self::assertStringContainsString(sprintf('Deleted old archived conversations: %d', $deleted + 1), $output->fetch());
        self::assertSame($deleted === 1 ? [] : [7], $warnings);
        self::assertSame($deleted === 1 ? [7, 8] : [8], $this->deletedUids);
    }

    private static function agentRun(string $uuid, AgentRunStatus $status): AgentRun
    {
        return new AgentRun(
            uid: 1,
            uuid: $uuid,
            status: $status->value,
            configurationUid: 1,
            configurationIdentifier: '',
            beUser: 1,
            iterations: 0,
            truncated: false,
            totalPromptTokens: 0,
            totalCompletionTokens: 0,
            totalTokens: 0,
            estimatedCost: 0.0,
            errorClass: '',
            terminationReason: '',
            startedAt: 0,
            finishedAt: 0,
            crdate: 0,
        );
    }

    /**
     * @param list<int>                  $executeStatementResults ordered return values for each getQueryBuilderForTable call
     * @param list<array<string, mixed>> $conversationsToDelete
     *
     * @return array{0: CleanupCommand, 1: ConnectionPool&MockObject, 2: ExtensionConfiguration&MockObject}
     */
    private function createCommand(
        array $executeStatementResults,
        array $conversationsToDelete = [],
        ?AgentRuntimeInterface $agentRuntime = null,
        ?AgentRunRepositoryInterface $agentRunRepository = null,
        ?LoggerInterface $logger = null,
    ): array {
        $callIndex = 0;

        $result = $this->createMock(Result::class);
        $result->method('fetchAllAssociative')->willReturn($conversationsToDelete);

        $connectionPool = $this->createMock(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturnCallback(
            function () use (&$callIndex, $executeStatementResults, $result): QueryBuilder {
                $currentIndex = $callIndex++;

                $expressionBuilder = $this->createMock(ExpressionBuilder::class);
                $expressionBuilder->method('in')->willReturn('');
                $expressionBuilder->method('lt')->willReturn('');
                $expressionBuilder->method('eq')->willReturn('');

                $restrictions = $this->createMock(QueryRestrictionContainerInterface::class);
                $restrictions->method('removeAll')->willReturnSelf();

                $queryBuilder = $this->createMock(QueryBuilder::class);
                $queryBuilder->method('getRestrictions')->willReturn($restrictions);
                $queryBuilder->method('expr')->willReturn($expressionBuilder);
                $queryBuilder->method('update')->willReturnSelf();
                $queryBuilder->method('delete')->willReturnSelf();
                $queryBuilder->method('select')->willReturnSelf();
                $queryBuilder->method('from')->willReturnSelf();
                $queryBuilder->method('orderBy')->willReturnSelf();
                $queryBuilder->method('setMaxResults')->willReturnSelf();
                $queryBuilder->method('executeQuery')->willReturn($result);
                $queryBuilder->method('set')->willReturnSelf();
                $queryBuilder->method('where')->willReturnSelf();
                $queryBuilder->method('createNamedParameter')->willReturn('?');
                $queryBuilder->method('executeStatement')->willReturn($executeStatementResults[$currentIndex] ?? 0);

                return $queryBuilder;
            },
        );

        $connection = $this->createMock(Connection::class);
        $connection->method('delete')->willReturnCallback(function (string $table, array $criteria): int {
            $this->deletedUids[] = $criteria['uid'] ?? null;

            return 1;
        });
        $connectionPool->method('getConnectionForTable')->willReturn($connection);

        $extensionConfig = $this->createMock(ExtensionConfiguration::class);

        $command = new CleanupCommand(
            $connectionPool,
            $extensionConfig,
            $agentRuntime ?? $this->createMock(AgentRuntimeInterface::class),
            $agentRunRepository ?? $this->createMock(AgentRunRepositoryInterface::class),
            $logger ?? $this->createMock(LoggerInterface::class),
            $this->createMock(ConversationRepository::class),
        );

        return [$command, $connectionPool, $extensionConfig];
    }
}

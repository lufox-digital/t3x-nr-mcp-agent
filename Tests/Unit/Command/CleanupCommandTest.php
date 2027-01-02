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
use Netresearch\NrMcpAgent\Command\CleanupCommand;
use Netresearch\NrMcpAgent\Configuration\ExtensionConfiguration;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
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
    public function constructorRequiresConnectionPoolExtensionConfigurationAndAgentRuntime(): void
    {
        $reflection  = new ReflectionClass(CleanupCommand::class);
        $constructor = $reflection->getConstructor();

        self::assertNotNull($constructor);
        $parameters = $constructor->getParameters();
        self::assertCount(3, $parameters);
        self::assertSame('connectionPool', $parameters[0]->getName());
        self::assertSame('extensionConfiguration', $parameters[1]->getName());
        self::assertSame('agentRuntime', $parameters[2]->getName());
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
     * nr-llm answers "not cancelled" for a run that has ended and for one it
     * could not end. Only the first lets the conversation go: it is what names
     * the run for the next clean-up.
     */
    #[Test]
    public function aConversationStaysWhileItsRunCouldNotBeEnded(): void
    {
        $runs = [
            'open'  => AgentRunStatus::WAITING_FOR_APPROVAL,
            'ended' => AgentRunStatus::CANCELLED,
        ];
        $agentRuntime = $this->createMock(AgentRuntimeInterface::class);
        $agentRuntime->method('cancel')->willReturn(false);
        $agentRuntime->method('status')->willReturnCallback(
            static fn (mixed $actor, string $uuid): ?AgentRun => isset($runs[$uuid]) ? self::agentRun($uuid, $runs[$uuid]) : null,
        );

        [$command, , $extensionConfig] = $this->createCommand(
            [0],
            [['approval_run_uuid' => 'open'], ['approval_run_uuid' => 'ended'], ['approval_run_uuid' => 'unknown']],
            $agentRuntime,
        );
        $extensionConfig->method('getAutoArchiveDays')->willReturn(0);

        $input = new ArrayInput([]);
        $input->bind($command->getDefinition());

        $output = new BufferedOutput();

        self::assertSame(0, $command->run($input, $output));
        self::assertStringContainsString('Deleted old archived conversations: 2', $output->fetch());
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
    private function createCommand(array $executeStatementResults, array $conversationsToDelete = [], ?AgentRuntimeInterface $agentRuntime = null): array
    {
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
        $connection->method('delete')->willReturn(1);
        $connectionPool->method('getConnectionForTable')->willReturn($connection);

        $extensionConfig = $this->createMock(ExtensionConfiguration::class);

        $command = new CleanupCommand($connectionPool, $extensionConfig, $agentRuntime ?? $this->createMock(AgentRuntimeInterface::class));

        return [$command, $connectionPool, $extensionConfig];
    }
}

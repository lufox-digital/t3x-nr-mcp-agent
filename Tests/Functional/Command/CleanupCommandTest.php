<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Functional\Command;

use Netresearch\NrLlm\Domain\Enum\AgentRunStatus;
use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Service\Agent\AgentRuntimeInterface;
use Netresearch\NrLlm\Service\Agent\ApprovalDecision;
use Netresearch\NrLlm\Service\Agent\Exception\RunNotAwaitingApprovalException;
use Netresearch\NrMcpAgent\Command\CleanupCommand;
use Netresearch\NrMcpAgent\Enum\ConversationStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

class CleanupCommandTest extends FunctionalTestCase
{
    // nr_mcp_agent depends on filelist (the FAL picker's element browser).
    protected array $coreExtensionsToLoad = ['filelist'];

    protected array $testExtensionsToLoad = [
        'netresearch/nr-vault',
        'netresearch/nr-llm',
        'netresearch/nr-mcp-agent',
    ];

    private const TABLE = 'tx_nrmcpagent_conversation';

    private const RUN_TABLE = 'tx_nrllm_agentrun';

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/be_users.csv');
    }

    #[Test]
    public function timeoutStuckConversationsMarksThemAsFailed(): void
    {
        $conn = $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE);

        // Insert a conversation stuck in "processing" for >5 minutes
        $oldTstamp = time() - 600; // 10 minutes ago
        $conn->insert(self::TABLE, [
            'pid'                => 0,
            'be_user'            => 1,
            'title'              => 'Stuck processing',
            'messages'           => '[]',
            'message_count'      => 0,
            'status'             => 'processing',
            'current_request_id' => '',
            'system_prompt'      => '',
            'archived'           => 0,
            'pinned'             => 0,
            'error_message'      => '',
            'deleted'            => 0,
            'tstamp'             => $oldTstamp,
            'crdate'             => $oldTstamp,
        ]);
        $stuckUid = (int) $conn->lastInsertId();

        // Insert a conversation stuck in "locked" for >5 minutes
        $conn->insert(self::TABLE, [
            'pid'                => 0,
            'be_user'            => 1,
            'title'              => 'Stuck locked',
            'messages'           => '[]',
            'message_count'      => 0,
            'status'             => 'locked',
            'current_request_id' => 'worker_1',
            'system_prompt'      => '',
            'archived'           => 0,
            'pinned'             => 0,
            'error_message'      => '',
            'deleted'            => 0,
            'tstamp'             => $oldTstamp,
            'crdate'             => $oldTstamp,
        ]);
        $lockedUid = (int) $conn->lastInsertId();

        // Insert a conversation stuck in "tool_loop" for >5 minutes
        $conn->insert(self::TABLE, [
            'pid'                => 0,
            'be_user'            => 1,
            'title'              => 'Stuck tool_loop',
            'messages'           => '[]',
            'message_count'      => 0,
            'status'             => 'tool_loop',
            'current_request_id' => '',
            'system_prompt'      => '',
            'archived'           => 0,
            'pinned'             => 0,
            'error_message'      => '',
            'deleted'            => 0,
            'tstamp'             => $oldTstamp,
            'crdate'             => $oldTstamp,
        ]);
        $toolLoopUid = (int) $conn->lastInsertId();

        // Insert a recent "processing" conversation that should NOT be timed out
        $conn->insert(self::TABLE, [
            'pid'                => 0,
            'be_user'            => 1,
            'title'              => 'Recent processing',
            'messages'           => '[]',
            'message_count'      => 0,
            'status'             => 'processing',
            'current_request_id' => '',
            'system_prompt'      => '',
            'archived'           => 0,
            'pinned'             => 0,
            'error_message'      => '',
            'deleted'            => 0,
            'tstamp'             => time(),
            'crdate'             => time(),
        ]);
        $recentUid = (int) $conn->lastInsertId();

        $command = $this->get(CleanupCommand::class);
        $tester  = new CommandTester($command);
        $tester->execute([]);

        self::assertSame(0, $tester->getStatusCode());
        $output = $tester->getDisplay();
        self::assertStringContainsString('Timed out 3 stuck conversation(s)', $output);
        self::assertStringContainsString('Timed out stuck conversations: 3', $output);

        // Verify DB state: stuck conversations are now 'failed'
        $stuckRow = $this->fetchRow($stuckUid);
        self::assertSame('failed', $stuckRow['status']);
        self::assertStringContainsString('Timed out', $stuckRow['error_message']);

        $lockedRow = $this->fetchRow($lockedUid);
        self::assertSame('failed', $lockedRow['status']);

        $toolLoopRow = $this->fetchRow($toolLoopUid);
        self::assertSame('failed', $toolLoopRow['status']);

        // Recent conversation should remain unchanged
        $recentRow = $this->fetchRow($recentUid);
        self::assertSame('processing', $recentRow['status']);
    }

    /**
     * NEXT-167, demo conversation 80: left in `processing` since 2026-08-21
     * after its last user message, with no run and no answer. The command
     * already resets such a row — the demo simply never ran it — so this pins
     * the case with the row as the demo held it: no approval run, a last
     * message from the user, a timestamp weeks old. The code of an earlier
     * failure must not survive the reset either (ADR-017).
     */
    #[Test]
    public function aConversationLeftProcessingForWeeksWithoutARunIsReset(): void
    {
        $conn      = $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE);
        $lastWrite = strtotime('2026-08-21T07:29:11+00:00');
        $conn->insert(self::TABLE, [
            'pid'      => 0,
            'be_user'  => 1,
            'title'    => 'Lege unter der Seite mit der id 10011 eine neue, zunächst versteckte Unterseite an',
            'messages' => (string) json_encode([
                ['role' => 'user', 'content' => 'Es fehlt noch das Element für die neue Unterseite', 'createdAt' => '2026-08-21T07:25:24+00:00'],
                ['role' => 'assistant', 'content' => 'Das fehlende Element ist jetzt angelegt.', 'createdAt' => '2026-08-21T07:25:42+00:00'],
                ['role' => 'user', 'content' => 'jetzt hat es geklappt', 'createdAt' => '2026-08-21T07:29:11+00:00'],
            ]),
            'message_count'     => 3,
            'status'            => 'processing',
            'error_message'     => 'API key identifier is required for provider OpenAI',
            'error_code'        => 'providerNotConfigured',
            'approval_run_uuid' => '',
            'deleted'           => 0,
            'tstamp'            => $lastWrite,
            'crdate'            => $lastWrite,
        ]);
        $uid = (int) $conn->lastInsertId();

        // The fixed date gets older than the days after which the same run
        // deletes the row, so the deletion is switched off.
        $tester = new CommandTester($this->get(CleanupCommand::class));
        $tester->execute(['--delete-after-days' => '0']);

        $row = $this->fetchRow($uid);
        self::assertSame('failed', $row['status']);
        self::assertStringContainsString('Timed out', $row['error_message']);
        self::assertSame('', $row['error_code']);
    }

    #[Test]
    public function autoArchiveInactiveConversations(): void
    {
        $conn = $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE);

        // Insert an old idle conversation (older than 30 days)
        $oldTstamp = time() - (31 * 86400);
        $conn->insert(self::TABLE, [
            'pid'                => 0,
            'be_user'            => 1,
            'title'              => 'Old idle',
            'messages'           => '[]',
            'message_count'      => 0,
            'status'             => 'idle',
            'current_request_id' => '',
            'system_prompt'      => '',
            'archived'           => 0,
            'pinned'             => 0,
            'error_message'      => '',
            'deleted'            => 0,
            'tstamp'             => $oldTstamp,
            'crdate'             => $oldTstamp,
        ]);
        $oldIdleUid = (int) $conn->lastInsertId();

        // Insert a recent idle conversation that should NOT be archived
        $conn->insert(self::TABLE, [
            'pid'                => 0,
            'be_user'            => 1,
            'title'              => 'Recent idle',
            'messages'           => '[]',
            'message_count'      => 0,
            'status'             => 'idle',
            'current_request_id' => '',
            'system_prompt'      => '',
            'archived'           => 0,
            'pinned'             => 0,
            'error_message'      => '',
            'deleted'            => 0,
            'tstamp'             => time(),
            'crdate'             => time(),
        ]);
        $recentIdleUid = (int) $conn->lastInsertId();

        $command = $this->get(CleanupCommand::class);
        $tester  = new CommandTester($command);
        $tester->execute([]);

        self::assertSame(0, $tester->getStatusCode());
        $output = $tester->getDisplay();
        self::assertStringContainsString('Auto-archived 1 inactive conversation(s)', $output);
        self::assertStringContainsString('Auto-archived inactive conversations: 1', $output);

        // Old idle should now be archived
        $oldRow = $this->fetchRow($oldIdleUid);
        self::assertSame('1', (string) $oldRow['archived']);

        // Recent idle should remain unarchived
        $recentRow = $this->fetchRow($recentIdleUid);
        self::assertSame('0', (string) $recentRow['archived']);
    }

    #[Test]
    public function deleteOldArchivedConversations(): void
    {
        $conn = $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE);

        // Insert an old archived conversation (older than 90 days)
        $oldTstamp = time() - (91 * 86400);
        $conn->insert(self::TABLE, [
            'pid'                => 0,
            'be_user'            => 1,
            'title'              => 'Old archived',
            'messages'           => '[]',
            'message_count'      => 0,
            'status'             => 'idle',
            'current_request_id' => '',
            'system_prompt'      => '',
            'archived'           => 1,
            'pinned'             => 0,
            'error_message'      => '',
            'deleted'            => 0,
            'tstamp'             => $oldTstamp,
            'crdate'             => $oldTstamp,
        ]);
        $oldArchivedUid = (int) $conn->lastInsertId();

        // Insert a recently archived conversation that should NOT be deleted
        $conn->insert(self::TABLE, [
            'pid'                => 0,
            'be_user'            => 1,
            'title'              => 'Recent archived',
            'messages'           => '[]',
            'message_count'      => 0,
            'status'             => 'idle',
            'current_request_id' => '',
            'system_prompt'      => '',
            'archived'           => 1,
            'pinned'             => 0,
            'error_message'      => '',
            'deleted'            => 0,
            'tstamp'             => time(),
            'crdate'             => time(),
        ]);
        $recentArchivedUid = (int) $conn->lastInsertId();

        $command = $this->get(CleanupCommand::class);
        $tester  = new CommandTester($command);
        $tester->execute([]);

        self::assertSame(0, $tester->getStatusCode());
        $output = $tester->getDisplay();
        self::assertStringContainsString('Deleted 1 old archived conversation(s)', $output);
        self::assertStringContainsString('Deleted old archived conversations: 1', $output);

        // Old archived row should be hard-deleted from DB
        $oldRow = $this->fetchRow($oldArchivedUid);
        self::assertFalse($oldRow, 'Old archived conversation should be hard-deleted');

        // Recent archived should still exist
        $recentRow = $this->fetchRow($recentArchivedUid);
        self::assertIsArray($recentRow);
    }

    #[Test]
    public function deleteAfterDaysOptionIsRespected(): void
    {
        $conn = $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE);

        // Insert archived conversation from 10 days ago
        $tstamp = time() - (10 * 86400);
        $conn->insert(self::TABLE, [
            'pid'                => 0,
            'be_user'            => 1,
            'title'              => '10 day old archived',
            'messages'           => '[]',
            'message_count'      => 0,
            'status'             => 'idle',
            'current_request_id' => '',
            'system_prompt'      => '',
            'archived'           => 1,
            'pinned'             => 0,
            'error_message'      => '',
            'deleted'            => 0,
            'tstamp'             => $tstamp,
            'crdate'             => $tstamp,
        ]);
        $uid = (int) $conn->lastInsertId();

        // Use --delete-after-days=5 so 10-day-old archived conv gets deleted
        $command = $this->get(CleanupCommand::class);
        $tester  = new CommandTester($command);
        $tester->execute(['--delete-after-days' => '5']);

        self::assertSame(0, $tester->getStatusCode());
        $output = $tester->getDisplay();
        self::assertStringContainsString('Deleted 1 old archived conversation(s)', $output);

        $row = $this->fetchRow($uid);
        self::assertFalse($row, 'Archived conversation older than 5 days should be deleted');
    }

    #[Test]
    public function cleanupSummaryOutputContainsAllCounts(): void
    {
        // No data inserted — all counts should be 0
        $command = $this->get(CleanupCommand::class);
        $tester  = new CommandTester($command);
        $tester->execute([]);

        self::assertSame(0, $tester->getStatusCode());
        $output = $tester->getDisplay();
        self::assertStringContainsString('Cleanup summary:', $output);
        self::assertStringContainsString('Timed out stuck conversations: 0', $output);
        self::assertStringContainsString('Auto-archived inactive conversations: 0', $output);
        self::assertStringContainsString('Deleted old archived conversations: 0', $output);
    }

    #[Test]
    public function deletedConversationsAreNotTimedOut(): void
    {
        $conn = $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE);

        // Insert a stuck but soft-deleted conversation
        $oldTstamp = time() - 600;
        $conn->insert(self::TABLE, [
            'pid'                => 0,
            'be_user'            => 1,
            'title'              => 'Deleted stuck',
            'messages'           => '[]',
            'message_count'      => 0,
            'status'             => 'processing',
            'current_request_id' => '',
            'system_prompt'      => '',
            'archived'           => 0,
            'pinned'             => 0,
            'error_message'      => '',
            'deleted'            => 1,
            'tstamp'             => $oldTstamp,
            'crdate'             => $oldTstamp,
        ]);
        $uid = (int) $conn->lastInsertId();

        $command = $this->get(CleanupCommand::class);
        $tester  = new CommandTester($command);
        $tester->execute([]);

        self::assertSame(0, $tester->getStatusCode());
        $output = $tester->getDisplay();
        self::assertStringContainsString('Timed out stuck conversations: 0', $output);

        // Row should still have 'processing' status (not changed to 'failed')
        $row = $this->fetchRow($uid);
        self::assertIsArray($row);
        self::assertSame('processing', $row['status']);
    }

    /**
     * @return iterable<string, array{ConversationStatus}>
     */
    public static function everyStatus(): iterable
    {
        foreach (ConversationStatus::cases() as $status) {
            yield $status->value => [$status];
        }
    }

    /**
     * Only the age decides. A turn that is being worked on writes its
     * timestamp, so a row this old in a working status is a stuck one, which
     * the same run of the command sets to failed first.
     */
    #[Test]
    #[DataProvider('everyStatus')]
    public function aConversationNobodyTouchedIsArchivedWhateverItsStatus(ConversationStatus $status): void
    {
        $lastChange = time() - (31 * 86400);
        $old        = $this->insertConversation(['status' => $status->value, 'tstamp' => $lastChange]);
        $fresh      = $this->insertConversation(['status' => $status->value, 'tstamp' => time()]);

        (new CommandTester($this->get(CleanupCommand::class)))->execute([]);

        $row = $this->fetchRow($old);
        self::assertIsArray($row);
        self::assertSame('1', (string) $row['archived']);
        // --delete-after-days counts from the last change, so archiving is none.
        self::assertSame((string) $lastChange, (string) $row['tstamp']);

        $row = $this->fetchRow($fresh);
        self::assertIsArray($row);
        self::assertSame('0', (string) $row['archived']);
        self::assertSame($status->value, $row['status']);
    }

    #[Test]
    #[DataProvider('everyStatus')]
    public function aConversationNobodyTouchedIsDeletedWhateverItsStatus(ConversationStatus $status): void
    {
        $uid = $this->insertConversation(['status' => $status->value, 'tstamp' => time() - (91 * 86400)]);

        (new CommandTester($this->get(CleanupCommand::class)))->execute([]);

        self::assertFalse($this->fetchRow($uid));
    }

    /**
     * The archived conversation still exists, and so does the change it
     * proposes: only the deletion ends the run.
     */
    #[Test]
    public function anArchivedConversationKeepsTheRunItWaitsFor(): void
    {
        $this->insertRun('waiting-run', AgentRunStatus::WAITING_FOR_APPROVAL);
        $uid = $this->insertConversation([
            'status'            => ConversationStatus::AwaitingApproval->value,
            'approval_run_uuid' => 'waiting-run',
            'tstamp'            => time() - (31 * 86400),
        ]);

        (new CommandTester($this->get(CleanupCommand::class)))->execute([]);

        $row = $this->fetchRow($uid);
        self::assertIsArray($row);
        self::assertSame('1', (string) $row['archived']);
        self::assertSame('awaiting_approval', $row['status']);
        self::assertSame('waiting-run', $row['approval_run_uuid']);
        self::assertSame('waiting_for_approval', $this->runStatus('waiting-run'));
    }

    /**
     * The module of nr-llm offers the waiting change too. After the
     * conversation is gone, nobody may approve it there any more.
     */
    #[Test]
    public function theChangeOfADeletedConversationCanNoLongerBeApproved(): void
    {
        $this->insertRun('waiting-run', AgentRunStatus::WAITING_FOR_APPROVAL);
        $this->get(ConnectionPool::class)->getConnectionForTable('tx_nrmcpagent_run_state')
            ->insert('tx_nrmcpagent_run_state', ['run_uuid' => 'waiting-run', 'be_user' => 1, 'progress' => '{}', 'tstamp' => time() - (91 * 86400)]);
        $uid = $this->insertConversation([
            'status'               => ConversationStatus::AwaitingApproval->value,
            'approval_run_uuid'    => 'waiting-run',
            'approval_turn_digest' => 'digest',
            'approval_card'        => '{"tool":"update_page","table":"pages","uid":1,"fields":["title"]}',
            'tstamp'               => time() - (91 * 86400),
        ]);

        (new CommandTester($this->get(CleanupCommand::class)))->execute([]);

        self::assertFalse($this->fetchRow($uid));
        self::assertSame(0, $this->get(ConnectionPool::class)->getConnectionForTable('tx_nrmcpagent_run_state')->count('*', 'tx_nrmcpagent_run_state', ['run_uuid' => 'waiting-run']));

        $run = $this->get(ConnectionPool::class)->getConnectionForTable(self::RUN_TABLE)
            ->select(['status', 'termination_reason', 'suspended_state'], self::RUN_TABLE, ['uuid' => 'waiting-run'])->fetchAssociative();
        self::assertSame(['status' => 'cancelled', 'termination_reason' => 'cancelled', 'suspended_state' => ''], $run);

        $this->expectException(RunNotAwaitingApprovalException::class);
        $this->get(AgentRuntimeInterface::class)->approve(AiActorContext::backendUser(1, true), 'waiting-run', new ApprovalDecision(true, 1, 'digest'));
    }

    /**
     * @return iterable<string, array{array<string, int|string>, AgentRunStatus, string}>
     */
    public static function runsOfADeletedConversation(): iterable
    {
        $record = (string) json_encode([['after' => 1, 'outcome' => 'awaiting_approval', 'run' => 'the-run']]);

        yield 'a question' => [['status' => 'awaiting_input', 'approval_run_uuid' => 'the-run'], AgentRunStatus::WAITING_FOR_INPUT, 'cancelled'];
        yield 'a remote agent' => [['status' => 'awaiting_dependency', 'approval_run_uuid' => 'the-run'], AgentRunStatus::WAITING_FOR_DEPENDENCY, 'cancelled'];
        yield 'marked as deleted' => [['status' => 'awaiting_approval', 'approval_run_uuid' => 'the-run', 'deleted' => 1], AgentRunStatus::WAITING_FOR_APPROVAL, 'cancelled'];
        yield 'a card the user wrote past' => [['status' => 'idle', 'run_record' => $record], AgentRunStatus::WAITING_FOR_APPROVAL, 'cancelled'];
        yield 'the last run' => [['status' => 'failed', 'last_run_uuid' => 'the-run'], AgentRunStatus::WAITING_FOR_APPROVAL, 'cancelled'];
        yield 'a finished run' => [['status' => 'idle', 'run_record' => $record], AgentRunStatus::COMPLETED, 'completed'];
    }

    /**
     * @param array<string, int|string> $conversation
     */
    #[Test]
    #[DataProvider('runsOfADeletedConversation')]
    public function theRunsOfADeletedConversationAreEnded(array $conversation, AgentRunStatus $before, string $after): void
    {
        $this->insertRun('the-run', $before);
        $this->insertRun('run-of-nobody-here', AgentRunStatus::WAITING_FOR_APPROVAL);
        $uid = $this->insertConversation($conversation + ['tstamp' => time() - (91 * 86400)]);

        (new CommandTester($this->get(CleanupCommand::class)))->execute([]);

        self::assertFalse($this->fetchRow($uid));
        self::assertSame($after, $this->runStatus('the-run'));
        self::assertSame('waiting_for_approval', $this->runStatus('run-of-nobody-here'));
    }

    /**
     * More conversations than one query reads.
     */
    #[Test]
    public function everyOldConversationIsDeletedInOneRun(): void
    {
        for ($i = 0; $i < 101; ++$i) {
            $this->insertConversation(['archived' => 1, 'tstamp' => time() - (91 * 86400)]);
        }

        $tester = new CommandTester($this->get(CleanupCommand::class));
        $tester->execute([]);

        self::assertStringContainsString('Deleted old archived conversations: 101', $tester->getDisplay());
        self::assertSame(0, $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE)->count('*', self::TABLE, []));
    }

    /**
     * A row marked as deleted is never archived, so it is removed by its age
     * alone.
     */
    #[Test]
    #[DataProvider('everyStatus')]
    public function aConversationMarkedAsDeletedIsRemovedAfterTheSameDays(ConversationStatus $status): void
    {
        $old    = $this->insertConversation(['status' => $status->value, 'deleted' => 1, 'tstamp' => time() - (91 * 86400)]);
        $recent = $this->insertConversation(['status' => $status->value, 'deleted' => 1, 'tstamp' => time() - (89 * 86400)]);

        (new CommandTester($this->get(CleanupCommand::class)))->execute([]);

        self::assertFalse($this->fetchRow($old));
        self::assertIsArray($this->fetchRow($recent));
    }

    /**
     * A guided-state row no chat took over is removed after a day; a fresh
     * one, of a run that may still return, stays (ADR-020).
     */
    #[Test]
    public function runStateNoChatTookOverIsRemovedAfterADay(): void
    {
        $conn = $this->get(ConnectionPool::class)->getConnectionForTable('tx_nrmcpagent_run_state');
        $conn->insert('tx_nrmcpagent_run_state', ['run_uuid' => 'stale', 'be_user' => 1, 'progress' => '{}', 'tstamp' => time() - 90000, 'crdate' => time() - 90000]);
        $conn->insert('tx_nrmcpagent_run_state', ['run_uuid' => 'fresh', 'be_user' => 1, 'progress' => '{}', 'tstamp' => time() - 60, 'crdate' => time() - 60]);

        $tester = new CommandTester($this->get(CleanupCommand::class));
        $tester->execute([]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(['fresh'], $conn->executeQuery('SELECT run_uuid FROM tx_nrmcpagent_run_state')->fetchFirstColumn());
    }

    /**
     * @param array<string, int|string> $values
     */
    private function insertConversation(array $values): int
    {
        $conn = $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE);
        $conn->insert(self::TABLE, $values + ['be_user' => 1, 'title' => 'Conversation']);

        return (int) $conn->lastInsertId();
    }

    private function insertRun(string $uuid, AgentRunStatus $status): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable(self::RUN_TABLE)->insert(self::RUN_TABLE, [
            'uuid'            => $uuid,
            'status'          => $status->value,
            'be_user'         => 1,
            'suspended_state' => $status->isTerminal() ? '' : '{}',
        ]);
    }

    private function runStatus(string $uuid): mixed
    {
        return $this->get(ConnectionPool::class)->getConnectionForTable(self::RUN_TABLE)
            ->select(['status'], self::RUN_TABLE, ['uuid' => $uuid])->fetchOne();
    }

    /**
     * @return array<string, mixed>|false
     */
    private function fetchRow(int $uid): array|false
    {
        /** @var ConnectionPool $pool */
        $pool = $this->get(ConnectionPool::class);
        $conn = $pool->getConnectionForTable(self::TABLE);

        return $conn->executeQuery(
            'SELECT * FROM ' . self::TABLE . ' WHERE uid = ?',
            [$uid],
            [Connection::PARAM_INT],
        )->fetchAssociative();
    }
}

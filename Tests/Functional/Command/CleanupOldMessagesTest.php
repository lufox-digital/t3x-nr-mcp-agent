<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Functional\Command;

use Netresearch\NrLlm\Domain\Enum\AgentRunStatus;
use Netresearch\NrMcpAgent\Command\CleanupCommand;
use Netresearch\NrMcpAgent\Domain\Model\Conversation;
use Netresearch\NrMcpAgent\Domain\Repository\ConversationRepository;
use Netresearch\NrMcpAgent\Enum\ConversationStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * `ai-chat:cleanup --delete-messages-after-days`: each message goes after its
 * own age, also in a conversation that stays in use.
 */
#[CoversClass(CleanupCommand::class)]
#[CoversClass(Conversation::class)]
#[CoversClass(ConversationRepository::class)]
final class CleanupOldMessagesTest extends FunctionalTestCase
{
    // nr_mcp_agent depends on filelist (the FAL picker's element browser).
    protected array $coreExtensionsToLoad = ['filelist'];

    protected array $testExtensionsToLoad = [
        'netresearch/nr-vault',
        'netresearch/nr-llm',
        'netresearch/nr-mcp-agent',
    ];

    private const TABLE = 'tx_nrmcpagent_conversation';

    private const MESSAGE_TABLE = 'tx_nrmcpagent_message';

    private const RUN_TABLE = 'tx_nrllm_agentrun';

    private const LINE = ['role' => 'assistant', 'content' => '[Older messages of this chat were deleted after 30 days.]', 'notice' => 'olderMessagesDeleted', 'noticeArgs' => ['30']];

    private const INSTRUCTIONS_LINE = ['role' => 'assistant', 'content' => '[The instructions of this chat were deleted after 30 days.]', 'notice' => 'instructionsDeleted', 'noticeArgs' => ['30']];

    private const BOTH_LINE = ['role' => 'assistant', 'content' => '[Older messages and the instructions of this chat were deleted after 30 days.]', 'notice' => 'olderMessagesAndInstructionsDeleted', 'noticeArgs' => ['30']];

    private const CANCELLED = ['role' => 'assistant', 'content' => '[The open step was cancelled, because texts it rests on were deleted.]', 'notice' => 'openStepCancelled'];

    #[Test]
    public function withoutTheOptionEveryMessageStays(): void
    {
        $uid = $this->conversation([40 => 'Old question', 1 => 'New question']);

        $this->cleanUp([]);

        self::assertSame(['Old question', 'New question'], array_column($this->messages($uid), 'content'));
    }

    #[Test]
    public function anOldMessageGoesAndTheConversationStays(): void
    {
        $uid = $this->conversation([40 => 'Old question', 39 => '>Old answer', 29 => 'New question', 1 => '>New answer'], ['title' => 'Old question', 'tstamp' => time() - 86400]);

        $output = $this->cleanUp();

        self::assertSame([self::LINE, ['role' => 'user', 'content' => 'New question'], ['role' => 'assistant', 'content' => 'New answer']], $this->messagesWithoutTime($uid));
        $row = $this->row($uid);
        self::assertSame(3, $row['message_count']);
        self::assertSame('New question', $row['title'], 'the title was the text of a deleted message');
        self::assertEqualsWithDelta(time() - 86400, $row['tstamp'], 120, 'the deletion of the whole conversation counts from its last change');
        self::assertEqualsWithDelta(time() - 86400, $row['last_message_at'], 120);
        self::assertStringContainsString('Deleted old messages: 2', $output);
    }

    #[Test]
    public function aFurtherRunKeepsOneLine(): void
    {
        $uid = $this->conversation([40 => 'First', 29 => 'Second', 1 => 'Third']);
        $this->cleanUp();
        $once = $this->messages($uid);
        self::assertStringContainsString('Deleted old messages: 0', $this->cleanUp(), 'the line is not a message to delete');
        self::assertSame($once, $this->messages($uid));

        $this->cleanUp(['--delete-messages-after-days' => '20']);

        self::assertSame(['[Older messages of this chat were deleted after 20 days.]', 'Third'], array_column($this->messages($uid), 'content'));
    }

    /** A run that waits holds the messages it was started with, in nr-llm. */
    #[Test]
    #[DataProvider('waitingStates')]
    public function aStepThatRestsOnADeletedMessageIsCancelled(ConversationStatus $status, AgentRunStatus $run): void
    {
        $this->insertRun('waiting-run', $run);
        $uid = $this->conversation([40 => 'Old question', 1 => 'Change the title'], [
            'status'               => $status->value,
            'approval_run_uuid'    => 'waiting-run',
            'approval_turn_digest' => 'digest',
            'approval_card'        => '{"tool":"update_page","table":"pages","uid":1,"fields":["title"]}',
        ]);

        $this->cleanUp();

        self::assertSame([self::LINE, ['role' => 'user', 'content' => 'Change the title'], self::CANCELLED], $this->messagesWithoutTime($uid));
        $row = $this->row($uid);
        self::assertSame(['idle', '', '', ''], [$row['status'], $row['approval_run_uuid'], $row['approval_turn_digest'], $row['approval_card']]);
        self::assertSame([['cancelled', 2]], $this->outcomes($row), 'later turns read that the step no longer waits');
        self::assertSame(['status' => 'cancelled', 'suspended_state' => ''], $this->runRow('waiting-run'));
    }

    /**
     * @return iterable<string, array{ConversationStatus, AgentRunStatus}>
     */
    public static function waitingStates(): iterable
    {
        yield 'an approval' => [ConversationStatus::AwaitingApproval, AgentRunStatus::WAITING_FOR_APPROVAL];
        yield 'an answer' => [ConversationStatus::AwaitingInput, AgentRunStatus::WAITING_FOR_INPUT];
        yield 'a remote agent' => [ConversationStatus::AwaitingDependency, AgentRunStatus::WAITING_FOR_DEPENDENCY];
    }

    /** It holds the deleted messages as well, and nobody sees it in the chat any more. */
    #[Test]
    public function aCardTheUserWrotePastIsCancelled(): void
    {
        $this->insertRun('the-run', AgentRunStatus::WAITING_FOR_APPROVAL);
        $record = (string) json_encode([['after' => 1, 'outcome' => 'awaiting_approval', 'run' => 'the-run']]);
        $uid    = $this->conversation([40 => 'Old question', 39 => '>Old answer', 1 => 'New question'], ['run_record' => $record]);

        $this->cleanUp();

        self::assertSame([self::LINE, ['role' => 'user', 'content' => 'New question']], $this->messagesWithoutTime($uid));
        self::assertSame(['status' => 'cancelled', 'suspended_state' => ''], $this->runRow('the-run'));
    }

    #[Test]
    public function aStepWhoseMessagesAreAllYoungStaysOpen(): void
    {
        $this->insertRun('waiting-run', AgentRunStatus::WAITING_FOR_APPROVAL);
        $uid = $this->conversation([2 => 'Change the title'], ['status' => 'awaiting_approval', 'approval_run_uuid' => 'waiting-run', 'crdate' => time() - 40 * 86400]);

        $this->cleanUp();

        self::assertSame(['Change the title'], array_column($this->messages($uid), 'content'));
        self::assertSame('awaiting_approval', $this->row($uid)['status']);
        self::assertSame(['status' => 'waiting_for_approval', 'suspended_state' => '{}'], $this->runRow('waiting-run'));
    }

    /** As for the deletion of a conversation: only what names the run can end it in the next clean-up. */
    #[Test]
    public function nothingIsDeletedWhileTheRunMayStillBeOpen(): void
    {
        $this->getConnectionPool()->getConnectionForTable(self::RUN_TABLE)->insert(self::RUN_TABLE, ['uuid' => 'the-run', 'status' => 'a later status', 'be_user' => 1]);
        $uid = $this->conversation([40 => 'Old question', 1 => 'New question'], ['last_run_uuid' => 'the-run']);

        $this->cleanUp();

        self::assertSame(['Old question', 'New question'], array_column($this->messages($uid), 'content'));
    }

    /** A worker writes its own copy of the transcript at the end of the turn. */
    #[Test]
    #[DataProvider('runningStates')]
    public function aRunningTurnIsLeftAlone(ConversationStatus $status): void
    {
        $uid = $this->conversation([40 => 'Old question', 0 => 'New question'], ['status' => $status->value]);

        $this->cleanUp();

        self::assertSame(['Old question', 'New question'], array_column($this->messages($uid), 'content'));
    }

    /**
     * @return iterable<string, array{ConversationStatus}>
     */
    public static function runningStates(): iterable
    {
        yield 'processing' => [ConversationStatus::Processing];
        yield 'locked' => [ConversationStatus::Locked];
        yield 'tool loop' => [ConversationStatus::ToolLoop];
    }

    /** A turn that started after the clean-up read the conversation wins. */
    #[Test]
    #[DataProvider('changesInBetween')]
    public function aConversationThatChangedSinceItWasReadIsNotOverwritten(string $column, int|string $value): void
    {
        $uid          = $this->conversation([40 => 'Old question', 1 => 'New question']);
        $repository   = $this->get(ConversationRepository::class);
        $conversation = $repository->findStartedBefore(time() - 30 * 86400, 0, 10)[0];
        self::assertSame(1, $conversation->deleteMessagesBefore(time() - 30 * 86400, 30));
        $this->getConnectionPool()->getConnectionForTable(self::TABLE)->update(self::TABLE, [$column => $value], ['uid' => $uid]);

        self::assertFalse($repository->storeShortened($conversation, ConversationStatus::Idle));

        self::assertSame(['Old question', 'New question'], array_column($this->messages($uid), 'content'));
        self::assertEquals($value, $this->row($uid)[$column]);
    }

    /**
     * @return iterable<string, array{string, int|string}>
     */
    public static function changesInBetween(): iterable
    {
        yield 'a change' => ['tstamp', 1700000000];
        yield 'a new turn in the same second' => ['status', 'processing'];
    }

    /** Renaming, pinning and archiving are changes too, so the conversation can outlive its messages. */
    #[Test]
    public function aConversationWithOldMessagesOnlyKeepsTheLine(): void
    {
        $uid = $this->conversation([40 => 'Old question', 39 => '>Old answer'], ['title' => 'Old question', 'status' => 'failed', 'error_message' => 'About the old question', 'archived' => 1]);

        $this->cleanUp();

        self::assertSame([self::LINE], $this->messagesWithoutTime($uid));
        $row = $this->row($uid);
        self::assertSame(['', 'idle', ''], [$row['title'], $row['status'], $row['error_message']], 'there is nothing left to try again');
        self::assertEqualsWithDelta(time() - 39 * 86400, $row['last_message_at'], 120, 'the line is not a new message');
    }

    #[Test]
    public function aTitleTheEditorChoseStays(): void
    {
        $uid = $this->conversation([40 => 'Old question', 1 => 'New question'], ['title' => 'Old question', 'title_source' => 'manual']);

        $this->cleanUp();

        self::assertSame('Old question', $this->row($uid)['title']);
    }

    /** The line has the time of the last deleted message, and that is not 1970. */
    #[Test]
    public function aMessageWithAnUnreadableTimeIsAsOldAsTheConversation(): void
    {
        $uid = $this->conversation([40 => 'Question']);
        $this->getConnectionPool()->getConnectionForTable(self::MESSAGE_TABLE)->update(self::MESSAGE_TABLE, ['payload' => '{"role":"user","content":"Question","createdAt":"?"}'], ['conversation' => $uid]);

        $this->cleanUp();

        self::assertSame([self::LINE], $this->messagesWithoutTime($uid));
        self::assertEqualsWithDelta(time() - 40 * 86400, strtotime((string) $this->messages($uid)[0]['createdAt']), 120);
    }

    /** Messages from before the chat wrote a time are older than any with one. */
    #[Test]
    public function aMessageWithoutATimeIsAsOldAsTheConversation(): void
    {
        $uid = $this->conversation([1 => 'New question']);
        $this->getConnectionPool()->getConnectionForTable(self::MESSAGE_TABLE)->update(self::MESSAGE_TABLE, ['sorting' => 1], ['conversation' => $uid]);
        $this->getConnectionPool()->getConnectionForTable(self::MESSAGE_TABLE)->insert(self::MESSAGE_TABLE, ['conversation' => $uid, 'sorting' => 0, 'role' => 'user', 'payload' => '{"role":"user","content":"No time"}', 'crdate' => time()]);
        $this->getConnectionPool()->getConnectionForTable(self::TABLE)->update(self::TABLE, ['crdate' => time() - 40 * 86400, 'message_count' => 2], ['uid' => $uid]);

        $this->cleanUp();

        self::assertSame([self::LINE, ['role' => 'user', 'content' => 'New question']], $this->messagesWithoutTime($uid));
    }

    /** One run walks every conversation, also past the size of a batch. */
    #[Test]
    public function everyConversationIsReached(): void
    {
        $uids = [];
        for ($i = 0; $i < 101; ++$i) {
            $uids[] = $this->conversation([40 => 'Old question', 1 => 'New question']);
        }

        self::assertStringContainsString('Deleted old messages: 101', $this->cleanUp());
        self::assertSame([self::LINE, ['role' => 'user', 'content' => 'New question']], $this->messagesWithoutTime($uids[100]));
    }

    #[Test]
    public function withoutTheOptionTheInstructionsStay(): void
    {
        $uid = $this->conversation([40 => 'Old question'], ['system_prompt' => 'Write formally', 'system_prompt_at' => time() - 40 * 86400]);

        $this->cleanUp([]);

        self::assertSame('Write formally', $this->row($uid)['system_prompt']);
    }

    /** A person wrote them, so they go after their own age, also when every message is young. */
    #[Test]
    #[DataProvider('oldInstructions')]
    public function oldInstructionsGoAndTheChatSaysSo(int $writtenAt): void
    {
        $uid = $this->conversation([29 => 'New question'], [
            'system_prompt'    => 'Write formally',
            'system_prompt_at' => $writtenAt,
            'crdate'           => time() - 40 * 86400,
            'tstamp'           => time() - 86400,
            'run_record'       => (string) json_encode([['after' => 1, 'outcome' => 'completed', 'run' => 'the-run']]),
        ]);

        $output = $this->cleanUp();

        self::assertSame([self::INSTRUCTIONS_LINE, ['role' => 'user', 'content' => 'New question']], $this->messagesWithoutTime($uid));
        $row = $this->row($uid);
        self::assertSame(['', 0], [$row['system_prompt'], $row['system_prompt_at']]);
        self::assertSame([['completed', 2]], $this->outcomes($row), 'the record stays with its turn');
        self::assertEqualsWithDelta(time() - 86400, $row['tstamp'], 120);
        self::assertEqualsWithDelta(time() - 29 * 86400, $row['last_message_at'], 120);
        self::assertStringContainsString('Deleted old instructions: 1', $output);
        self::assertStringContainsString('Deleted old messages: 0', $output);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function oldInstructions(): iterable
    {
        yield 'by their own time' => [time() - 31 * 86400];
        yield 'without a time, as old as the conversation' => [0];
    }

    #[Test]
    public function youngInstructionsStay(): void
    {
        $uid = $this->conversation([40 => 'Old question', 1 => 'New question'], ['system_prompt' => 'Write formally', 'system_prompt_at' => time() - 29 * 86400]);

        $this->cleanUp();

        self::assertSame('Write formally', $this->row($uid)['system_prompt']);
        self::assertSame([self::LINE, ['role' => 'user', 'content' => 'New question']], $this->messagesWithoutTime($uid));
    }

    /** One line, whichever went first. */
    #[Test]
    #[DataProvider('ordersOfDeletion')]
    public function oneLineNamesBoth(int $messageDays, int $instructionDays): void
    {
        $uid = $this->conversation([$messageDays => 'Old question', 1 => 'New question'], ['system_prompt' => 'Write formally', 'system_prompt_at' => time() - $instructionDays * 86400, 'crdate' => time() - 60 * 86400]);

        $this->cleanUp(['--delete-messages-after-days' => '45']);
        $this->cleanUp();

        self::assertSame([self::BOTH_LINE, ['role' => 'user', 'content' => 'New question']], $this->messagesWithoutTime($uid));
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function ordersOfDeletion(): iterable
    {
        yield 'both at once' => [40, 40];
        yield 'the message first' => [50, 40];
        yield 'the instructions first' => [40, 50];
    }

    /** A line would put the conversation into the lists, which show none without a message. */
    #[Test]
    public function aConversationWithoutAMessageOnlyLosesItsInstructions(): void
    {
        $uid = $this->conversation([], ['system_prompt' => 'Write formally', 'crdate' => time() - 40 * 86400]);

        $this->cleanUp();

        self::assertSame([], $this->messages($uid));
        self::assertSame('', $this->row($uid)['system_prompt']);
    }

    /** The run that waits was started with the instructions. */
    #[Test]
    public function aStepThatRestsOnDeletedInstructionsIsCancelled(): void
    {
        $this->insertRun('waiting-run', AgentRunStatus::WAITING_FOR_APPROVAL);
        $uid = $this->conversation([1 => 'Change the title'], ['status' => 'awaiting_approval', 'approval_run_uuid' => 'waiting-run', 'system_prompt' => 'Write formally', 'system_prompt_at' => time() - 40 * 86400, 'crdate' => time() - 40 * 86400]);

        $this->cleanUp();

        self::assertSame([self::INSTRUCTIONS_LINE, ['role' => 'user', 'content' => 'Change the title'], self::CANCELLED], $this->messagesWithoutTime($uid));
        self::assertSame(['status' => 'cancelled', 'suspended_state' => ''], $this->runRow('waiting-run'));
    }

    #[Test]
    public function theTimeOfTheInstructionsIsWrittenWithThem(): void
    {
        $uid        = $this->conversation([1 => 'New question']);
        $repository = $this->get(ConversationRepository::class);

        $repository->updateSystemPrompt($uid, 'Write formally', 1);
        self::assertEqualsWithDelta(time(), $this->row($uid)['system_prompt_at'], 5);

        $repository->updateSystemPrompt($uid, '', 1);
        self::assertSame(0, $this->row($uid)['system_prompt_at']);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return list<array{mixed, mixed}>
     */
    private function outcomes(array $row): array
    {
        return array_map(static fn (array $entry): array => [$entry['outcome'], $entry['after']], (array) json_decode((string) $row['run_record'], true));
    }

    /**
     * @param array<string, string> $options
     */
    private function cleanUp(array $options = ['--delete-messages-after-days' => '30']): string
    {
        $tester = new CommandTester($this->get(CleanupCommand::class));
        $tester->execute($options);

        return $tester->getDisplay();
    }

    /**
     * @param array<int, string>        $messages by their age in days; one that starts with ">" is the assistant's
     * @param array<string, int|string> $values
     */
    private function conversation(array $messages, array $values = []): int
    {
        $pool = $this->getConnectionPool();
        $conn = $pool->getConnectionForTable(self::TABLE);
        $conn->insert(self::TABLE, $values + [
            'be_user'       => 1,
            'title'         => 'Conversation',
            'status'        => 'idle',
            'message_count' => count($messages),
            'tstamp'        => time(),
            'crdate'        => time() - (int) array_key_first($messages) * 86400,
        ]);
        $uid      = (int) $conn->lastInsertId();
        $position = 0;
        foreach ($messages as $days => $text) {
            $message = ['role' => str_starts_with($text, '>') ? 'assistant' : 'user', 'content' => ltrim($text, '>'), 'createdAt' => date(DATE_ATOM, time() - $days * 86400 - 60)];
            $pool->getConnectionForTable(self::MESSAGE_TABLE)->insert(self::MESSAGE_TABLE, [
                'conversation' => $uid,
                'sorting'      => $position++,
                'role'         => $message['role'],
                'payload'      => json_encode($message, JSON_THROW_ON_ERROR),
                // Written anew with every turn, so it does not say how old a message is.
                'crdate' => time(),
            ]);
        }

        return $uid;
    }

    private function insertRun(string $uuid, AgentRunStatus $status): void
    {
        $this->getConnectionPool()->getConnectionForTable(self::RUN_TABLE)->insert(self::RUN_TABLE, ['uuid' => $uuid, 'status' => $status->value, 'be_user' => 1, 'suspended_state' => '{}']);
    }

    /**
     * @return array<string, mixed>|false
     */
    private function runRow(string $uuid): array|false
    {
        return $this->getConnectionPool()->getConnectionForTable(self::RUN_TABLE)->select(['status', 'suspended_state'], self::RUN_TABLE, ['uuid' => $uuid])->fetchAssociative();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $uid): array
    {
        $row = $this->getConnectionPool()->getConnectionForTable(self::TABLE)->select(['*'], self::TABLE, ['uid' => $uid])->fetchAssociative();
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function messages(int $uid): array
    {
        $payloads = $this->getConnectionPool()->getConnectionForTable(self::MESSAGE_TABLE)
            ->select(['payload'], self::MESSAGE_TABLE, ['conversation' => $uid], [], ['sorting' => 'ASC'])->fetchFirstColumn();

        return array_map(static fn (mixed $payload): array => (array) json_decode((string) $payload, true, 512, JSON_THROW_ON_ERROR), $payloads);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function messagesWithoutTime(int $uid): array
    {
        return array_map(static fn (array $message): array => array_diff_key($message, ['createdAt' => 1]), $this->messages($uid));
    }
}

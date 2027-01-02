<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Command;

use Netresearch\NrLlm\Domain\Enum\AgentRunStatus;
use Netresearch\NrLlm\Domain\Enum\ServiceAccountScope;
use Netresearch\NrLlm\Domain\ValueObject\AgentRun;
use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Service\Agent\AgentRuntimeInterface;
use Netresearch\NrLlm\Service\Tool\AgentRunRepositoryInterface;
use Netresearch\NrMcpAgent\Configuration\ExtensionConfiguration;
use Netresearch\NrMcpAgent\Domain\Model\Conversation;
use Netresearch\NrMcpAgent\Domain\Repository\ConversationRepository;
use Netresearch\NrMcpAgent\Service\RunRecord;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

#[AsCommand(name: 'ai-chat:cleanup', description: 'Clean up stuck, inactive and archived conversations')]
final class CleanupCommand extends Command
{
    private const TABLE = 'tx_nrmcpagent_conversation';

    private const MESSAGE_TABLE = 'tx_nrmcpagent_message';

    private const STUCK_TIMEOUT_SECONDS = 300;

    private const DEFAULT_DELETE_AFTER_DAYS = 90;

    private const DELETE_CHUNK_SIZE = 100;

    private const ORPHAN_MIN_AGE_SECONDS = 3600;

    private const RUN_STATE_TABLE = 'tx_nrmcpagent_run_state';

    private const RUN_STATE_MAX_AGE_SECONDS = 86400;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly ExtensionConfiguration $extensionConfiguration,
        private readonly AgentRuntimeInterface $agentRuntime,
        private readonly AgentRunRepositoryInterface $agentRunRepository,
        private readonly LoggerInterface $logger,
        private readonly ConversationRepository $conversations,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'delete-after-days',
            null,
            InputOption::VALUE_OPTIONAL,
            'Delete archived conversations that have not changed for this many days (0 = never)',
            (string) self::DEFAULT_DELETE_AFTER_DAYS,
        );
        $this->addOption(
            'delete-messages-after-days',
            null,
            InputOption::VALUE_OPTIONAL,
            'Delete each message and the instructions of a conversation when they are older than this many days, also in conversations that are still in use (0 = never)',
            '0',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $deleteAfterDaysOpt = $input->getOption('delete-after-days');
        $deleteAfterDays    = is_numeric($deleteAfterDaysOpt) ? (int) $deleteAfterDaysOpt : self::DEFAULT_DELETE_AFTER_DAYS;

        $timeoutCount = $this->timeoutStuckConversations($output);
        $archiveCount = $this->autoArchiveInactiveConversations($output);
        $deleteCount  = $this->deleteOldArchivedConversations($output, $deleteAfterDays);
        $messageDays  = $input->getOption('delete-messages-after-days');
        $oldTexts     = $this->deleteOldMessages(is_numeric($messageDays) ? (int) $messageDays : 0);
        // Runs even when deleting archived conversations is switched off: a
        // conversation removed any other way must not leave its messages.
        $this->deleteOrphanedMessages();
        $this->deleteStaleRunState();

        $output->writeln('');
        $output->writeln('<info>Cleanup summary:</info>');
        $output->writeln(sprintf('  Timed out stuck conversations: %d', $timeoutCount));
        $output->writeln(sprintf('  Auto-archived inactive conversations: %d', $archiveCount));
        $output->writeln(sprintf('  Deleted old archived conversations: %d', $deleteCount));
        $output->writeln(sprintf('  Deleted old messages: %d', $oldTexts['messages']));
        $output->writeln(sprintf('  Deleted old instructions: %d', $oldTexts['instructions']));

        return Command::SUCCESS;
    }

    /**
     * Set conversations stuck in processing/locked/tool_loop for >5 minutes to 'failed'.
     */
    private function timeoutStuckConversations(OutputInterface $output): int
    {
        $cutoff = time() - self::STUCK_TIMEOUT_SECONDS;

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder->getRestrictions()->removeAll();

        $affected = $queryBuilder
            ->update(self::TABLE)
            ->set('status', 'failed')
            ->set('error_message', 'Timed out after 5 minutes without completion')
            ->set('error_code', '')
            // Drop the approval fields with the status. failed is resumable, so
            // a decision left on the row would be carried out by the worker the
            // Retry button dispatches — a write the user approved days earlier,
            // from a click that says "Retry".
            ->set('approval_run_uuid', '')
            ->set('approval_decision', '')
            ->set('approval_turn_digest', '')
            ->where(
                $queryBuilder->expr()->in('status', $queryBuilder->createNamedParameter(
                    ['processing', 'locked', 'tool_loop'],
                    Connection::PARAM_STR_ARRAY,
                )),
                $queryBuilder->expr()->lt('tstamp', $queryBuilder->createNamedParameter($cutoff, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('deleted', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
            )
            ->executeStatement();

        if ($affected > 0) {
            $output->writeln(sprintf('<comment>Timed out %d stuck conversation(s)</comment>', $affected));
        }

        return $affected;
    }

    /**
     * Archive conversations nobody touched for the configured auto-archive
     * days, whatever their status. A turn that is being worked on writes
     * `tstamp`, and timeoutStuckConversations() ran before, so none of them is
     * running. `tstamp` stays: the deletion counts from the last change.
     */
    private function autoArchiveInactiveConversations(OutputInterface $output): int
    {
        $autoArchiveDays = $this->extensionConfiguration->getAutoArchiveDays();
        if ($autoArchiveDays <= 0) {
            return 0;
        }

        $cutoff = time() - ($autoArchiveDays * 86400);

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder->getRestrictions()->removeAll();

        $affected = $queryBuilder
            ->update(self::TABLE)
            ->set('archived', 1)
            ->where(
                $queryBuilder->expr()->eq('archived', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
                $queryBuilder->expr()->lt('tstamp', $queryBuilder->createNamedParameter($cutoff, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('deleted', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
            )
            ->executeStatement();

        if ($affected > 0) {
            $output->writeln(sprintf('<comment>Auto-archived %d inactive conversation(s)</comment>', $affected));
        }

        return $affected;
    }

    /**
     * Hard-delete conversations that are archived or marked as deleted and
     * have not changed for the given number of days.
     */
    private function deleteOldArchivedConversations(OutputInterface $output, int $deleteAfterDays): int
    {
        if ($deleteAfterDays <= 0) {
            return 0;
        }

        $cutoff     = time() - ($deleteAfterDays * 86400);
        $connection = $this->connectionPool->getConnectionForTable(self::TABLE);
        $affected   = 0;
        $lastUid    = 0;

        do {
            $conversations = $this->findConversationsToDelete($cutoff, $lastUid);
            foreach ($conversations as $conversation) {
                $lastUid = $conversation->getUid();
                if ($this->endRunsOf($conversation)) {
                    // Not one that changed since it was read.
                    $affected += $connection->delete(self::TABLE, ['uid' => $lastUid, 'tstamp' => $conversation->getTstamp()]);
                }
            }
        } while (count($conversations) === self::DELETE_CHUNK_SIZE);

        if ($affected > 0) {
            $output->writeln(sprintf('<comment>Deleted %d old archived conversation(s)</comment>', $affected));
        }

        return $affected;
    }

    /**
     * @return list<Conversation> with the columns the deletion reads, by uid
     */
    private function findConversationsToDelete(int $cutoff, int $afterUid): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder->getRestrictions()->removeAll();

        $rows = $queryBuilder
            ->select('uid', 'tstamp', 'approval_run_uuid', 'last_run_uuid', 'run_record')
            ->from(self::TABLE)
            ->where(
                $queryBuilder->expr()->or(
                    $queryBuilder->expr()->eq('archived', $queryBuilder->createNamedParameter(1, Connection::PARAM_INT)),
                    $queryBuilder->expr()->eq('deleted', $queryBuilder->createNamedParameter(1, Connection::PARAM_INT)),
                ),
                $queryBuilder->expr()->lt('tstamp', $queryBuilder->createNamedParameter($cutoff, Connection::PARAM_INT)),
                $queryBuilder->expr()->gt('uid', $queryBuilder->createNamedParameter($afterUid, Connection::PARAM_INT)),
            )
            ->orderBy('uid')
            ->setMaxResults(self::DELETE_CHUNK_SIZE)
            ->executeQuery()
            ->fetchAllAssociative();

        return array_map(Conversation::fromRow(...), $rows);
    }

    /**
     * Delete each message and the instructions of a conversation when they
     * are older than the given number of days, also in a conversation that is
     * still in use. A run that has not finished holds the texts it was started
     * with, so it is ended first. When that is not certain, they stay until
     * the next clean-up.
     *
     * @return array{messages: int, instructions: int}
     */
    private function deleteOldMessages(int $days): array
    {
        $deleted = ['messages' => 0, 'instructions' => 0];
        if ($days <= 0) {
            return $deleted;
        }

        $cutoff  = time() - ($days * 86400);
        $lastUid = 0;

        do {
            $conversations = $this->conversations->findStartedBefore($cutoff, $lastUid, self::DELETE_CHUNK_SIZE);
            foreach ($conversations as $conversation) {
                $lastUid = $conversation->getUid();
                // It names the runs of the turns whose record goes.
                $asRead       = clone $conversation;
                $messages     = $conversation->deleteMessagesBefore($cutoff, $days);
                $instructions = (int) $conversation->deleteInstructionsBefore($cutoff, $days);
                if ($messages + $instructions === 0 || !$this->endRunsOf($asRead)) {
                    continue;
                }

                if ($conversation->cancelOpenStep()) {
                    // Later turns read that the step was withdrawn (ADR-030);
                    // the record stands before the line.
                    $conversation->appendRunRecord(RunRecord::withdrawn(), $conversation->getMessageCount() - 1);
                }

                if ($this->conversations->storeShortened($conversation, $asRead->getStatus())) {
                    $deleted['messages'] += $messages;
                    $deleted['instructions'] += $instructions;
                }
            }
        } while (count($conversations) === self::DELETE_CHUNK_SIZE);

        return $deleted;
    }

    /**
     * End the runs of a conversation in nr-llm before it is deleted. A run
     * that waits for an approval is offered in nr-llm's AI Tasks module too,
     * and approving it there would carry out a change whose conversation is
     * gone. nr-llm ends a run in any state that has not finished,
     * as `nrllm:agent:cancel` does, and leaves a finished one alone.
     *
     * True only when each run has ended or does not exist for sure. Otherwise
     * the conversation is kept for the next clean-up, because it is what names
     * the run. That is read from the repository: AgentRuntimeInterface::status()
     * answers null for a run it could not read, too.
     */
    private function endRunsOf(Conversation $conversation): bool
    {
        $actor = AiActorContext::serviceAccount('cli:ai-chat:cleanup', [ServiceAccountScope::AGENT_CANCEL]);
        $uuids = array_unique([...$conversation->getRunUuids(), $conversation->getLastRunUuid(), $conversation->getApprovalRunUuid()]);

        $open = [];
        foreach ($uuids as $uuid) {
            try {
                if ($uuid === '' || $this->agentRuntime->cancel($actor, $uuid)) {
                    continue;
                }

                $run = $this->agentRunRepository->findByUuid($uuid);
                if ($run instanceof AgentRun && AgentRunStatus::tryFrom($run->status)?->isTerminal() !== true) {
                    $open[$uuid] = $run->status;
                }
            } catch (Throwable $exception) {
                $open[$uuid] = $exception->getMessage();
            }
        }

        if ($open === []) {
            return true;
        }

        $this->logger->warning('Nothing was deleted from an old conversation: a run it names may still be open', [
            'conversation' => $conversation->getUid(),
            'runs'         => $open,
        ]);

        return false;
    }

    /**
     * The messages of a deleted conversation live in their own table
     * (ADR-016) and go with it. Removed as orphans on every run rather than by
     * the deletion's criteria, so a conversation deleted any other way leaves
     * nothing behind either. Only rows older than an hour: under READ
     * COMMITTED the subquery may not yet see a conversation whose first
     * messages are being written in the same moment.
     */
    private function deleteOrphanedMessages(): void
    {
        $this->connectionPool->getConnectionForTable(self::MESSAGE_TABLE)->executeStatement(
            'DELETE FROM ' . self::MESSAGE_TABLE
            . ' WHERE crdate < ? AND conversation NOT IN (SELECT uid FROM ' . self::TABLE . ')',
            [time() - self::ORPHAN_MIN_AGE_SECONDS],
        );
    }

    /**
     * What the guided-state tools wrote for a run is taken over and deleted
     * when the run returns to the chat (ADR-020). A run that never does — one
     * started outside the chat, or one that died before it returned — leaves
     * its row; after a day nothing will take it over any more.
     */
    private function deleteStaleRunState(): void
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::RUN_STATE_TABLE);
        $queryBuilder->delete(self::RUN_STATE_TABLE)
            ->where($queryBuilder->expr()->lt('tstamp', $queryBuilder->createNamedParameter(time() - self::RUN_STATE_MAX_AGE_SECONDS, Connection::PARAM_INT)))
            ->executeStatement();
    }
}

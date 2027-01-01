<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service\Assistant;

use Closure;
use Doctrine\DBAL\Exception as DatabaseException;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

/**
 * Keeps what a dashboard widget counted in the cache DescriptionTour::CACHE,
 * per user, workspace, groups and rights, for at most five minutes
 * (ext_localconf.php). Each widget is rendered in a request of its own, so a
 * count two widgets show is read once.
 *
 * Where the cache cannot be read or written (its tables are missing when a
 * deploy skipped `extension:setup`), the count is read directly and the
 * failure logged, once per widget request. Without a user nothing is kept.
 */
final readonly class DashboardCountCache
{
    public function __construct(
        private FrontendInterface $cache,
        private ?LoggerInterface $logger = null,
    ) {}

    /**
     * @template T
     *
     * @param string       $name  what is counted, the start of the entry's key
     * @param list<string> $tags  what drops the entry when it is written (DashboardCountInvalidation)
     * @param Closure(): T $count
     *
     * @return T
     */
    public function remember(string $name, array $tags, Closure $count): mixed
    {
        $key = $this->key($name);
        if ($key === null) {
            return $count();
        }

        try {
            $cached = $this->cache->get($key);
        } catch (DatabaseException $exception) {
            $this->failed($exception);

            return $count();
        }

        if (is_array($cached) && array_key_exists('summary', $cached)) {
            /** @var T $summary */
            $summary = $cached['summary'];

            return $summary;
        }

        $summary = $count();
        try {
            $this->cache->set($key, ['summary' => $summary], $tags);
        } catch (DatabaseException $exception) {
            $this->failed($exception);
        }

        return $summary;
    }

    private function failed(DatabaseException $exception): void
    {
        $this->logger?->warning('The dashboard cache "{cache}" is not usable, the page count is read directly. Run "typo3 extension:setup" to create its tables.', [
            'cache'     => DescriptionTour::CACHE,
            'exception' => $exception,
        ]);
    }

    /** What a count depends on besides the records: who, where, and what they may do. Null without a user. */
    private function key(string $name): ?string
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        if (!$user instanceof BackendUserAuthentication || !is_array($user->user)) {
            return null;
        }

        return $name . '_' . hash('xxh128', (string) json_encode([
            $user->user['uid'] ?? 0,
            $user->workspace,
            $user->isAdmin(),
            $user->userGroupsUID,
            $user->groupData['allowed_languages'] ?? '',
            $user->groupData['webmounts'] ?? '',
            $user->groupData['tables_modify'] ?? '',
            $user->groupData['non_exclude_fields'] ?? '',
            $user->groupData['explicit_allowdeny'] ?? '',
        ]));
    }
}

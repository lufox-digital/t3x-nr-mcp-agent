<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service\Assistant;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Backend\Module\ModuleInterface;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Registry;
use TYPO3\CMS\Redirects\Command\CheckIntegrityCommand;
use TYPO3\CMS\Redirects\Repository\Demand;
use TYPO3\CMS\Redirects\Repository\RedirectRepository;
use TYPO3\CMS\Redirects\Utility\RedirectConflict;

/**
 * The redirects TYPO3's integrity check marked with a conflict, as "Check
 * website" shows them (ADR-037): a redirect whose source is the address of a
 * page, and in TYPO3 14 one that another redirect always precedes. The check
 * is the command `redirects:checkintegrity`; nothing is checked here, and the
 * check does not look at whether a target still exists.
 *
 * The list is the redirects module, filtered by one kind of conflict, which is
 * all its filter can do. So the number is that of the most frequent kind, and
 * "elsewhere" is how many redirects have another one. The module's own
 * repository counts, so the number is the length of its list for this user:
 * their source hosts, and targets they may see. It is kept for the dashboard
 * (DashboardCountCache), as the repository reads every redirect of an editor's
 * hosts; the check itself writes past DataHandler, so its marks show at the end
 * of its run, or within five minutes.
 *
 * Null where EXT:redirects is not installed, or the user may not open the
 * module or read its table.
 */
readonly class RedirectConflicts
{
    /** The module in 13.4, and its alias in 14.3. */
    private const MODULE = 'site_redirects';

    /** The tag DataHandler's cache clearing and DashboardCountInvalidation flush when a redirect is written. */
    public const CACHE_TAG = 'sys_redirect';

    /** Where the check keeps the time of its last run. */
    private const REGISTRY = 'tx_redirects';

    public function __construct(
        private ModuleProvider $modules,
        private UriBuilder $uriBuilder,
        private Registry $registry,
        private FrontendInterface $cache,
        private ?RedirectRepository $redirects = null,
        private ?LoggerInterface $logger = null,
    ) {}

    /**
     * "kind" is TYPO3's label of the conflict, "checked" when the check last
     * ran to its end, 0 when that is not known.
     *
     * @return array{count: int, elsewhere: int, kind: string, checked: int, uri: string}|null
     */
    public function summary(): ?array
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        if (!$this->redirects instanceof RedirectRepository || !$user instanceof BackendUserAuthentication || !$user->check('tables_select', 'sys_redirect')) {
            return null;
        }

        // Its own name goes into the link: TYPO3 refuses a token made for an alias.
        $module = $this->modules->getModule(self::MODULE, $user);
        if (!$module instanceof ModuleInterface) {
            return null;
        }

        $checked = $this->registry->get(self::REGISTRY, CheckIntegrityCommand::REGISTRY_KEY_LAST_TIMESTAMP_CHECK_INTEGRITY, 0);
        $checked = is_numeric($checked) ? (int) $checked : 0;

        $redirects = $this->redirects;
        // The time is part of the name: a number never stands next to the time of a later check.
        $conflicts = (new DashboardCountCache($this->cache, $this->logger))->remember(
            'redirects_' . $checked,
            [DescriptionTour::CACHE_TAG, self::CACHE_TAG],
            fn (): array => $this->conflicts($redirects),
        );
        $counts = array_column($conflicts, 'count');
        $count  = $counts === [] ? 0 : max($counts);
        $kind   = (string) array_search($count, array_column($conflicts, 'count', 'kind'), true);
        $labels = array_column($conflicts, 'label', 'kind');

        return [
            'count'     => $count,
            'elsewhere' => array_sum($counts) - $count,
            'kind'      => $count === 0 ? '' : ($labels[$kind] ?? ''),
            'checked'   => $checked,
            'uri'       => $count === 0 ? '' : (string) $this->uriBuilder->buildUriFromRoute($module->getIdentifier(), ['demand' => ['integrity_status' => $kind]]),
        ];
    }

    /**
     * Every kind of conflict the user's redirects have, with TYPO3's label of
     * it and how many redirects the module lists for it.
     *
     * @return list<array{kind: string, label: string, count: int}>
     */
    private function conflicts(RedirectRepository $redirects): array
    {
        $conflicts = [];
        foreach ($redirects->findIntegrityStatusCodes() as $kind => $label) {
            if ($kind !== RedirectConflict::NO_CONFLICT) {
                $conflicts[] = [
                    'kind'  => (string) $kind,
                    'label' => is_string($label) ? $label : '',
                    'count' => $this->countOf($redirects, (string) $kind),
                ];
            }
        }

        return $conflicts;
    }

    /** TYPO3 before 13.4.23 has the method under the name countRedirectsByByDemand() only. */
    private function countOf(RedirectRepository $redirects, string $kind): int
    {
        $demand = new Demand(integrityStatus: $kind);
        if (method_exists($redirects, 'countRedirectsByByDemand')) {
            $count = $redirects->countRedirectsByByDemand($demand);

            return is_int($count) ? $count : 0;
        }

        return $redirects->countRedirectsByDemand($demand);
    }
}

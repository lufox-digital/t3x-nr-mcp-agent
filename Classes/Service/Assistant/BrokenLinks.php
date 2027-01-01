<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service\Assistant;

use Netresearch\NrMcpAgent\Domain\Repository\BrokenLinkCountRepository;
use Netresearch\NrMcpAgent\Domain\Repository\PageTreeRepository;
use TYPO3\CMS\Backend\Module\ModuleInterface;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Linkvalidator\Linktype\LinktypeRegistry;

/**
 * The broken links TYPO3's link check (EXT:linkvalidator) found, as the
 * dashboard shows them: a number, and the list behind it. The list is
 * linkvalidator's module, because no tool of the chat reads its table.
 *
 * Nothing is checked here. The check runs in linkvalidator's scheduler task
 * or its module, and stores only what is broken: a link that works leaves no
 * row, and neither does the check itself. So an empty table means "never
 * checked" as well as "nothing broken", and a count of 0 must not be shown
 * as a success.
 *
 * The number equals the module's list: the same rows, for the same user, with
 * the module's own settings (Page TSconfig mod.linkvalidator of the page it
 * is opened on). The module lists one page and everything below it, so the
 * number is that of one start page (StartPages), the one with the most broken
 * links; what the user's other start pages hold beyond it is "elsewhere".
 *
 * Null, so nothing to show, where linkvalidator is not installed or the user
 * may not open its module, which works in the live workspace only.
 */
readonly class BrokenLinks
{
    /** The module in 13.4, and its alias in 14.3. */
    private const MODULE = 'web_linkvalidator';

    /** The module's value for "infinite" depth. */
    private const ALL_LEVELS = '999';

    public function __construct(
        private BrokenLinkCountRepository $links,
        private PageTreeRepository $pages,
        private ModuleProvider $modules,
        private UriBuilder $uriBuilder,
        private TcaSchemaFactory $schemas,
        private ?LinktypeRegistry $linkTypes = null,
    ) {}

    /**
     * "checked" is the time of the oldest check among the links counted: each
     * of them was broken then or later. "uri" and "post" open the list.
     *
     * @return array{count: int, elsewhere: int, page: string, checked: int, uri: string, post: array<string, string>}|null
     */
    public function summary(): ?array
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        if (!$this->linkTypes instanceof LinktypeRegistry || !$user instanceof BackendUserAuthentication) {
            return null;
        }

        // Its own name goes into the link: TYPO3 refuses a token made for an alias.
        $module = $this->modules->getModule(self::MODULE, $user);
        if (!$module instanceof ModuleInterface) {
            return null;
        }

        $linkTypes = array_values(array_filter($this->linkTypes->getIdentifiers(), is_string(...)));
        $all       = $this->links->countByPage($linkTypes, null);
        $starts    = new StartPages($this->pages->findWithAncestors(array_column($all, 'page'), $user), $user);
        $byFields  = [];
        $best      = 0;
        $counts    = [];
        $checked   = [];
        $total     = [];
        foreach ($starts->all() as $start) {
            $settings        = $this->settings($start);
            $fields          = $this->searchFields($settings);
            $withHidden      = (bool) ($settings['checkhidden'] ?? false);
            $rows            = $user->isAdmin() ? $all : $byFields[serialize($fields)] ??= $this->links->countByPage($linkTypes, $fields);
            $listed          = array_filter($rows, fn (array $row): bool => $this->isListed($row) && $starts->lists($start, $row['page'], $withHidden));
            $counts[$start]  = array_sum(array_column($listed, 'count'));
            $checked[$start] = $listed === [] ? 0 : min(array_column($listed, 'checked'));
            foreach ($listed as $row) {
                $total[$row['table'] . ':' . $row['field'] . ':' . $row['page']] = $row['count'];
            }

            if ($counts[$start] > ($counts[$best] ?? 0)) {
                $best = $start;
            }
        }

        $count = $counts[$best] ?? 0;

        return [
            'count'     => $count,
            'elsewhere' => array_sum($total) - $count,
            'page'      => $starts->title($best),
            'checked'   => $checked[$best] ?? 0,
            'uri'       => $count === 0 ? '' : (string) $this->uriBuilder->buildUriFromRoute($module->getIdentifier(), ['id' => $best]),
            'post'      => $count === 0 ? [] : $this->filter($linkTypes),
        ];
    }

    /**
     * The module's own filter form, set to every level and every link type.
     * The types can only be sent by POST, and in TYPO3 13.4 the module lists
     * nothing for a user who has not chosen any.
     *
     * @param list<string> $linkTypes
     *
     * @return array<string, string>
     */
    private function filter(array $linkTypes): array
    {
        $fields = ['report_values' => '1', 'report_search_levels' => self::ALL_LEVELS];
        foreach ($linkTypes as $linkType) {
            $fields['report_SET[' . $linkType . ']'] = '1';
        }

        return $fields;
    }

    /**
     * The module leaves out links in a table or field the TCA does not have.
     *
     * @param array{table: string, field: string, page: int, count: int, checked: int} $row
     */
    private function isListed(array $row): bool
    {
        return $this->schemas->has($row['table']) && $this->schemas->get($row['table'])->hasField($row['field']);
    }

    /**
     * Page TSconfig mod.linkvalidator of the page.
     *
     * @return array<mixed>
     */
    private function settings(int $page): array
    {
        $module   = BackendUtility::getPagesTSconfig($page)['mod.'] ?? null;
        $settings = is_array($module) ? ($module['linkvalidator.'] ?? null) : null;

        return is_array($settings) ? $settings : [];
    }

    /**
     * @param array<mixed> $settings
     *
     * @return array<string, list<string>>
     */
    private function searchFields(array $settings): array
    {
        $configured = $settings['searchFields.'] ?? null;
        $fields     = [];
        foreach (is_array($configured) ? $configured : [] as $table => $list) {
            if (is_string($list)) {
                $fields[(string) $table] = GeneralUtility::trimExplode(',', $list, true);
            }
        }

        return $fields;
    }
}

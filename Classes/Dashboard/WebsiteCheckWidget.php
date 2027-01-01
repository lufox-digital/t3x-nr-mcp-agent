<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Dashboard;

use Netresearch\NrMcpAgent\Backend\ToolbarItems\ChatToolbarItem;
use Netresearch\NrMcpAgent\Service\AltText\MissingAltTextList;
use Netresearch\NrMcpAgent\Service\Assistant\BrokenLinks;
use Netresearch\NrMcpAgent\Service\Assistant\ChatStartUriBuilder;
use Netresearch\NrMcpAgent\Service\Assistant\DescriptionTour;
use Netresearch\NrMcpAgent\Service\Assistant\MissingTranslations;
use Netresearch\NrMcpAgent\Service\Assistant\PageCheckList;
use Netresearch\NrMcpAgent\Service\Assistant\PageChecks;
use Netresearch\NrMcpAgent\Service\Assistant\RedirectConflicts;
use TYPO3\CMS\Backend\View\BackendViewFactory;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Dashboard\Widgets\WidgetConfigurationInterface;

/**
 * "Website prüfen": the site-wide checks, one row each.
 * - "Fehlende Alt-Texte" (ADR-026), always listed, also when nothing is open:
 *   the list then says that every image has an alt text. Site-wide: it opens
 *   the list.
 * - "Seiten ohne Meta Description", listed while a page version the user may
 *   fix lacks one and the SEO tour is available to them (DescriptionTour):
 *   it starts the tour on the most recently changed of them, beside the page
 *   module (chat-start.js), as the tile in "Recommended for your website"
 *   does.
 * - "Broken Links", listed while TYPO3's link check has stored one the user
 *   may edit, with the number and the list of that tile (BrokenLinks).
 * - "Fehlende Übersetzungen", listed while a page lacks a version in a
 *   language of its site (MissingTranslations, which defines it): it opens
 *   the localization overview.
 * - "Veraltete Inhalte", "Formulare mit Auffälligkeiten" and "SEO-Probleme"
 *   (PageChecks, which defines them, ADR-037), each listed while it finds
 *   something: they open the list of this extension (PageCheckList).
 * - "Redirects", listed while TYPO3's integrity check has marked one with a
 *   conflict (RedirectConflicts): it opens the redirects module.
 */
final class WebsiteCheckWidget extends AssistantListWidget
{
    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        WidgetConfigurationInterface $configuration,
        BackendViewFactory $backendViewFactory,
        private readonly ChatToolbarItem $chatAccess,
        private readonly MissingAltTextList $altTexts,
        private readonly ChatStartUriBuilder $chatStart,
        private readonly ?DescriptionTour $descriptions = null,
        private readonly ?BrokenLinks $brokenLinks = null,
        private readonly ?MissingTranslations $translations = null,
        private readonly ?PageChecks $pageChecks = null,
        private readonly ?PageCheckList $pageCheckList = null,
        private readonly ?RedirectConflicts $redirects = null,
        array $options = [],
    ) {
        parent::__construct($configuration, $backendViewFactory, $options);
    }

    protected function templateName(): string
    {
        return 'Widget/WebsiteCheckWidget';
    }

    /**
     * @return array{available: bool, checks: list<array{label: string, uri: string, start: array{skill: string, page: int, language: int}|null, secondary?: string, post?: array<string, string>}>}
     */
    public function templateVariables(): array
    {
        if (!$this->chatAccess->checkAccess()) {
            return ['available' => false, 'checks' => []];
        }

        $checks = [['label' => 'websiteCheck.altTexts', 'uri' => $this->altTexts->uri(), 'start' => null]];
        $start  = ($this->descriptions?->summary() ?? ['start' => null])['start'];
        if ($start !== null) {
            $checks[] = [
                'label' => 'websiteCheck.descriptions',
                'uri'   => $this->chatStart->build($start['skill'], $start['pageUid'], $start['languageUid']),
                'start' => ['skill' => $start['skill'], 'page' => $start['pageUid'], 'language' => $start['languageUid']],
            ];
        }

        $links = $this->brokenLinks?->summary();
        if ($links !== null && $links['count'] > 0) {
            $checks[] = [
                'label'     => 'brokenLinks.label',
                'uri'       => $links['uri'],
                'start'     => null,
                'secondary' => sprintf($this->label('websiteCheck.found'), $links['count']) . ' ' . $this->where($links['page'], $links['elsewhere']) . $this->checkedOn($links['checked']),
                'post'      => $links['post'],
            ];
        }

        $translations = $this->translations?->summary();
        if ($translations !== null && $translations['count'] > 0) {
            $checks[] = [
                'label'     => 'websiteCheck.translations',
                'uri'       => $translations['uri'],
                'start'     => null,
                'secondary' => trim(sprintf($this->label('websiteCheck.found'), $translations['count']) . ' ' . $this->where($translations['page'], $translations['elsewhere'])),
            ];
        }

        return ['available' => true, 'checks' => [...$checks, ...$this->pageChecks(), ...$this->redirects()]];
    }

    /**
     * The checks whose list this extension shows, each while it finds something.
     *
     * @return list<array{label: string, uri: string, start: null, secondary: string}>
     */
    private function pageChecks(): array
    {
        if (!$this->pageChecks instanceof PageChecks || !$this->pageCheckList instanceof PageCheckList) {
            return [];
        }

        $rows = [];
        foreach ([PageChecks::OUTDATED, PageChecks::FORMS, PageChecks::SEO] as $check) {
            $count = $this->pageChecks->count($check) ?? 0;
            if ($count > 0) {
                $detail = $check === PageChecks::OUTDATED ? $this->months('outdated.detail', $this->pageChecks->months()) : $this->label('websiteCheck.' . $check . '.detail');
                $rows[] = [
                    'label'     => 'websiteCheck.' . $check,
                    'uri'       => $this->pageCheckList->uri($check),
                    'start'     => null,
                    'secondary' => sprintf($this->label('websiteCheck.found'), $count) . ' ' . $detail,
                ];
            }
        }

        return $rows;
    }

    /**
     * @return list<array{label: string, uri: string, start: null, secondary: string}>
     */
    private function redirects(): array
    {
        $redirects = $this->redirects?->summary();
        if ($redirects === null || $redirects['count'] === 0) {
            return [];
        }

        $details = [
            sprintf($this->label('websiteCheck.found'), $redirects['count']),
            sprintf($this->label('websiteCheck.redirects.kind'), $this->translated($redirects['kind'])),
            $redirects['elsewhere'] > 0 ? sprintf($this->label('websiteCheck.redirects.elsewhere'), $redirects['elsewhere']) : '',
            $redirects['checked'] > 0 ? $this->checkedOn($redirects['checked']) : '',
        ];

        return [[
            'label'     => 'websiteCheck.redirects',
            'uri'       => $redirects['uri'],
            'start'     => null,
            'secondary' => implode(' ', array_filter($details, static fn (string $detail): bool => $detail !== '')),
        ]];
    }

    /** TYPO3's own label, in the editor's language. */
    private function translated(string $label): string
    {
        $language = $GLOBALS['LANG'] ?? null;

        return $language instanceof LanguageService ? $language->sL($label) : $label;
    }
}

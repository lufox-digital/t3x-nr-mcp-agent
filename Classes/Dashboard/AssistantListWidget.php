<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Dashboard;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Page\JavaScriptModuleInstruction;
use TYPO3\CMS\Dashboard\Widgets\AdditionalCssInterface;
use TYPO3\CMS\Dashboard\Widgets\JavaScriptInterface;

/**
 * An assistant widget whose actions start the chat: rows with a chevron,
 * number tiles, a button grid (assistant-widgets.css), and links that open
 * the chat beside the page module where the panel is available
 * (chat-start.js).
 */
abstract class AssistantListWidget extends AbstractAssistantWidget implements JavaScriptInterface, AdditionalCssInterface
{
    private const LL = 'LLL:EXT:nr_mcp_agent/Resources/Private/Language/locallang_dashboard.xlf:';

    /**
     * @return list<JavaScriptModuleInstruction>
     */
    public function getJavaScriptModuleInstructions(): array
    {
        return [JavaScriptModuleInstruction::create('@netresearch/nr-mcp-agent/chat-start.js')];
    }

    /**
     * @return list<string>
     */
    public function getCssFiles(): array
    {
        return ['EXT:nr_mcp_agent/Resources/Public/Css/assistant-widgets.css'];
    }

    /**
     * Which part of the page tree a number is for, with a space after it;
     * empty where no other part holds any of what it counts.
     */
    protected function where(string $page, int $elsewhere): string
    {
        if ($elsewhere === 0) {
            return '';
        }

        return sprintf($this->label('tile.elsewhere'), $page !== '' ? $page : $this->label('page.untitled'), $elsewhere) . ' ';
    }

    /** The age of TYPO3's own check behind a number. */
    protected function checkedOn(int $time): string
    {
        return sprintf($this->label('brokenLinks.asOf'), BackendUtility::datetime($time));
    }

    /** A text with the number of months after which content counts as outdated; one month has its own form. */
    protected function months(string $key, int $months): string
    {
        return $months === 1 ? $this->label($key . 'One') : sprintf($this->label($key), $months);
    }

    protected function label(string $key): string
    {
        $language = $GLOBALS['LANG'] ?? null;
        $label    = $language instanceof LanguageService ? $language->sL(self::LL . $key) : '';

        return $label !== '' ? $label : $key;
    }
}

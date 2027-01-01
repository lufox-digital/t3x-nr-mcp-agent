<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Controller;

use Netresearch\NrMcpAgent\Backend\ToolbarItems\ChatToolbarItem;
use Netresearch\NrMcpAgent\Service\Assistant\PageCheckList;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Page\PageRenderer;

/**
 * The list of a site-wide check (ADR-037), a page of the AI assistant's
 * module: outdated content, forms with problems, or SEO problems. It is
 * behind the same gate as the chat and its dashboard widgets
 * (ChatToolbarItem::checkAccess(), ADR-009), and reads the pages when it
 * opens.
 *
 * Query parameters: `check`, which one (PageChecks), and `page`, the page of
 * the list.
 */
final readonly class PageCheckController
{
    public function __construct(
        private ModuleTemplateFactory $moduleTemplateFactory,
        private PageRenderer $pageRenderer,
        private ChatToolbarItem $chatAccess,
        private PageCheckList $list,
    ) {}

    public function listAction(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $check = is_string($query['check'] ?? null) ? $query['check'] : '';
        $page  = is_numeric($query['page'] ?? null) ? (int) $query['page'] : 1;
        $view  = $this->moduleTemplateFactory->create($request);
        $title = $this->list->title($check);
        $view->setTitle($title);

        $available = $this->chatAccess->checkAccess();
        if ($available) {
            $this->pageRenderer->loadJavaScriptModule('@netresearch/nr-mcp-agent/chat-start.js');
        }

        $view->assignMultiple([
            'available' => $available,
            'title'     => $title,
            'list'      => $available ? $this->list->build($check, $page) : null,
        ]);

        return $view->renderResponse('PageCheck/List');
    }
}

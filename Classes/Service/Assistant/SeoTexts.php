<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service\Assistant;

/**
 * What the SEO check (PageChecks) keeps of a page version while it compares
 * all of them: an object, which needs a fraction of an array's memory.
 */
final readonly class SeoTexts
{
    /**
     * @param string $pageTitle      the title in the page tree
     * @param string $title          the title the website shows, the SEO title where one is set; empty where it is not looked at
     * @param string $description    the meta description; empty where the user may not write it
     * @param bool   $titleCounts    whether the title is looked at for this user
     * @param string $titleKey       the same for page versions that share the title; empty where it is not compared
     * @param string $descriptionKey the same for page versions that share the description; empty where it is not compared
     */
    public function __construct(
        public int $pageUid,
        public int $languageUid,
        public int $site,
        public string $pageTitle,
        public string $title,
        public string $description,
        public bool $titleCounts,
        public string $titleKey,
        public string $descriptionKey,
    ) {}
}

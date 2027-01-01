<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service\Assistant;

use Netresearch\NrMcpAgent\Domain\Repository\MissingDescriptionRepository;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

/**
 * The page versions without a meta description, and where the SEO tour
 * starts on them: what "Recommended for your website" and "Check website"
 * show. Null where the user may not write a meta description
 * (MissingDescriptionRepository::summary()) or the SEO tour is not available
 * to them (it has no title, or the chat's catalogue does not resolve it for
 * them): the dashboard then has nothing to offer for them.
 *
 * The count is kept in the cache CACHE (DashboardCountCache).
 * DashboardCountInvalidation drops it whenever DataHandler writes a page, so
 * an editor's own change shows on the next dashboard; a change of permissions
 * shows within five minutes.
 */
final readonly class DescriptionTour
{
    /** The tour that writes meta descriptions. */
    public const SKILL = 'seo-optimieren';

    /** The cache the counts are kept in. */
    public const CACHE = 'nrmcpagent_dashboard';

    /** The tag every count carries: DataHandler's page cache clearing flushes it for live pages, DashboardCountInvalidation for every page write. */
    public const CACHE_TAG = 'pages';

    public function __construct(
        private MissingDescriptionRepository $descriptions,
        private SkillLabels $labels,
        private SkillResolverInterface $resolver,
        private FrontendInterface $cache,
        private ?LoggerInterface $logger = null,
    ) {}

    /**
     * @return array{count: int, translations: int, start: array{skill: string, pageUid: int, languageUid: int, title: string}|null}|null
     */
    public function summary(): ?array
    {
        $skill = $this->labels->title(self::SKILL) === null ? null : $this->resolver->resolve(self::SKILL);
        if ($skill === null) {
            return null;
        }

        $summary = (new DashboardCountCache($this->cache, $this->logger))->remember('descriptions', [self::CACHE_TAG], $this->descriptions->summary(...));
        if ($summary === null) {
            return null;
        }

        $first = $summary['first'];

        return [
            'count'        => $summary['count'],
            'translations' => $summary['translations'],
            'start'        => $first === null ? null : ['skill' => $skill, 'pageUid' => $first['pageUid'], 'languageUid' => $first['languageUid'], 'title' => $first['title']],
        ];
    }
}

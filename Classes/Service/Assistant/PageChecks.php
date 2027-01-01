<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service\Assistant;

use DateTimeImmutable;
use InvalidArgumentException;
use Netresearch\NrMcpAgent\Configuration\ExtensionConfiguration;
use Netresearch\NrMcpAgent\Domain\Repository\EditablePageRepository;
use Netresearch\NrMcpAgent\Domain\Repository\PageContentRepository;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * The site-wide checks whose list this extension shows itself (ADR-037):
 * outdated content, forms with problems and SEO problems. Each looks at the
 * page versions the website shows and the user may edit
 * (EditablePageRepository); the number on the dashboard is the number of rows
 * in the list (PageCheckList).
 *
 * Outdated: neither the page version nor a content element on it, in its
 * language or for all languages, was changed within the last
 * `outdatedContentMonths`. Where the site falls back to the default language
 * (fallback type "fallback"), the elements of that language without a visible
 * translation count for the translated page too, as it shows them. Fallbacks to
 * another language are not followed. A page whose time of change is unknown (0)
 * is left out.
 *
 * Forms: a visible form element (EXT:form) that names no form, or one that
 * does not exist (FormDefinitions). The visitor gets no form there. An
 * element in a further language is left out where the website does not show it,
 * such as a translation whose original is hidden (isShown()).
 *
 * SEO: a page version without a title, or whose title or meta description
 * another page version of the same site and language has too, compared without
 * regard to case and repeated spaces. The title is the SEO title (EXT:seo)
 * where one is set, as in the frontend; for a user who may not write that
 * field, the title of such a page is not looked at. Pages outside every site
 * are not compared. Pages that search engines are told to
 * leave out (`no_index`) or to attribute to another address
 * (`canonical_link`) are not looked at. Only pages the user may edit are
 * compared, so nothing about another page is given away. A missing meta
 * description is a check of its own (DescriptionTour).
 *
 * A check is null for a user who could not fix what it finds.
 *
 * @phpstan-import-type PageVersion from EditablePageRepository
 *
 * @phpstan-type Problem array{text: string, uses: int}
 * @phpstan-type Finding array{pageUid: int, languageUid: int, title: string, changed: int, element: int, header: string, problems: array<string, Problem>}
 */
readonly class PageChecks
{
    public const OUTDATED = 'outdated';

    public const FORMS = 'forms';

    public const SEO = 'seo';

    /** Keys of a finding's "problems". "text" is the shared title or description as the page has it, or the name of the form; "uses" is how many page versions share it. */
    public const TITLE_MISSING = 'titleMissing';

    public const TITLE_SHARED = 'titleShared';

    public const DESCRIPTION_SHARED = 'descriptionShared';

    public const FORM_NONE = 'formNone';

    public const FORM_MISSING = 'formMissing';

    /** The tag DataHandler's cache clearing and DashboardCountInvalidation flush when a content element is written. */
    public const CONTENT_TAG = 'tt_content';

    public function __construct(
        private EditablePageRepository $pages,
        private PageContentRepository $content,
        private FormDefinitions $forms,
        private SiteFinder $siteFinder,
        private ExtensionConfiguration $configuration,
        private TcaSchemaFactory $schemas,
        private Context $context,
        private FrontendInterface $cache,
        private ?LoggerInterface $logger = null,
    ) {}

    /** After how many months without a change content counts as outdated; 0 when the check is switched off. */
    public function months(): int
    {
        return $this->configuration->getOutdatedContentMonths();
    }

    /**
     * How many rows the check's list has, kept for the dashboard
     * (DashboardCountCache); null where the check is not available.
     */
    public function count(string $check): ?int
    {
        return (new DashboardCountCache($this->cache, $this->logger))->remember(
            'check_' . $check . '_' . $this->months(),
            [DescriptionTour::CACHE_TAG, self::CONTENT_TAG],
            function () use ($check): ?int {
                $findings = $this->findings($check);

                return $findings === null ? null : count($findings);
            },
        );
    }

    /**
     * What the check finds now, in the order of its list; null where it is
     * not available to the user.
     *
     * @return list<Finding>|null
     */
    public function findings(string $check): ?array
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        // A workspace below 0 is none: the user may work in no workspace.
        if (!$user instanceof BackendUserAuthentication || $user->workspace < 0) {
            return null;
        }

        return match ($check) {
            self::OUTDATED => $this->outdated($user),
            self::FORMS    => $this->brokenForms($user),
            self::SEO      => $this->seoProblems($user),
            default        => null,
        };
    }

    /**
     * The longest unchanged first.
     *
     * @return list<Finding>|null
     */
    private function outdated(BackendUserAuthentication $user): ?array
    {
        $months = $this->months();
        if ($months === 0 || !$user->check('tables_modify', 'tt_content')) {
            return null;
        }

        $now      = $this->int($this->context->getPropertyFromAspect('date', 'timestamp', 0));
        $limit    = $this->monthsBefore($now, $months);
        $changes  = $this->content->findLastChanges($user->workspace);
        $findings = [];
        // "site:language" => whether the language falls back to the default language's content,
        // and language => page => the last change of what is shown in place of a translation.
        $fallsBack    = [];
        $untranslated = [];
        foreach ($this->pages->findVersions($user, Permission::CONTENT_EDIT) as $version) {
            $onPage  = $changes[$version['pageUid']] ?? [];
            $changed = max($this->int($version['row']['tstamp'] ?? 0), $onPage[$version['languageUid']] ?? 0, $onPage[-1] ?? 0);
            if ($fallsBack[$version['site'] . ':' . $version['languageUid']] ??= $this->fallbackType($version['site'], $version['languageUid']) === 'fallback') {
                $untranslated[$version['languageUid']] ??= $this->content->findLastUntranslatedChanges($version['languageUid'], $user->workspace);

                $changed = max($changed, $untranslated[$version['languageUid']][$version['pageUid']] ?? 0);
            }

            if ($changed > 0 && $changed < $limit) {
                $findings[] = $this->finding($version['pageUid'], $version['languageUid'], $version['row']['title'] ?? '', changed: $changed);
            }
        }

        usort($findings, static fn (array $a, array $b): int => [$a['changed'], $a['pageUid'], $a['languageUid']] <=> [$b['changed'], $b['pageUid'], $b['languageUid']]);

        return $findings;
    }

    /** The same time of day so many months before; on the last day of a month that has no such day. */
    private function monthsBefore(int $time, int $months): int
    {
        $now   = new DateTimeImmutable('@' . $time);
        $month = $now->modify('first day of -' . $months . ' months');

        return $month->setDate((int) $month->format('Y'), (int) $month->format('n'), min((int) $now->format('j'), (int) $month->format('t')))->getTimestamp();
    }

    /**
     * In the live workspace only: a form chosen in a draft is not read.
     *
     * @return list<Finding>|null
     */
    private function brokenForms(BackendUserAuthentication $user): ?array
    {
        if ($user->workspace !== 0
            || !$this->schemas->has('tt_content')
            || !$this->schemas->get('tt_content')->hasSubSchema(PageContentRepository::FORM_TYPE)
            || !$user->check('tables_modify', 'tt_content')
            || !$user->checkAuthMode('tt_content', 'CType', PageContentRepository::FORM_TYPE)
        ) {
            return null;
        }

        $elements = $this->content->findFormElements();
        $versions = [];
        foreach ($elements === [] ? [] : $this->pages->findVersions($user, Permission::CONTENT_EDIT) as $version) {
            $versions[$version['pageUid']][$version['languageUid']] = $version;
        }

        $findings = [];
        // Form => whether it is gone: many elements can show the same form.
        $missing = [];
        foreach ($elements as $element) {
            $version = $versions[$element['page']][max(0, $element['language'])] ?? null;
            if ($version === null
                || ($element['locked'] && !$user->isAdmin())
                || !$user->checkLanguageAccess($element['language'])
                || !$this->isShown($element, $this->fallbackType($version['site'], $version['languageUid']))
            ) {
                continue;
            }

            $form = $this->formOf($element['settings']);
            if ($form === '') {
                $findings[] = $this->finding($element['page'], $version['languageUid'], $version['row']['title'] ?? '', problems: [self::FORM_NONE => ['text' => '', 'uses' => 0]], element: $element['uid'], header: $element['header']);
            } elseif ($missing[$form] ??= $this->forms->isMissing($form)) {
                $findings[] = $this->finding($element['page'], $version['languageUid'], $version['row']['title'] ?? '', problems: [self::FORM_MISSING => ['text' => $form, 'uses' => 0]], element: $element['uid'], header: $element['header']);
            }
        }

        return $findings;
    }

    /**
     * Whether the website shows an element in its language, as the frontend
     * selects content for each fallback type of the language: "free" shows
     * every element of the language, the others a translation only with its
     * original. An element without one they show too, except "fallback" in
     * TYPO3 13.
     *
     * @param array{language: int, original: int, originalGone: bool, ...} $element
     */
    private function isShown(array $element, string $fallbackType): bool
    {
        if ($element['language'] <= 0 || !in_array($fallbackType, ['strict', 'fallback'], true)) {
            return true;
        }

        if ($element['original'] > 0) {
            return !$element['originalGone'];
        }

        return $fallbackType === 'strict' || (new Typo3Version())->getMajorVersion() >= 14;
    }

    /** How the site's language treats what is not translated; empty for the default language and outside every site. */
    private function fallbackType(int $site, int $language): string
    {
        try {
            return $language > 0 ? $this->siteFinder->getSiteByRootPageId($site)->getLanguageById($language)->getFallbackType() : '';
        } catch (SiteNotFoundException|InvalidArgumentException) {
            return '';
        }
    }

    /** The form a form element names, as stored in its FlexForm; empty for none. */
    private function formOf(string $settings): string
    {
        $data = $settings === '' ? [] : GeneralUtility::xml2array($settings);
        foreach (['data', 'sDEF', 'lDEF', 'settings.persistenceIdentifier', 'vDEF'] as $key) {
            $data = is_array($data) ? ($data[$key] ?? null) : null;
        }

        return is_scalar($data) ? trim((string) $data) : '';
    }

    /**
     * Page versions that share a title stand together.
     *
     * @return list<Finding>|null
     */
    private function seoProblems(BackendUserAuthentication $user): ?array
    {
        $seoTitles    = $this->mayWrite($user, 'seo_title');
        $titles       = $seoTitles || $this->mayWrite($user, 'title');
        $descriptions = $this->mayWrite($user, 'description');
        if (!$titles && !$descriptions) {
            return null;
        }

        $versions = $this->seoTexts($user, $titles, $seoTitles, $descriptions);
        // How many page versions have each title and each description.
        $titleUses       = array_count_values(array_column($versions, 'titleKey'));
        $descriptionUses = array_count_values(array_column($versions, 'descriptionKey'));
        $found           = [];
        foreach ($versions as $texts) {
            $problems = [];
            if ($texts->titleCounts && $texts->title === '') {
                $problems[self::TITLE_MISSING] = ['text' => '', 'uses' => 0];
            } elseif ($texts->titleKey !== '' && $titleUses[$texts->titleKey] > 1) {
                $problems[self::TITLE_SHARED] = ['text' => $texts->title, 'uses' => $titleUses[$texts->titleKey]];
            }

            if ($texts->descriptionKey !== '' && $descriptionUses[$texts->descriptionKey] > 1) {
                $problems[self::DESCRIPTION_SHARED] = ['text' => $texts->description, 'uses' => $descriptionUses[$texts->descriptionKey]];
            }

            if ($problems !== []) {
                $found[] = [
                    'order'   => [$texts->site, $texts->languageUid, mb_strtolower($texts->title), mb_strtolower($texts->description), $texts->pageUid],
                    'finding' => $this->finding($texts->pageUid, $texts->languageUid, $texts->pageTitle, problems: $problems),
                ];
            }
        }

        usort($found, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return array_column($found, 'finding');
    }

    /**
     * The texts of the page versions that search engines list. A text the user
     * may not write stays empty: it has no say in the order of the list either.
     *
     * @return list<SeoTexts>
     */
    private function seoTexts(BackendUserAuthentication $user, bool $titles, bool $seoTitles, bool $descriptions): array
    {
        $columns  = array_values(array_filter(['description', 'seo_title', 'no_index', 'canonical_link'], $this->hasField(...)));
        $versions = [];
        foreach ($this->pages->findVersions($user, Permission::PAGE_EDIT, $columns) as $version) {
            $row = $version['row'];
            if ((bool) ($row['no_index'] ?? false) || $this->text($row['canonical_link'] ?? '') !== '') {
                continue;
            }

            $seoTitle = $this->text($row['seo_title'] ?? '');
            // Who may not write the SEO title can neither read nor mend it.
            $titleCounts = $titles && ($seoTitle === '' || $seoTitles);
            $title       = $titleCounts ? $this->firstText($seoTitle, $row['title'] ?? '') : '';
            $description = $descriptions ? $this->text($row['description'] ?? '') : '';
            $versions[]  = new SeoTexts(
                $version['pageUid'],
                $version['languageUid'],
                $version['site'],
                is_scalar($row['title'] ?? null) ? (string) $row['title'] : '',
                $title,
                $description,
                $titleCounts,
                $this->comparable($version, $title),
                $this->comparable($version, $description),
            );
        }

        return $versions;
    }

    private function firstText(string $text, mixed $otherwise): string
    {
        return $text !== '' ? $text : $this->text($otherwise);
    }

    /** The user may change the page field: the table, and the field where the TCA makes it an excluded one. */
    private function mayWrite(BackendUserAuthentication $user, string $field): bool
    {
        return $this->hasField($field)
            && $user->check('tables_modify', 'pages')
            && (!$this->schemas->get('pages')->getField($field)->supportsAccessControl() || $user->check('non_exclude_fields', 'pages:' . $field));
    }

    private function hasField(string $field): bool
    {
        return $this->schemas->get('pages')->hasField($field);
    }

    /** A title or description without repeated spaces. */
    private function text(mixed $value): string
    {
        return is_scalar($value) ? trim(preg_replace('/\s+/u', ' ', (string) $value) ?? (string) $value) : '';
    }

    /**
     * The same for two page versions when they share the text: of one site and
     * language, without regard to case. Empty for no text, and outside every
     * site, where nothing says which pages are one website.
     *
     * @param PageVersion $version
     */
    private function comparable(array $version, string $text): string
    {
        return $text === '' || $version['site'] === 0 ? '' : hash('xxh128', $version['site'] . ':' . $version['languageUid'] . ':' . mb_strtolower($text), true);
    }

    /**
     * @param array<string, Problem> $problems
     *
     * @return Finding
     */
    private function finding(int $pageUid, int $languageUid, mixed $title, int $changed = 0, array $problems = [], int $element = 0, string $header = ''): array
    {
        return [
            'pageUid'     => $pageUid,
            'languageUid' => $languageUid,
            'title'       => is_scalar($title) ? (string) $title : '',
            'changed'     => $changed,
            'element'     => $element,
            'header'      => $header,
            'problems'    => $problems,
        ];
    }

    private function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}

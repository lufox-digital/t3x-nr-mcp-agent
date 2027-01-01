<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Unit\Service\Assistant;

use Netresearch\NrMcpAgent\Service\Assistant\StartPages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

/**
 * Tree: 1 › 2 (hidden) › 3, 1 › 4 (hidden with its subpages) › 5,
 * 1 › 6 (not readable) › 7, 1 › 8; 9 is a translation of 1, 10 a hidden
 * translation of 8; 11 and 12 are each other's parent; 20 is a second root
 * page.
 */
final class StartPagesTest extends TestCase
{
    /**
     * @param list<int> $mounts
     */
    private function startPages(bool $admin, array $mounts): StartPages
    {
        $user = $this->createMock(BackendUserAuthentication::class);
        $user->method('isAdmin')->willReturn($admin);
        $user->method('getWebmounts')->willReturn($mounts);
        $page = static fn (int $pid, bool $hidden = false, bool $extend = false, bool $readable = true, int $translationOf = 0): array => ['pid' => $pid, 'title' => 'Page', 'translationOf' => $translationOf, 'readable' => $readable, 'hidden' => $hidden, 'extendToSubpages' => $extend];

        return new StartPages([
            20 => $page(0),
            1  => $page(0),
            2  => $page(1, hidden: true),
            3  => $page(2),
            4  => $page(1, hidden: true, extend: true),
            5  => $page(4),
            6  => $page(1, readable: false),
            7  => $page(6),
            8  => $page(1),
            9  => $page(0, translationOf: 1),
            10 => $page(1, hidden: true, translationOf: 8),
            11 => $page(12),
            12 => $page(11),
        ], $user);
    }

    #[Test]
    public function aUserStartsAtTheirMountsAndAnAdministratorAtEveryRootPage(): void
    {
        self::assertSame([3, 8], $this->startPages(false, [8, 3, 99])->all());
        self::assertSame([1, 20], $this->startPages(false, [0])->all());
        self::assertSame([1, 20], $this->startPages(true, [])->all());
    }

    /**
     * @return iterable<string, array{int, int, bool, bool}>
     */
    public static function listed(): iterable
    {
        yield 'the start page itself' => [1, 1, true, true];
        yield 'a page below it' => [1, 8, true, true];
        yield 'its translation' => [1, 9, true, true];
        yield 'a hidden page' => [1, 2, false, true];
        yield 'below a page that hides only itself' => [1, 3, true, true];
        yield 'below a page that hides its subpages' => [1, 5, false, true];
        yield 'a hidden translation' => [8, 10, false, true];
        yield 'a page the user may not see' => [1, 6, false, false];
        yield 'below a page the user may not see' => [1, 7, false, false];
        yield 'below another start page' => [20, 8, false, false];
        yield 'the page above' => [8, 1, false, false];
        yield 'an unknown page' => [1, 99, false, false];
        yield 'a page whose parents form a circle' => [1, 11, false, false];
        yield 'on a start page whose parents form a circle' => [12, 8, false, false];
        yield 'on a hidden start page' => [2, 2, false, true];
        yield 'below a hidden start page' => [2, 3, false, true];
        yield 'on a start page whose parent hides its subpages' => [5, 5, false, true];
        yield 'on a start page whose parent hides only itself' => [3, 3, true, true];
        yield 'on a start page the user may not see' => [6, 7, false, false];
    }

    #[Test]
    #[DataProvider('listed')]
    public function theListHoldsWhatAModuleShowsBelowItsPage(int $start, int $uid, bool $listed, bool $withHidden): void
    {
        $pages = $this->startPages(true, []);

        self::assertSame($listed, $pages->lists($start, $uid));
        self::assertSame($withHidden, $pages->lists($start, $uid, true));
    }
}

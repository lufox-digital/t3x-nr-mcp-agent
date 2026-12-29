<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * An interface is either `@internal` or an extension point that the manual
 * names, never both and never neither. Otherwise nobody can say whether a new
 * method in it breaks another extension.
 */
#[CoversNothing]
final class EveryInterfaceSaysWhoMayImplementItTest extends TestCase
{
    #[Test]
    public function everyInterfaceIsInternalOrNamedInTheManual(): void
    {
        $manual     = (string) file_get_contents(dirname(__DIR__, 2) . '/Documentation/Developer/ExtensionPoints.rst');
        $interfaces = $this->interfaces();
        self::assertNotSame([], $interfaces, 'the interfaces were found');

        $undecided = [];
        $points    = [];
        foreach ($interfaces as $interface) {
            $internal = preg_match('/^ \* @internal\b/m', (string) $interface->getDocComment()) === 1;
            $named    = str_contains($manual, '``' . $interface->getName() . '``');
            if ($internal === $named) {
                $undecided[] = $interface->getShortName();
            }

            if ($named) {
                $points[] = $interface->getShortName();
            }
        }

        self::assertSame([], $undecided, 'an interface is marked @internal, or the manual names it as an extension point');
        self::assertNotSame([], $points, 'the manual was read');
    }

    /**
     * @return list<ReflectionClass<object>>
     */
    private function interfaces(): array
    {
        $root       = dirname(__DIR__, 2) . '/Classes/';
        $interfaces = [];
        $finder     = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($finder as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $name = 'Netresearch\\NrMcpAgent\\' . strtr(substr($file->getPathname(), strlen($root), -4), '/', '\\');
            if (interface_exists($name)) {
                $interfaces[] = new ReflectionClass($name);
            }
        }

        return $interfaces;
    }
}

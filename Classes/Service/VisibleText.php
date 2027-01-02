<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service;

/**
 * A value as the approval card shows it: every character a reader cannot see
 * is spelled out as in nr-llm's preview lines
 * (WritesThroughDataHandlerTrait::section()).
 *
 * For display only. What is stored and what nr-llm gets stays as it is.
 */
final class VisibleText
{
    /** nr-llm's SkillInvisibleCharacters::PATTERN: what a reader cannot see or cannot tell apart. */
    private const INVISIBLE_CHARACTERS = '/[\p{C}\p{Zl}\p{Zp}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{E0100}-\x{E01EF}\x{2800}]|(?! )\p{Zs}/u';

    /** The text for a place that shows line breaks as line breaks. */
    public static function of(string $text): string
    {
        return self::spelledOut(str_replace("\r\n", "\n", $text));
    }

    /**
     * `\u{200B}`, `\t` and `\r` for the characters, and every line feed left as
     * it is. A backslash is doubled, so a text that spells out such a sequence
     * does not pass for the character.
     */
    public static function spelledOut(string $text): string
    {
        $visible = strtr($text, ['\\' => '\\\\', "\r" => '\r', "\t" => '\t']);

        return preg_replace_callback(
            self::INVISIBLE_CHARACTERS,
            static fn (array $match): string => $match[0] === "\n" ? "\n" : sprintf('\u{%04X}', mb_ord($match[0])),
            $visible,
        ) ?? $visible;
    }

    public static function hasInvisibleCharacters(string $text): bool
    {
        return preg_match(self::INVISIBLE_CHARACTERS, $text) === 1;
    }
}

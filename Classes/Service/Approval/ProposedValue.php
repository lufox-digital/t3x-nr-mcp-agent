<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service\Approval;

use Netresearch\NrMcpAgent\Service\VisibleText;

/**
 * One value a call of the approval card proposes, with the field it is for.
 */
final readonly class ProposedValue
{
    /** nr-llm's PREVIEW_EXCERPT_LENGTH. */
    public const PREVIEW_LENGTH = 120;

    /**
     * @param string       $label      the field in the reader's language, '' where the arguments do not say which it is
     * @param list<string> $lineLabels the names the field's preview line can begin with; none for a field of a child
     *                                 record, whose line holds several fields
     * @param bool         $isText     a text an editor reads; nr-llm words a number, a date and a choice itself
     */
    public function __construct(
        public string $label,
        public array $lineLabels,
        public string $text,
        public bool $isText,
    ) {}

    /** Longer than a preview line holds, or with a character that a reader cannot see, a line break included. */
    public static function isLong(string $text): bool
    {
        return mb_strlen($text) > self::PREVIEW_LENGTH || VisibleText::hasInvisibleCharacters($text);
    }
}

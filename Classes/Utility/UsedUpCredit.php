<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Utility;

use Netresearch\NrLlm\Provider\Exception\FallbackChainExhaustedException;
use Netresearch\NrLlm\Provider\Exception\ProviderException;
use Netresearch\NrLlm\Specialized\Exception\SpecializedServiceException;
use Throwable;

use function method_exists;

/**
 * Tells a refusal because of used-up credit or a spending limit from the
 * other provider failures (nr-llm ADR-339).
 *
 * Read by its shape: nr-llm releases before ADR-339 have neither the
 * exception class nor a reason on the others.
 */
final class UsedUpCredit
{
    private const REASON = 'insufficient_quota';

    /**
     * Whether used-up credit is behind a failure, also when the failure is
     * wrapped or one of several of a fallback chain.
     */
    public static function isCauseOf(Throwable $failure): bool
    {
        for ($current = $failure; $current instanceof Throwable; $current = $current->getPrevious()) {
            if (self::reasonOf($current) === self::REASON) {
                return true;
            }

            foreach ($current instanceof FallbackChainExhaustedException ? $current->getAttemptErrors() : [] as $attempt) {
                if (self::isCauseOf($attempt['error'])) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function reasonOf(Throwable $failure): mixed
    {
        if ($failure instanceof SpecializedServiceException) {
            return $failure->context['reason'] ?? null;
        }

        return $failure instanceof ProviderException && method_exists($failure, 'reason') ? $failure->reason() : null;
    }
}

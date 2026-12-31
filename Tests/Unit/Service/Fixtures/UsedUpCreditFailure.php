<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Tests\Unit\Service\Fixtures;

use Netresearch\NrLlm\Provider\Exception\ProviderException;

/**
 * A stand-in for nr-llm's ProviderCreditExhaustedException (nr-llm ADR-339),
 * which older nr-llm releases do not have: a provider failure that gives a
 * reason.
 */
final class UsedUpCreditFailure extends ProviderException
{
    public function __construct(private readonly string $reason = 'insufficient_quota')
    {
        parent::__construct('The credit for the AI service is used up, or a spending limit is reached. An administrator has to act.', 402);
    }

    public function reason(): string
    {
        return $this->reason;
    }
}

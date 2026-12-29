<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrMcpAgent\Service;

use TYPO3\CMS\Core\Resource\File;

/**
 * What the AI provider and the privacy setting let the chat take as an attachment.
 *
 * @internal
 */
interface ChatCapabilitiesInterface
{
    /**
     * @return array{visionSupported: bool, maxFileSize: int, supportedFormats: list<string>}
     */
    public function getProviderCapabilities(): array;

    /** Whether the file is an image the privacy setting keeps from the AI provider. */
    public function withholdsImage(File $file): bool;
}

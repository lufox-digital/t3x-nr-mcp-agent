.. SPDX-License-Identifier: GPL-2.0-or-later
.. SPDX-FileCopyrightText: Lufox Digital GmbH

..  include:: /Includes.rst.txt

.. _developer-extension-points:

================
Extension points
================

Another extension may implement three interfaces of this extension. A new
method in one of them is a breaking change, and the changelog names it.

Every other interface is marked ``@internal``. It serves the structure of the
code and the tests, and it can change in any version.

..  list-table::
    :header-rows: 1
    :widths: 35 40 25

    *   -   Interface
        -   What it changes
        -   How to register it
    *   -   ``DocumentExtractorInterface``
        -   Adds a document format to the attachments of the chat
        -   Service tag ``document.extractor``
    *   -   ``GuidedSkillProviderInterface``
        -   Replaces the list of guided tours in the dashboard widget
            "Improve a page"
        -   Service alias
    *   -   ``OpenPointReaderInterface``
        -   Replaces the source of the open points in the dashboard widget
            "Recommended for your website"
        -   Service alias

The extension that registers one of them must require
``netresearch/nr-mcp-agent`` in its ``composer.json``, and in an installation
without Composer ``nr_mcp_agent`` in the ``depends`` of its ``ext_emconf.php``.
TYPO3 then loads its services later, and a service alias of this extension can
be replaced.

Add a document format
=====================

``Netresearch\NrMcpAgent\Document\DocumentExtractorInterface`` turns a file
into text before the message goes to the AI provider. A PDF goes as the file to
a provider that declares PDF as a document format, such as Claude and Gemini. It
goes as text there too when :confval:`imageAnalysis` keeps its images back.

The chat offers the file extensions of each extractor whose ``isAvailable()``
returns ``true``, and the upload accepts its MIME types. The first extractor
that supports a MIME type is used. The attachment menu itself appears only with
a provider that sees images.

..  code-block:: php
    :caption: EXT:my_extension/Classes/Document/JsonExtractor.php

    namespace MyVendor\MyExtension\Document;

    use Netresearch\NrMcpAgent\Document\DocumentExtractorInterface;
    use RuntimeException;

    final class JsonExtractor implements DocumentExtractorInterface
    {
        public function getSupportedMimeTypes(): array
        {
            return ['application/json'];
        }

        public function getSupportedFileExtensions(): array
        {
            return ['json'];
        }

        public function isAvailable(): bool
        {
            return true;
        }

        public function validate(string $path): void
        {
            if (!is_readable($path)) {
                throw new RuntimeException('File is not readable', 1767000001);
            }
        }

        public function extract(string $path): string
        {
            $this->validate($path);

            return (string)file_get_contents($path);
        }
    }

..  code-block:: yaml
    :caption: EXT:my_extension/Configuration/Services.yaml

    services:
      MyVendor\MyExtension\Document\JsonExtractor:
        tags: ['document.extractor']

The upload checks the MIME type that PHP detects from the content of the file.
Name every type that PHP can report for the format. A format that PHP reports
as ``text/plain``, for example Markdown, already goes through the extractor
for text files.

TYPO3 compares this type with the extension, and refuses the file when they do
not fit. Where PHP reports another type than TYPO3 expects, map it in
``$GLOBALS['TYPO3_CONF_VARS']['SYS']['FileInfo']['mimeTypeCompatibility']``.

If the TYPO3 feature ``security.system.enforceAllowedFileExtensions`` is on,
TYPO3 stores a file only when its extension is in one of the lists
``textfile_ext``, ``mediafile_ext`` and ``miscfile_ext``.

Offer other guided tours
========================

``Netresearch\NrMcpAgent\Service\Assistant\GuidedSkillProviderInterface``
returns the tours in the order in which the widget shows them. Without a
replacement they come from the extension setting
:confval:`dashboardGuidedSkills`.

The widget shows each returned tour as it is. The identifier must be the full
one that the chat can start: the uid of the skill source, a colon and the slug,
for example ``3:seo-optimieren``. The uid differs between installations.

..  code-block:: yaml
    :caption: EXT:my_extension/Configuration/Services.yaml

    services:
      MyVendor\MyExtension\Assistant\MyGuidedSkillProvider:
        autowire: true
      Netresearch\NrMcpAgent\Service\Assistant\GuidedSkillProviderInterface:
        alias: MyVendor\MyExtension\Assistant\MyGuidedSkillProvider

Show other open points, or none
===============================

``Netresearch\NrMcpAgent\Service\Assistant\OpenPointReaderInterface`` returns
the open points of the widget, newest first. The widget leaves out a point when
the user may not work on its page in that language, when its skill has no title
in ``locallang_dashboard.xlf``, or when the chat cannot start the skill.

``NullOpenPointReader`` is part of this extension and returns none:

..  code-block:: yaml
    :caption: EXT:my_extension/Configuration/Services.yaml

    services:
      Netresearch\NrMcpAgent\Service\Assistant\OpenPointReaderInterface:
        alias: Netresearch\NrMcpAgent\Service\Assistant\NullOpenPointReader

.. SPDX-License-Identifier: GPL-2.0-or-later
.. SPDX-FileCopyrightText: Lufox Digital GmbH

..  include:: /Includes.rst.txt

.. _adr-036:

===============================================================
ADR-036: An attached image goes to the model as a copy
===============================================================

**Status:** Proposed

**Date:** 2026-12-26

**Amends:** :ref:`adr-026` (the copy for an alt text proposal has no metadata,
also where the image needs no scaling).

Context
=======

An image attached in the chat went to the AI provider as the original file, with
everything the camera wrote into it: the GPS position, the time, the device, the
author. Neither the chat nor the privacy setting :confval:`imageAnalysis` told the
user.

The copy for an alt text proposal had the same gap for a PNG of at most 1024 pixels.
TYPO3 creates a new file only when the size or the format changes, and hands back the
original otherwise.

Decision
========

**The chat sends a copy, never the file.** Where no copy can be made, the image is not
sent, and the model is told to say that it cannot see it. The stored file does not
change.

**nr-llm makes the copy for both.** Its ``ImageDownscalerInterface`` scales the image and
keeps only the parts of the file that draw it (nr-llm ADR-338). The chat and the alt
text proposal of this extension and the editor actions of nr-llm share one
implementation. This needs nr-llm 0.55.7 or later.

**The longer side has at most 2048 pixels.** The text of a screenshot has to stay
readable. This was measured on 2026-12-26 with synthetic screenshots of known text in 11
to 16 pixels, scaled with GraphicsMagick as TYPO3 does and read with Tesseract. The table
shows the share of characters that were read correctly, for the JPEG that a screenshot of
more than 512 KB becomes:

=========================================  ======  ======  ======  ========
Screenshot                                 1024    1568    2048    original
=========================================  ======  ======  ======  ========
1366 × 768                                 98.6    –       –       99.8
1920 × 1080                                85.7    97.8    –       99.5
2560 × 1440                                56.7    95.4    98.8    99.8
3840 × 2160, display scaling 200 percent   87.9    99.6    99.9    99.9
3840 × 2160, no display scaling            24.8    60.3    86.2    99.8
Phone, 1290 × 2796                         99.5    99.4    99.6    99.4
Scan of an A4 page, 10 point text          100.0   100.0   100.0   99.9
=========================================  ======  ======  ======  ========

A dash means that the original is smaller than the limit. At 2048 pixels each kind is
read with 98.8 percent or more, except a screen of 3840 × 2160
pixels without display scaling. That one would need 2576 pixels, and an image of this size
costs about half as many tokens again with Claude. The limit for an alt text proposal stays
at 1024 pixels: a description needs no small print.

A program for text recognition is no vision model. A model can fail earlier or later, and
some models scale the image down again: Claude models before 4.7 to 1568 pixels.

Consequences
============

*   The place and the time of a photo stay in the installation, whatever the user knows
    about them.
*   A question about the metadata of an attached photo ("where was this taken?") has no
    answer from the file any more.
*   Text of a very large screen can be too small. Attaching a part of the screen helps.
*   Without an image processor, a JPEG or PNG within the size still goes, without its
    metadata. A larger one and other formats are not sent.
*   The chat offers and accepts only the formats a copy can be made of. HEIC and HEIF,
    which Gemini reads, are not among TYPO3's image formats
    (``GFX/imagefile_ext``) unless the installation adds them.
*   A run that waited for an approval during the update holds the message as it was, with
    the original image, and sends it again when it continues.
*   A document that the provider reads natively, such as a PDF, still goes as the whole
    file, with its metadata and the images in it.
*   No copy stays: nr-llm makes it in ``var/transient`` and deletes it as soon as it is
    read (nr-llm ADR-338). A web server rule that blocks the attachment folder is enough
    for the chat. When the PHP process is killed while it makes the copy, the file stays
    there. That folder is not public.
*   Each turn makes the copies again, because a turn sends the images of the conversation.

Alternatives considered
=======================

**Keeping the original and saying so in the chat.** The model would see each detail. Each
user would have to know what a photo contains and remove it before the upload.

**An own copy of the code.** It would work with older versions of nr-llm. The code that
takes a JPEG apart would then exist twice, and a gap found in one would stay in the other.

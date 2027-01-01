.. SPDX-License-Identifier: GPL-2.0-or-later
.. SPDX-FileCopyrightText: Lufox Digital GmbH

..  include:: /Includes.rst.txt

.. _adr-036:

==========================================================
ADR-036: The card links to the proposed change on its page
==========================================================

**Status:** Accepted

**Date:** 2026-12-31

**Amends:** :ref:`adr-035` (one more link on the card, to the page with the
change).

Context
=======

The card states the current and the proposed values, and since :ref:`adr-035`
it links to the page without the change. Nobody sees the page as it will look
before the change is live.

nr-llm can store a proposed change in a workspace of its own while the run
waits, and offers an address that shows the page with it to the persons who may
decide (nr-llm ADR-327). It stores only for a caller that asks, and it words why
there is no preview.

Decision
========

**Every turn of the chat asks.** The chat is the live conversation nr-llm means,
so the request says so in each kind of turn: without a skill, with one, and at
the start and in the course of a guided process. Whether the change is stored is
decided by nr-llm: by its setting, the tool, the rights and the workspace. The
chat repeats none of these conditions.

**The card shows what nr-llm says, unchanged.** It gets the address, the text of
the link and the notices with the pending call, in the language of the reader.
The notices and the link stand above the values in every form of the card; the
card of a missing alt text has them below its text. A notice that several calls of
one card share stands once. The link is a text link and
not a button, because only the answers are buttons, and it opens a new window.

**The link to the page without the change stays.** The two pages side by side
show the difference.

**An older nr-llm is not asked.** The composer constraint allows versions
that know neither the request nor the address. The chat then does not ask, and
the card has neither link nor notice.

Consequences
============

-   An editor compares the page before and after the change, and the approval
    publishes the version that was shown.
-   Where an administrator has named no workspace for proposals, the card stays
    as it is.
-   Where one is named, a card without a preview carries a sentence with the
    reason, also for tools that nr-llm never stores.
-   An editor in a draft workspace gets no such preview, because the change is
    already a draft there.
-   Asking adds the writes of the store to a turn that ends in a proposal.

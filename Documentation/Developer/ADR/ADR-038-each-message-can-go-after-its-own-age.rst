.. SPDX-License-Identifier: GPL-2.0-or-later
.. SPDX-FileCopyrightText: Lufox Digital GmbH

..  include:: /Includes.rst.txt

.. _adr-038:

==============================================
ADR-038: Each message can go after its own age
==============================================

**Status:** Accepted

**Date:** 2027-01-02

**Extends:** :ref:`adr-016` (one row per message).

Context
=======

``ai-chat:cleanup`` deletes a conversation a number of days after its last
change. In a conversation that stays in use, a message can be much older than
that. An installation that promises to delete each chat text after 30 days
cannot keep the promise this way.

Decision
========

``--delete-messages-after-days`` deletes each message by its own age. It is off
by default.

**The age is the time in the message** (``createdAt``). The row of a message is
written anew with every turn, so its ``crdate`` does not say how old the
message is. A message without a time is older than the chat's first time
stamps and counts as old as the conversation.

**The messages go from the start of the transcript.** One line takes their
place. Run records and card outcomes (:ref:`adr-030`) move with the turn they
belong to, and those of deleted turns go.

**The instructions of a conversation go too.** A person wrote them, like a
message. ``system_prompt_at`` holds the time of their last change, and the line
at the start of the chat names them. An empty conversation gets no line, because
it would appear in the lists with nothing else.

**An open run is cancelled when one of its texts is deleted.** nr-llm keeps
the messages a run was started with, sealed, until the run ends. Leaving the
run open would keep the deleted text, and the conversation would wait for a
step whose reason nobody can read. The reader is told and can ask again.

**The conversation counts as unchanged.** Its own deletion still counts from the
last change by a person.

**The model is not told**, except when the transcript would start with an answer
whose question is gone: then the line stands in the user's place, because some
providers refuse such a transcript.

Consequences
============

-   Asked about a deleted message, the assistant does not know it.
-   A conversation whose turn is running is left for the next run of the command,
    because its worker writes its own copy of the transcript.
-   The command reads the transcript of every conversation older than the limit.

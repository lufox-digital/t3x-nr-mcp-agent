.. SPDX-License-Identifier: GPL-2.0-or-later
.. SPDX-FileCopyrightText: Lufox Digital GmbH

..  include:: /Includes.rst.txt

.. _adr-037:

========================================
ADR-037: What the site-wide checks count
========================================

**Status:** Accepted

**Date:** 2027-01-01

**Extends:** :ref:`adr-026` (the first site-wide check).

Context
=======

The dashboard widgets "Recommended for your website" and "Check website" are
designed for more checks than they show. Outdated content, forms, SEO problems
and redirects were named there without saying what counts as a hit. A number
on the dashboard is useful only if it is exact: the list behind it has to show
the same hits, and only those the user may see and mend.

Decision
========

**What TYPO3 records decides.** Every check reads stored data. None asks a
model, and none fetches a page.

**Outdated content** is a page version that has not changed for twelve months.
TYPO3 stores the time of every change (``tstamp``) on the page and on each
content element; the latest of them counts. Hidden and deleted elements count
too, because hiding or deleting one changes the page. An element for all
languages counts for every version. Where the site falls back to the default
language (fallback type ``fallback``), an element without a visible translation
counts for the translated page too, which shows it. A fallback to another
translation is not followed. Twelve months is a default that suits a site
reviewed once a year; :confval:`outdatedContentMonths`
changes it, 0 switches the check off. The label says *possibly* outdated: an
old text can still be right.

``pages.SYS_LASTCHANGED`` is not used. The frontend writes it when it renders
a page, so it lags behind for a page nobody visits. The editor's own field
*Last Update* needs no rule: saving it changes the page's ``tstamp``.

**Forms with problems** are visible form elements of EXT:form for which no form
is chosen, or whose form does not exist: no file in the storage or the
extension, or in TYPO3 14 no record. The visitor gets no form there.

In a further language an element counts only where the frontend shows it: with
the fallback type ``free`` always, with ``strict`` and ``fallback`` a translation
only while its original is visible. TYPO3 13.4 does not show an element without
an original in a language with the fallback type ``fallback``, TYPO3 14 does.

An editor can store any name in the element, so only names of form files
(``.form.yaml``) are looked up: the answer must not reveal whether another file
exists. Any other name is not reported.

**SEO problems** are page versions without a title, and those that share their
title or meta description with another one of the same site and language. The
title is the SEO title where one is set. Case and repeated spaces make no
difference. Pages with ``no_index`` or a canonical link are left out: search
engines do not compete over them. Pages outside every site are not compared:
nothing says which of them are one website. The SEO title is an excluded
field, so the title of a page that has one is looked at only for users who may
write it. Only pages the user may edit are compared; an editor is not told that a page they may not edit has the same title, and a
pair of which they may edit one page is not found. A missing meta description
stays a check of its own.

**Redirects** are those ``redirects:checkintegrity`` marked with a conflict.
EXT:redirects counts them itself (``RedirectRepository``), with its rules on
source hosts and targets, and its module lists them. Its filter takes one kind
of conflict, so the row counts the most frequent kind and names how many
redirects have another one. A target that does not exist is not among the kinds
TYPO3 checks.

**One list for the three checks without one.** TYPO3 has no list of outdated
pages, of repeated titles or of form elements without a form. The route
``nr_mcp_agent_chat.pageCheck`` shows one, behind the same gate as the chat
(:ref:`adr-009`). It reads the pages when it opens. A row opens the page
module; for outdated content and SEO problems it offers the matching guided
tour too.

**The same pages for every check.** ``EditablePageRepository`` holds the rule
which page versions a check looks at: shown by the website, in the user's
mounts, editable by them, in a language they may edit. The check for meta
descriptions uses it too.

**Numbers are kept for five minutes** in the cache of the meta-description
count, and dropped when a page, a content element or a redirect is saved. A
form file deleted in the file list shows within those five minutes. A new mark
of the integrity check shows when its run ends, or within the five minutes.

Alternatives considered
=======================

*   **The marks of EXT:form's own module** (invalid and duplicate form
    definitions). Its listing reads every form file, creates a missing storage
    folder, and cannot be filtered, so a dashboard would write to the storage
    and its number would have no list.
*   **Visitor numbers** as a sign of outdated content: TYPO3 has none.
*   **A scheduler task that stores the hits.** The checks take a few queries,
    and one lookup per form in use; a stored result would be wrong after the
    next edit.

Consequences
============

*   An import or an upgrade that rewrites every page makes the whole site look
    fresh, because it sets ``tstamp``.
*   Records a plugin shows, such as news, are not looked at.
*   In a draft workspace a translation that is hidden or deleted only there
    still counts as visible.
*   In TYPO3 13.4 ``redirects:checkintegrity`` sets marks and never removes
    one, so a corrected redirect stays in the number, as in the module.
*   Looking up a form file in a storage lets TYPO3 create the storage's folder
    for processed files where it is missing, as any file lookup does.
*   EXT:redirects and EXT:form stay optional: without them their row is left
    out.

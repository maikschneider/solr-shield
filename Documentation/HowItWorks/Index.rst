..  _how-it-works:

============
How it works
============

..  _how-it-works-payload:

The ``_ss`` parameter
=====================

``_ss`` is base64-encoded JSON:

``p``
    The ``tx_solr`` part of the query string, e.g.
    ``tx_solr%5Bq%5D=foo&tx_solr%5Bpage%5D=2``.

``f``
    Forms only: the fields the visitor fills in, e.g. ``["[q]"]``.

``s``
    The signature: the first 12 bytes of an HMAC-SHA256 over ``p`` and ``f``,
    keyed with the TYPO3 ``encryptionKey``, base64url-encoded (16
    characters).

The signature covers the exact parameters, so a client that copies ``_ss``
from one link cannot use it for another combination. It is stateless and does
not expire: links keep working for as long as the ``encryptionKey`` stays the
same. Rotating the ``encryptionKey`` invalidates every link that is already
out there, including links indexed by search engines.

..  _how-it-works-links:

Links
=====

Two PSR-14 listeners rewrite generated URLs that contain ``tx_solr``
parameters:

``AfterUriIsProcessedEventListener``
    EXT:solr's ``SearchUriBuilder``: facets, pagination and sorting.

``AfterLinkIsGeneratedEventListener``
    Every other ``typolink()``. Links that still contain EXT:solr's
    ``###tx_solr:…###`` placeholders are link templates that EXT:solr fills
    in later; they are left to the first listener.

Other query parameters stay as they are:

..  code-block:: text

    Before: /search?L=1&tx_solr[q]=foo&tx_solr[filter][0]=type:pages
    After:  /search?L=1&_ss=eyJwIjoidHhfc29sciU1QnElNUQ9Zm9v…

..  _how-it-works-forms:

Forms
=====

The middleware ``maikschneider/solr-shield-html`` rewrites HTML responses.
It renames every ``name="tx_solr[`` attribute to ``name="_s[`` and adds a
hidden ``_ss`` field to each form that contains such a field. Submitting the
form sends ``_s[…]`` plus ``_ss``, so the search form works without
JavaScript.

Each form gets its own ``_ss``. It signs the values of the form's hidden
``tx_solr`` fields, such as the active filters EXT:solr keeps in the search
form, and the names of all other fields, such as ``tx_solr[q]``. A submission
may fill in those fields freely, but it can neither change a hidden value nor
add a field the form does not have. A name ending in ``[]`` accepts any
numeric index. Hidden values of such a name are pinned to their position in
document order, so render them before the visible fields of the same name. A
hidden field without ``[]`` that shares its name with a visible field, like
the fallback Fluid renders before a checkbox, is not pinned: the visible field
may replace it. Like in the browser, a field with a ``form`` attribute belongs
to the form with that ``id``, also outside the ``<form>`` element, and to no
form if there is none. Fields the browser does not submit, because they are
disabled, sit in a disabled ``<fieldset>`` or in a ``<template>``, are not
signed.

The ``data-suggest`` URL that EXT:solr's autocomplete reads gets a signed
``_ss`` as well, unless it already carries one.

..  _how-it-works-range-facets:

Range facets
============

EXT:solr's date and numeric range facets build their URL in the browser:
``facet_daterange_controller.js`` and ``facet_numericrange_controller.js``
replace the ``___FROM___`` and ``___TO___`` placeholders of a URL template
and assign the result to ``window.location``. With URI obfuscation, the
template's ``tx_solr`` parameters sit inside ``_ss``, where these scripts
cannot find the placeholders, and the navigation bypasses ``solr-shield.js``.

The middleware ``maikschneider/solr-shield-html`` therefore points every
``<script>`` tag that loads EXT:solr's copy of these files to patched copies
in ``EXT:solr_shield/Resources/Public/JavaScript/Solr/``, one set for
EXT:solr 13 and one for EXT:solr 14. The patched scripts leave the signed
``_ss`` untouched, send the range as ``_sr[from]`` and ``_sr[to]`` and follow
the URL through a link click, so ``solr-shield.js`` adds ``_solr_bot`` like
for any other link. The middleware ``maikschneider/solr-shield`` puts the two
values into the placeholders after checking the signature; it accepts numbers
and empty values only. An empty value is an open bound: when a visitor fills
in only one date of a date range facet, the patched scripts send the other
bound empty, and ``202612010000-`` filters everything from 2026-12-01 on.
EXT:solr's own date range scripts send nothing until both dates are set.
Numeric range sliders always send both bounds. It does not matter how the
stock scripts are included, for example
through EXT:solr's example site sets or your own TypoScript.

..  _how-it-works-middleware:

Incoming requests
=================

The middleware ``maikschneider/solr-shield`` runs after
``typo3/cms-frontend/site`` and before
``typo3/cms-core/request-token-middleware``:

..  list-table::
    :header-rows: 1

    *   - Request
        - Result
    *   - Valid ``_ss``
        - Payload decoded into the ``tx_solr`` query parameters, ``_ss``
          removed
    *   - Valid ``_ss`` of a form, with ``_s[…]`` fields
        - Fields checked against the form's signature, renamed back to
          ``tx_solr[…]``
    *   - Suggest request (``type=7384``) with a valid ``_ss``
        - Payload merged with the typed ``tx_solr[queryString]``
    *   - Valid ``_ss`` with ``_sr[from]`` and ``_sr[to]`` (range facets)
        - Numeric or empty bounds filled into the payload's ``___FROM___`` and
          ``___TO___`` placeholders, anything else rejected
    *   - Raw ``tx_solr`` parameters, with or without ``_ss``
        - Rejected (see :confval:`setting-uriObfuscation-rejectAction`);
          the only exception is ``tx_solr[queryString]`` on suggest requests
    *   - Invalid ``_ss``, or ``_s[…]`` fields its form did not sign
        - Rejected
    *   - Suggest request (``type=7384``) without a valid ``_ss``, or with
          other raw ``tx_solr`` parameters
        - Rejected with an empty ``403``
    *   - No Solr parameters
        - Passed through

A request counts as a suggest request if it has ``type=7384`` in the query or
if its path ends in a suffix that a ``PageType`` route enhancer of the site
maps to ``7384`` (e.g. ``/search/suggest.json``).

..  _how-it-works-bot-detection:

Bot detection
=============

With :confval:`setting-botDetection-enabled`, the site set includes
``EXT:solr_shield/Resources/Public/JavaScript/solr-shield.js`` in the page
footer. The script counts mouse, touch, scroll and key events and adds a
base64-encoded JSON payload as ``_solr_bot`` right before the request
leaves the browser:

*   a form with the ``_ss`` field is submitted,
*   a link carrying ``_ss`` is followed,
*   a script opens a same-origin ``XMLHttpRequest`` or calls ``fetch()`` for
    a URL with ``type=7384`` (autocomplete) or ``_ss``.

..  code-block:: json

    {
        "elapsed": 12, "webdriver": false,
        "screenWidth": 1920, "screenHeight": 1080,
        "viewportWidth": 1280, "viewportHeight": 800,
        "mouseMoveCount": 30, "touchCount": 0,
        "scrollCount": 4, "keyCount": 6,
        "ts": 1760000000000
    }

The middleware scores every request that carries ``_ss``, autocomplete
requests included, and removes ``_solr_bot`` before TYPO3 resolves the page:

*   Rejected outright: ``webdriver`` is set, or the screen is 800×600, the
    default of many headless browsers.
*   Otherwise ten checks are counted: the two above, at least
    :confval:`setting-botDetection-minFormTimeout` seconds since page load
    (always passed by autocomplete requests),
    mouse or touch activity (see
    :confval:`setting-botDetection-requireInteraction`), scrolling, key
    presses, a viewport width and height, less than an hour since page load,
    and a timestamp within ten minutes of the server time. At least
    :confval:`setting-botDetection-securityLevel` of them must pass.

A missing or failing payload is rejected like an unsigned request (see
:confval:`setting-uriObfuscation-rejectAction`). Autocomplete requests always
get an empty ``403``.

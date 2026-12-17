/**
 * Kora Voice Widget v2 — part 9 of 12: page moves Kora makes for the shopper. The relay holds the
 * session over the move; the next page reconnects to it (session.js, aria-v2.js).
 * See aria-v2/core.js for the layout.
 */
(function () {
    'use strict';

    window.KreplingKora = window.KreplingKora || {};

    KreplingKora.AUDIO_DONE_MAX_MS  = 6000;   // longest wait for Kora to finish her sentence
    KreplingKora.AUDIO_DONE_POLL_MS = 80;
    KreplingKora.NAVIGATE_DELAY_MS  = 200;    // lets the 'navigating' frame go out before the page unloads
    KreplingKora.NAVIGATION_CANCELLED_MS = 1500;   // still on the page this long after a move: it didn't happen

    // Wait for audio playback to finish (up to 6 s), then call cb.
    // This ensures Kora finishes her sentence before the page navigates.
    KreplingKora.whenAudioDone = function (cb) {
        var K = KreplingKora, S = K.state;
        if (!S.isPlayingAudio) { cb(); return; }
        var deadline = Date.now() + K.AUDIO_DONE_MAX_MS;
        var poll = setInterval(function () {
            if (!S.isPlayingAudio || Date.now() >= deadline) {
                clearInterval(poll);
                cb();
            }
        }, K.AUDIO_DONE_POLL_MS);
    };

    // Signal the relay to hold the session, then navigate once Kora has finished her sentence.
    // `note` ("Taking you to cart…") goes into the chat only if Kora said nothing since the shopper
    // last spoke: when she says it herself, her words are in the chat already, and the note showed the
    // same sentence twice. When she speaks after the move, her words take its place (chat.js addStandIn).
    // As on the Shopify widget (kora-navigate.js).
    // Only to a page of this store (storeUrl); any other address is dropped.
    KreplingKora.doNavigate = function (url, note) {
        var K = KreplingKora, S = K.state, to = K.storeUrl(url);
        if (!to) {
            console.warn('[Kora] a move to an address off this store was dropped: ' + url);
            return;
        }
        if (K.micOn()) K.setSessionFlag(K.SK_RESUME_VOICE);
        K.setSessionFlag(K.SK_NAVIGATING);
        K.whenAudioDone(function () { K.leaveForPage(to, note); });
    };

    /**
     * `url` as an address Kora may send the shopper to, or '' when she mustn't: a page on the store's own site, or
     * its My account page. The model chooses some addresses and reads store text that could steer it, so a look-alike
     * payment page or a javascript: address must never be followed. The store's site is the page's own origin and
     * its home_url() (storeBase), which can differ (www, or http behind an https proxy).
     */
    KreplingKora.storeUrl = function (url) {
        var K = KreplingKora;
        if (!url) return '';
        try {
            var to = new URL(String(url), location.href);
            var stores = [new URL(location.href).origin, new URL(K.state.storeBase || location.href).origin];
            if (/^https?:$/.test(to.protocol) && stores.indexOf(to.origin) !== -1) return to.href;
            if (K.cfg.accountUrl && to.href === new URL(K.cfg.accountUrl, location.href).href) return to.href;
        } catch (e) {
            // Not an address at all.
        }
        return '';
    };

    /** The move itself, once Kora has finished: the note, the chat saved, `navigating`, then the new page. */
    KreplingKora.leaveForPage = function (url, note) {
        var K = KreplingKora, S = K.state;
        if (note && S.lastKoraWordsAt <= S.lastShopperWordsAt) K.addStandIn(note);
        // Saved now, not when the command arrived: the rest of Kora's reply (its cards too) comes in
        // while the page waits for her, and the next page restores the chat from this.
        K.saveTranscript();
        S.isNavigating = true;
        K.sendJSON({ type: 'navigating' });
        setTimeout(function () { window.location.href = url; }, K.NAVIGATE_DELAY_MS);
        // The move was blocked or cancelled (a "Leave site?" prompt, another script): the relay sends what it held for
        // the next page now, not after its 8 s grace (relay #47). Benny's sketch and timing (17 Dec list), the user's
        // choice (10 Dec), knowing a next page slower than about 1.3 s to start would also trip it.
        setTimeout(function () {
            if (!S.isNavigating || !K.relayOpen()) return;
            S.isNavigating = false;
            K.sendJSON({ type: 'navigation_cancelled' });
        }, K.NAVIGATION_CANCELLED_MS);
    };

    /**
     * Whether `url` is the page the shopper is on: Kora's move there is one already made (QA, 5 Dec:
     * Gemini asked for the cart twice, and the cart page loaded again). Can't tell: not this page.
     */
    KreplingKora.isThisPage = function (url) {
        try {
            var to = new URL(url, location.href), here = new URL(location.href);
            var path = function (u) { return u.pathname.replace(/\/+$/, ''); };
            return to.origin === here.origin && path(to) === path(here) && to.search === here.search;
        } catch (e) {
            return false;
        }
    };

    KreplingKora.handleNavigatePage = function (args) {
        var K = KreplingKora, storeBase = K.state.storeBase;
        var dest = (args.destination || args.page || '').toLowerCase();
        var url  = null;
        if      (dest === 'cart')                url = storeBase + '/cart/';
        else if (dest === 'shop' || dest === 'store') url = storeBase + '/shop/';
        else if (dest === 'checkout')            url = storeBase + '/checkout/';
        else if (dest === 'home')                url = storeBase + '/';
        // The shopper's own account area, where they manage saved addresses: the store's My account
        // page (inc/aria-enqueue.php), not an address the model chose. None without that page.
        else if (dest === 'account')             url = K.cfg.accountUrl || null;
        else if (args.url)                       url = args.url;

        if (url && !K.isThisPage(url)) {
            if (dest === 'checkout') {
                // Suppress the auto [SYSTEM: shopper on checkout] cue on arrival —
                // Kora already has context from this conversation and may have
                // already called initiate_payment in the same turn.
                K.setSessionFlag(K.SK_SUPPRESS_CUE);
            }
            K.doNavigate(url, 'Taking you to ' + dest + '…');
        }
    };

    KreplingKora.handleNavigateToProduct = function (args) {
        var K = KreplingKora;
        var url  = args.url;
        var name = args.product_name || 'the product page';
        if (!url || K.isThisPage(url)) return;
        K.doNavigate(url, 'Sure! Taking you to the ' + name + ' page now.');
    };

    KreplingKora.partsLoaded = (KreplingKora.partsLoaded || []).concat('navigate');
})();

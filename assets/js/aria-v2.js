/**
 * Kora Voice Widget v2 — WooCommerce. Part 12 of 12, printed last: the boot.
 *
 * The widget's code is in assets/js/aria-v2/*.js (layout in aria-v2/core.js); inc/aria-enqueue.php
 * prints those first, then the kreplingAria config, then this file under the 'krepling-aria'
 * handle. This file builds the widget and, when the shopper was already talking to Kora, picks
 * the conversation up again.
 */
(function () {
    'use strict';

    window.KreplingKora = window.KreplingKora || {};

    KreplingKora.CONNECT_DELAY_MS = 200;   // a new page connects to the relay this long after it starts
    // The parts, in the order inc/aria-enqueue.php prints them; each adds its name to KreplingKora.partsLoaded.
    KreplingKora.PARTS = ['core', 'panel', 'chat', 'products', 'checkout', 'withdraw', 'verify', 'cart', 'navigate', 'audio', 'session'];

    KreplingKora.start = function (cfg) {
        var K = KreplingKora;
        // A page cached before an update prints the scripts it had then, at the same addresses, which now serve the
        // new code: only this file from before the widget was split, or the parts without one added since. Kora stays
        // off on that page until its cache is refreshed, instead of start() throwing or a missing part failing later.
        var loaded = K.partsLoaded || [];
        var missing = K.PARTS.filter(function (part) { return loaded.indexOf(part) < 0; });
        if (missing.length) {
            console.warn('[Kora] The widget\'s parts did not load (a page cached before an update?), so Kora is off '
                + 'on this page. Missing: ' + missing.join(', '));
            return;
        }
        K.cfg = cfg;
        K.state = K.initialState(cfg);
        K.buildDom();
        K.installLauncherCheck();
        K.bindControls();
        K.watchStoreCart();
        K.loadStart();      // before the first drawing, so a Start fetched earlier this visit is in it
        K.resumeOnLoad();
        K.setVoiceState('idle');
        // Nothing on the page can replace the widget's handlers, its config (relayUrl, token) or its elements from
        // here on (Benny's review of #56, M1). Only K.state, what the widget writes as it runs, stays writable.
        Object.freeze(cfg);
        Object.freeze(K.el);
        Object.freeze(KreplingKora);
    };

    /** What the single-file widget kept as variables in its closure. */
    KreplingKora.initialState = function (cfg) {
        var path = window.location.pathname;
        return {
            isCheckoutPage: path.indexOf('/checkout') !== -1 && path.indexOf('/order-received') === -1,
            disableAutoOpen: !!cfg.disableAutoOpen,
            storeBase: (cfg.storeUrl || '').replace(/\/$/, ''),
            panelOpen: false, voiceState: 'idle', koraOff: false,   // koraOff: the merchant switched Kora off (panel.js)
            isPlayingAudio: false,      // the socket and the mic stay in session.js and audio.js
            greetingClipUntil: 0,       // the mic stays closed until the greeting recording ends (audio.js)
            nextPlayAt: 0,              // AudioContext-time cursor for gap-free scheduled playback
            replyByVoice: KreplingKora.storedReplyByVoice(),   // Kora answers aloud, or in words only (audio.js)
            start: null,                // the store's Start line and suggestions, once fetched (chat.js)
            heldAudio: [],              // her audio for a reply in words, until it ends (audio.js)
            lastSentText: '',           // the last words sent to Kora, to tell them from speech (session.js)
            lastShopperWordsAt: 0, lastKoraWordsAt: 0,   // when the chat last got words from each (navigate.js)
            closingSession: false, transcripts: [], pendingTexts: [], launcherCheckQueued: false,
            thinkingTimer: 0, thinkingLine: 0,                          // the thinking row's changing line (chat.js)
            speechPauseTimer: 0,        // Kora counts as thinking once the shopper pauses (session.js)
            card: '',                   // the problem card at the end of the chat: snag, offline or mic (chat.js)
            micBlocked: false,          // the browser refused the microphone: the mic is off until a new chat
            pendingEnd: null,           // "End this chat?" is open: what End chat runs, and the button that asked (session.js)
            greeted: false,             // Start's entrance has played on this page (panel.js)
            liveShown: null,            // the live bubble as last drawn, so only new words fade in (chat.js)
            productImages: new WeakMap(),   // each product card's photo element, kept across redraws (products.js)
            pendingCards: [], pendingCardsTimer: 0,   // an order or QR code waiting for Kora's words to go under (checkout.js)
            qrTimer: 0,                 // the QR code's countdown (checkout.js)
            qrImages: new WeakMap(),    // each QR code's picture element, kept across redraws (checkout.js)
            otp: null, otpCards: new WeakMap(),   // the verification card open on this page, and each card's element (verify.js)
            cartCountTimer: 0,          // the badge's next read of the store's cart (cart.js)
            announcingCart: false,      // Kora is announcing her own cart change: not a store change to read
            isSessionResume: false,     // true when reconnecting to existing session
            isNavigating: false,        // true after sending 'navigating', until close
            usedCheckoutKick: false,    // true when event=checkout sent in WS URL (skip delayed cue)
            shopperAsked: false,        // the shopper asked Kora something on this connection: no checkout cue (session.js)
            reloadAfterTurn: false,     // checkout page: reload once Kora finishes her reply to a cart change
            turnAria: null, turnUser: null, cutReply: null,   // this turn's bubbles, and a reply the shopper cut short (chat.js)
            prevAria: null, prevHadUser: true, lastResetAt: 0, ariaTurns: 0,
        };
    };

    // ── On page load: restore transcript and reconnect if session cookie exists ─
    KreplingKora.readLoadFlags = function () {
        var K = KreplingKora;
        // Guarded like every flag: with storage blocked the page loads as if it were empty.
        var paymentConfirmed = K.takeSessionFlag(K.SK_PAYMENT_CONFIRMED);
        if (paymentConfirmed) K.setSessionFlag(K.SK_PAYMENT_EVENT);
        return {
            paymentConfirmed: paymentConfirmed,
            resumeVoice: K.takeSessionFlag(K.SK_RESUME_VOICE),
            // Set by doNavigate(): tells a Kora-guided page move from a manual browser refresh. On
            // refresh the panel stays closed.
            isNavigation: K.takeSessionFlag(K.SK_NAVIGATING),
            existingSession: K.getSessionCookie(),
        };
    };

    KreplingKora.resumeOnLoad = function () {
        var K = KreplingKora, S = K.state, flags = K.readLoadFlags();
        if (flags.paymentConfirmed) {
            K.openPanel();
            K.renderTranscripts();
            K.connectSoon(true);
        } else if (flags.existingSession && flags.isNavigation) {
            // Kora-guided navigation: auto-open, reconnect, restore voice mode if active.
            K.loadTranscript();
            K.openPanel();
            K.renderTranscripts();
            K.connectSoon(flags.resumeVoice);
        } else if (flags.existingSession) {
            // Browser refresh with stale session cookie — keep panel closed.
            // The relay already closed the Nova Sonic session when the WS dropped.
            K.clearSessionCookie();
            K.loadTranscript();
            K.renderTranscripts();
        } else if (K.loadTranscript()) {
            // Transcript exists but no live session cookie — show history, connect fresh
            if (!S.disableAutoOpen) K.openPanel();
            K.renderTranscripts();
            if (S.isCheckoutPage) K.initCheckoutConnect();
            else K.connectSoon(false);
        } else if (S.isCheckoutPage && !S.disableAutoOpen) {
            // On checkout with no prior session — auto-open and connect so Kora offers QR
            K.openPanel();
            K.renderTranscripts();
            K.initCheckoutConnect();
        } else {
            K.renderTranscripts();
        }
    };

    KreplingKora.connectSoon = function (withMic) {
        setTimeout(function () { KreplingKora.connect(withMic); }, KreplingKora.CONNECT_DELAY_MS);
    };

    // ── Checkout page init helper (KAI-61/62) ─────────────────────────────────
    // Fetches WC cart for context, then connects with event=checkout so relay
    // uses the checkout-aware kick instead of the generic greeting trigger.
    KreplingKora.initCheckoutConnect = function () {
        var K = KreplingKora;
        if (K.takeSessionFlag(K.SK_EXPRESS_CHECKOUT)) {
            // Express checkout path — relay pre-generates QR via &express=1 (KAI-61)
            setTimeout(function () { K.connect(false, 'checkout', true); }, K.CONNECT_DELAY_MS);
            return;
        }
        // Pre-fetch WC cart so Kora knows what's in it (KAI-61). Kora still connects without it.
        fetch(K.storeApiBase(), { credentials: 'include' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (cart) {
                var cue = K.checkoutCartCue(cart);
                if (cue) K.state.pendingTexts.push(cue);
            })
            .catch(function () {})
            .then(function () {
                // Connect with event=checkout so relay uses checkout-aware kick (KAI-62)
                setTimeout(function () { K.connect(false, 'checkout'); }, K.CONNECT_DELAY_MS);
            });
    };

    /** The hidden cue that tells Kora what's in the cart; '' for an empty or unreadable cart. */
    KreplingKora.checkoutCartCue = function (cart) {
        if (!(cart && cart.items && cart.items.length > 0)) return '';
        var K = KreplingKora, totals = cart.totals, total = '';
        var items = cart.items.map(function (i) {
            return '"' + (K.plainText(i.name) || i.id) + '" ×' + (i.quantity || 1);
        }).join(', ');
        if (totals && totals.total_price) {
            // In the currency's own minor unit, like the cart tools (cart.js); no currency is
            // named when the store didn't send one.
            total = ', total: ' + K.formatMoney(totals.total_price, K.minorUnit(totals)) +
                (totals.currency_code ? ' ' + totals.currency_code : '');
        }
        return '[SYSTEM: cart contains: ' + items + total + ']';
    };

    // Express-checkout interception removed: hooking WooCommerce's Apple Pay
    // and express payment buttons with preventDefault/stopImmediatePropagation
    // breaks the real payment flow for merchants who have not opted into Kora
    // express mode. Kora opens via its own launcher button only.

    if (window.kreplingAria) KreplingKora.start(window.kreplingAria);
})();

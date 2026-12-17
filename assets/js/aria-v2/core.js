/**
 * Kora Voice Widget v2 — WooCommerce. Part 1 of 12: the shared namespace, the session cookie, the
 * one-shot sessionStorage flags and the byte/sample helpers.
 *
 * Uses relay v2: sends { type:'navigating' } before page navigation so the Nova Sonic session
 * stays alive on the server. Reconnects by including the sessionId cookie in the WS URL — no
 * re-greeting, buffered audio flushed.
 *
 * The widget is split across classic scripts that inc/aria-enqueue.php prints in this order:
 *   aria-v2/core.js      this file
 *   aria-v2/panel.js     launcher and panel DOM, launcher on checkout, voice state,
 *                        waveform, toasts
 *   aria-v2/chat.js      the chat transcript and its persistence across pages
 *   aria-v2/products.js  product cards and the suggestions under Kora's answer
 *   aria-v2/checkout.js  checking out in the chat: the order, the QR code, Paid
 *   aria-v2/withdraw.js  withdrawing a payment code when the shopper pays here or the cart changes
 *   aria-v2/verify.js    the verification code a payment of $300 or more needs
 *   aria-v2/cart.js      the Store API cart tools, cart sync
 *   aria-v2/navigate.js  page moves Kora makes for the shopper
 *   aria-v2/audio.js     microphone capture, playback, aloud or in words, the greeting recording
 *   aria-v2/session.js   the relay WebSocket, its messages, voice and text controls
 *   aria-v2.js           boot ('krepling-aria' handle): builds the widget, resumes the conversation
 * They share one object, window.KreplingKora: functions, constants, `cfg` (the kreplingAria
 * config), `state` (what was one closure's variables before the split) and `el` (element refs).
 * Nothing else is added to the page's globals. The parts only define functions: nothing runs until
 * aria-v2.js, printed last (after the kreplingAria config), starts the widget. Once started,
 * KreplingKora, `cfg` and `el` are frozen; the relay socket and the microphone are not on it at all:
 * they stay in the closures of session.js and audio.js.
 *
 * Each part runs in strict mode, as the single file did, inside its own function: a file-level
 * 'use strict' would carry into other plugins' code when a plugin concatenates scripts.
 */
(function () {
    'use strict';

    window.KreplingKora = window.KreplingKora || {};

    // ── One-shot flags that carry over a page load (sessionStorage) ────────────
    KreplingKora.SK_NAVIGATING        = 'kora_navigating';             // a Kora-guided page move, not a refresh
    KreplingKora.SK_RESUME_VOICE      = 'kora_resume_voice';           // the mic was on when Kora moved the page
    KreplingKora.SK_SUPPRESS_CUE      = 'kora_suppress_checkout_cue';  // skip the checkout cue on arrival
    KreplingKora.SK_PAYMENT_CONFIRMED = 'kora_payment_confirmed';      // the QR payment went through
    KreplingKora.SK_PAYMENT_EVENT     = 'kora_payment_confirmed_event'; // ...tell the relay on the next connect
    KreplingKora.SK_EXPRESS_CHECKOUT  = 'kora_express_checkout';

    /**
     * Reads a one-shot flag and clears it. Storage can be blocked (private modes, site settings);
     * Kora then simply carries on without the flag, so the error is deliberately ignored.
     */
    KreplingKora.takeSessionFlag = function (key) {
        var on = false;
        try {
            on = !!sessionStorage.getItem(key);
            if (on) sessionStorage.removeItem(key);
        } catch (e) {}
        return on;
    };

    /** Sets a one-shot flag; ignored when storage is blocked (see takeSessionFlag). */
    KreplingKora.setSessionFlag = function (key) {
        try { sessionStorage.setItem(key, '1'); } catch (e) {}
    };

    // ── Cookie helpers (sessionId survives page navigations) ───────────────────
    KreplingKora.CK_SESSION        = 'kora_session_id';   // cookie key for v2 session persistence
    KreplingKora.SESSION_COOKIE_MS = 90 * 60 * 1000;      // 90 min TTL

    KreplingKora.setSessionCookie = function (id) {
        try {
            var expires = new Date(Date.now() + KreplingKora.SESSION_COOKIE_MS).toUTCString();
            document.cookie = KreplingKora.CK_SESSION + '=' + encodeURIComponent(id) +
                '; path=/; expires=' + expires + '; SameSite=Lax';
        } catch (e) {}
    };

    KreplingKora.getSessionCookie = function () {
        try {
            var match = document.cookie.match('(?:^|;)\\s*' + KreplingKora.CK_SESSION + '=([^;]+)');
            return match ? decodeURIComponent(match[1]) : '';
        } catch (e) { return ''; }
    };

    KreplingKora.clearSessionCookie = function () {
        try {
            document.cookie = KreplingKora.CK_SESSION + '=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT; SameSite=Lax';
        } catch (e) {}
    };

    // ── Byte/sample helpers ────────────────────────────────────────────────────
    KreplingKora.float32ToInt16 = function (f32) {
        var out = new Int16Array(f32.length);
        for (var i = 0; i < f32.length; i++) {
            var s = Math.max(-1, Math.min(1, f32[i]));
            out[i] = s < 0 ? s * 0x8000 : s * 0x7FFF;
        }
        return out;
    };

    KreplingKora.int16ToFloat32 = function (i16) {
        var out = new Float32Array(i16.length);
        for (var i = 0; i < i16.length; i++) { out[i] = i16[i] / 32768.0; }
        return out;
    };

    KreplingKora.arrayBufferToBase64 = function (buf) {
        var bytes  = new Uint8Array(buf);
        var binary = '';
        for (var i = 0; i < bytes.byteLength; i++) binary += String.fromCharCode(bytes[i]);
        return btoa(binary);
    };

    KreplingKora.base64ToArrayBuffer = function (b64) {
        var binary = atob(b64);
        var buf    = new ArrayBuffer(binary.length);
        var view   = new Uint8Array(buf);
        for (var i = 0; i < binary.length; i++) view[i] = binary.charCodeAt(i);
        return buf;
    };

    // ── Comparing words: what came back from the relay with what the widget sent (session.js, verify.js) ──
    KreplingKora.NOT_SPOKEN_MARKS = /[\s.,!?;:'"`\u2018\u2019\u201C\u201D\u2026()\-\u2013\u2014]+/g;

    /** `s` without case, spaces or punctuation. */
    KreplingKora.plainWords = function (s) {
        return String(s || '').toLowerCase().replace(KreplingKora.NOT_SPOKEN_MARKS, '');
    };

    /** The relay's own http(s) address from its WebSocket URL (wss://relay/ → https://relay); '' if it isn't one. */
    KreplingKora.relayHttpBase = function (relayUrl) {
        try {
            var u = new URL(String(relayUrl || '').replace(/^ws(s?):/i, 'http$1:'));
            return u.origin + u.pathname.replace(/\/+$/, '');
        } catch (e) { return ''; }
    };

    KreplingKora.partsLoaded = (KreplingKora.partsLoaded || []).concat('core');
})();

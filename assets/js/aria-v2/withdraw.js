/**
 * Kora Voice Widget v2 — part 6 of 12: withdrawing a payment code (KAI-177). A code stays payable on the phone until
 * it's paid or expires, so once the shopper chooses to pay here ("Pay here instead", or the order's "Pay $5.00") or
 * the cart changes (theirs or Kora's), a waiting code is cancelled: the relay is told ({ type: 'cancel_payment', uuid })
 * and the card leaves the chat, saved history included, so no page draws it again. The relay confirms a cancel, or
 * cancels a code itself (Kora changed the cart, the conversation ended), with the command payment_cancelled
 * ({ type: 'command', name: 'payment_cancelled', args: { uuid } }, relay #48–#50). A code from an earlier relay
 * session goes when a new one starts (withdrawEarlierQr). The design has no withdrawn state: the card goes and
 * nothing is said. Paid still wins if it comes after. See aria-v2/core.js for the layout.
 */
(function () {
    /** Cancels the waiting code, if there is one; with the socket closed it is still taken away here. */
    KreplingKora.withdrawQr = function () {
        var K = KreplingKora, qr = K.latestQr();
        if (!K.paymentWaiting()) return;
        if (qr.uuid) K.sendCancel(qr);
        K.dropQr(qr);
    };

    /** The relay cancelled code `msg.uuid`: the cancel is confirmed, and if it is the code shown, it goes. */
    /** The relay's payment_cancelled command: `args.uuid` no longer works, whoever cancelled it. */
    KreplingKora.onPaymentCancelled = function (args) {
        var K = KreplingKora, uuid = String(args.uuid || ''), qr = K.latestQr();
        K.forgetCancel(uuid);
        if (qr && qr.uuid && qr.uuid === uuid) K.dropQr(qr);
    };

    // A cancel sent just before a page move ("Pay here instead" goes to checkout) can be lost with the old page's
    // socket. So each one is kept for the visit, [{ uuid, until }], and sent again on every connection (a page move
    // reattaches the same relay session) until the relay confirms it (payment_cancelled), the code is paid, or it
    // has expired. With sessionStorage blocked nothing is kept: the cancel is sent once, as before.
    KreplingKora.SK_PENDING_CANCELS = 'kora_pending_cancels_v1';
    // The relay's card page refuses a code older than 30 minutes: a code with no expiry is not cancelled after that.
    KreplingKora.CANCEL_KEEP_MS = 30 * 60 * 1000;

    /** Tells the relay to cancel code `qr`, and keeps the cancel until it is confirmed. */
    KreplingKora.sendCancel = function (qr) {
        var K = KreplingKora, until = qr.expiresAt || Date.now() + K.CANCEL_KEEP_MS;
        K.keepCancels(K.pendingCancels().filter(function (c) { return c.uuid !== qr.uuid; }).concat({ uuid: qr.uuid, until: until }));
        K.sendJSON({ type: 'cancel_payment', uuid: qr.uuid });
    };

    /** On every connection: the cancels not confirmed yet, again (an expired code's is forgotten). */
    KreplingKora.resendCancels = function () {
        var K = KreplingKora, pending = K.pendingCancels();
        K.keepCancels(pending);
        pending.forEach(function (c) { K.sendJSON({ type: 'cancel_payment', uuid: c.uuid }); });
    };

    /** The cancel of code `uuid` is no longer needed (confirmed, or the code was paid). */
    KreplingKora.forgetCancel = function (uuid) {
        var K = KreplingKora;
        K.keepCancels(K.pendingCancels().filter(function (c) { return c.uuid !== uuid; }));
    };

    /** The kept cancels whose code has not expired; [] when there are none or sessionStorage is blocked. */
    KreplingKora.pendingCancels = function () {
        try {
            var kept = JSON.parse(sessionStorage.getItem(KreplingKora.SK_PENDING_CANCELS) || '[]');
            return Array.isArray(kept) ? kept.filter(function (c) { return c && c.uuid && Date.now() < c.until; }) : [];
        } catch (e) { return []; }
    };

    KreplingKora.keepCancels = function (pending) {
        try {
            if (pending.length) sessionStorage.setItem(KreplingKora.SK_PENDING_CANCELS, JSON.stringify(pending));
            else sessionStorage.removeItem(KreplingKora.SK_PENDING_CANCELS);
        } catch (e) {}
    };

    /**
     * A new relay session began (session_init): a code still waiting from an earlier session can no longer tell this chat
     * it was paid, so it goes (the relay is asked to end a session's codes with the session). A page move that
     * reattaches to the same session gets no session_init, and keeps its code.
     */
    KreplingKora.withdrawEarlierQr = function (sessionId) {
        var K = KreplingKora, qr = K.latestQr();
        if (K.paymentWaiting() && qr.sessionId !== String(sessionId || '')) K.dropQr(qr);
    };

    /** Takes code `qr` out of the chat for good, and the header off "Waiting for payment". */
    KreplingKora.dropQr = function (qr) {
        var K = KreplingKora;
        if (qr.paid || qr.withdrawn) return;
        qr.withdrawn = true;
        K.saveTranscript();
        K.renderTranscripts();
        K.setVoiceState(K.state.voiceState);
    };

    KreplingKora.partsLoaded = (KreplingKora.partsLoaded || []).concat('withdraw');
})();

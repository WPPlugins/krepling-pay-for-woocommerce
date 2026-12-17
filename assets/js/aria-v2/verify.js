/**
 * Kora Voice Widget v2 — part 7 of 12: the verification code a large payment needs. Before a payment of $300 or more
 * the relay asks for it (otp_required): step 1, the shopper's phone or email, then step 2, the code. The card talks to
 * the relay itself (Benny's contract, 11 Dec, relay #49): it sends otp_contact, otp_code and otp_resend, and the relay
 * answers otp_sent (step 2), otp_invalid_contact (why no code went), otp_verify_failed (a wrong or expired code) or
 * otp_locked (5 wrong codes). Its initiate_payment means verified: the QR code takes the card's place (checkout.js).
 * Kora is only told the outcome, so she never checks a code herself. The card goes under Kora's reply, like the order
 * (checkout.js attachToReply), and is made of the design's own parts, since the design has no frame for it (user
 * decision, 10 Dec).
 *
 * What the shopper types goes to the relay in those frames and nowhere else: not the chat, the saved chat or the
 * console. The card is open on its own page only: a page the shopper opens themselves starts a new relay session,
 * which never asked for a code. See aria-v2/core.js for the layout.
 */
(function () {
    'use strict';

    window.KreplingKora = window.KreplingKora || {};

    KreplingKora.OTP_CODE_LENGTH = 6;
    KreplingKora.OTP_ANSWER_MS = 20000;   // a step the relay hasn't answered in this time gets its button back
    KreplingKora.OTP_COMMANDS = ['otp_required', 'otp_sent', 'otp_invalid_contact', 'otp_verify_failed', 'otp_locked'];
    KreplingKora.OTP_TEXT = {
        contactLabel: 'Phone or email', contactPlaceholder: '+1 416 555 0100 or you@email.com',
        send: 'Send code', sending: 'Sending…',
        codeLabel: '6-digit code', sentEmail: 'We sent a code to your email.', sentSms: 'We sent a code to your phone.',
        verify: 'Verify', verifying: 'Verifying…', resend: 'Resend code',
    };
    /** Why the card can't go on, in the shopper's words: the reasons of otp_invalid_contact and otp_verify_failed. */
    KreplingKora.OTP_ERRORS = {
        email: 'That isn’t a whole email address. Check it and try again.',
        phone: 'We can’t text that number. Enter an email address instead.',
        limit: 'No more codes can be sent in this chat.',
        wait: function (seconds) {
            return 'A code was sent moments ago.' + (seconds ? ' You can send another in ' + seconds + ' seconds.' : '');
        },
        send_failed: 'We couldn’t send the code. Check your phone or email and try again.',
        wrong: function (left) { return 'That code didn’t match (' + left + (left === 1 ? ' try' : ' tries') + ' left).'; },
        expired: 'That code expired; resend.',
        locked: 'Too many wrong codes. Resend code to get a new one.',
        failed: 'That code didn’t match.',   // an otp_verify_failed without a reason
    };

    // ── What the relay says ─────────────────────────────────────────────────────
    /** The relay's otp_* commands (session.js runCommand). A refused phone or email stays on the step that's open. */
    KreplingKora.onOtpCommand = function (name, args) {
        var K = KreplingKora;
        if (name === 'otp_required') K.showOtp({ step: 'contact', locked: false });
        else if (name === 'otp_sent') K.showOtp({ step: 'code', channel: args.channel === 'email' ? 'email' : 'sms', locked: false });
        else if (name === 'otp_invalid_contact') K.showOtp({ error: K.contactRefusal(args) });
        else if (name === 'otp_verify_failed') K.showOtp({ step: 'code', error: K.codeRefusal(args) });
        else if (name === 'otp_locked') K.showOtp({ step: 'code', error: K.OTP_ERRORS.locked, locked: true });
    };

    /** otp_invalid_contact's reason: email, phone, limit, wait (with retryAfterSec) or send_failed. */
    KreplingKora.contactRefusal = function (args) {
        var E = KreplingKora.OTP_ERRORS;
        if (args.reason === 'wait') return E.wait(args.retryAfterSec);
        return ['email', 'phone', 'limit'].indexOf(args.reason) !== -1 ? E[args.reason] : E.send_failed;
    };

    /** otp_verify_failed's reason: wrong (with triesLeft) or expired. */
    KreplingKora.codeRefusal = function (args) {
        var E = KreplingKora.OTP_ERRORS;
        if (args.reason === 'expired') return E.expired;
        return args.reason === 'wrong' && typeof args.triesLeft === 'number' ? E.wrong(args.triesLeft) : E.failed;
    };

    /**
     * The card as the relay moves it on: a new one under Kora's reply, or the open one. `next` may give its step, where
     * the code went, why it can't go on, and whether Verify is locked (until a new code). Any answer ends the wait. A new
     * step 2 (a code sent, one that didn't match, a lock) starts with an empty field; the step's field gets the caret
     * once the card is on the page (otpRefocus), the first time too (Benny's QA, C8).
     */
    KreplingKora.showOtp = function (next) {
        var K = KreplingKora, S = K.state;
        if (!S.panelOpen) K.openPanel();
        if (!S.otp) {
            S.otp = { step: 'contact', channel: '', error: '', locked: false, busy: '', sends: 0, focus: false };
            K.attachToReply('otp', S.otp);
        }
        var otp = S.otp, card = S.otpCards.get(otp);
        otp.step = next.step || otp.step;
        otp.error = next.error || '';
        otp.busy = '';
        otp.focus = true;
        if (typeof next.locked === 'boolean') otp.locked = next.locked;
        if (next.channel) otp.channel = next.channel;
        if (card && next.step === 'code') card.code.value = '';
        K.renderTranscripts();
    };

    /** Verified, or past it (a new order shown, the session over): the card goes, and so does what was typed. */
    KreplingKora.closeOtp = function () {
        var K = KreplingKora, S = K.state;
        if (!S.otp) return;
        S.otp = null;
        K.renderTranscripts();
    };

    // ── The shopper's side ──────────────────────────────────────────────────────
    /** The open step's phone or email (otp_contact) or code (otp_code) goes to the relay. Not while Verify is locked. */
    KreplingKora.submitOtp = function () {
        var K = KreplingKora, S = K.state, otp = S.otp, card = otp && S.otpCards.get(otp);
        if (!card || otp.busy) return;
        var onCode = otp.step === 'code', value = String(K.otpField(card, otp.step).value || '').trim();
        if (!value || (onCode && otp.locked)) return;
        if (onCode) K.sendOtpFrame({ type: 'otp_code', code: value }, 'verify');
        else K.sendOtpFrame({ type: 'otp_contact', contact: value }, 'send');
    };

    /** Resend code: the relay sends a new code to the same phone or email (otp_resend). */
    KreplingKora.resendOtp = function () {
        var otp = KreplingKora.state.otp;
        if (otp && !otp.busy) KreplingKora.sendOtpFrame({ type: 'otp_resend' }, 'resend');
    };

    /**
     * `frame` to the relay. Its button (`busy`: send, verify or resend) waits for the relay's answer (onOtpCommand),
     * and comes back after OTP_ANSWER_MS without one, so the card is never stuck. The last message goes as it's sent.
     */
    KreplingKora.sendOtpFrame = function (frame, busy) {
        var K = KreplingKora, otp = K.state.otp;
        if (!K.relayOpen()) {
            K.showProblem('offline', 'the verification step was not sent: the relay is not connected');
            return;
        }
        K.sendJSON(frame);
        var sends = ++otp.sends;
        otp.busy = busy;
        otp.error = '';
        K.otpFocusOffButton(otp);
        K.renderTranscripts();
        setTimeout(function () {
            if (K.state.otp !== otp || otp.sends !== sends || !otp.busy) return;
            console.warn('[Kora] verification step: no answer from the relay in time (' + busy + ')');
            otp.busy = '';
            K.renderTranscripts();
        }, K.OTP_ANSWER_MS);
    };

    /**
     * The card's buttons are off while a step waits, and a button with the keyboard on it would drop it to the page:
     * the keyboard moves to the step's field first, where the shopper types next (the new code after Resend code).
     */
    KreplingKora.otpFocusOffButton = function (otp) {
        var K = KreplingKora, card = K.state.otpCards.get(otp);
        if (!card || [card.send, card.verify, card.resend].indexOf(document.activeElement) === -1) return;
        var field = K.otpField(card, otp.step);
        if (field.isConnected) field.focus({ preventScroll: true });
    };

    /** The card's buttons (the chat's click listener, session.js bindControls). */
    KreplingKora.onOtpAction = function (button) {
        var K = KreplingKora, action = button && button.getAttribute('data-kora-action');
        if (action === 'otp-send' || action === 'otp-verify') K.submitOtp();
        else if (action === 'otp-resend') K.resendOtp();
    };

    /** Enter in the card's field sends it, as its button does (the chat's key listener, session.js bindControls). */
    KreplingKora.onOtpKey = function (e) {
        if (e.key !== 'Enter' || !e.target.closest || !e.target.closest('.kora-otp')) return;
        e.preventDefault();
        KreplingKora.submitOtp();
    };

    // ── Drawing ────────────────────────────────────────────────────────────────
    /**
     * Whether the open card goes under Kora's reply `t`: her newest, once the card has been placed (attachToReply), so
     * her later words (the code is sent, it didn't match) come above it, not under it (shop2 run, 10 Dec; Benny's
     * sketch: "under Kora's last reply"). Until then it waits for her words, as the order does.
     */
    KreplingKora.otpShownOn = function (t) {
        var K = KreplingKora, otp = K.state.otp;
        if (!otp || t !== K.latestReply()) return false;
        return K.state.transcripts.some(function (x) { return x.otp === otp; });
    };

    /** The card for `otp`: one element per card, kept across redraws (the chat is redrawn often) with what is typed. */
    KreplingKora.otpEl = function (otp) {
        var K = KreplingKora, cards = K.state.otpCards, card = cards.get(otp);
        if (!card) {
            card = K.buildOtpCard();
            cards.set(otp, card);
        }
        K.syncOtpCard(card, otp);
        return card.root;
    };

    /** Both steps: a label like the order's rows, a field like the chat's own, and the pay buttons. */
    KreplingKora.buildOtpCard = function () {
        var K = KreplingKora, T = K.OTP_TEXT, card = { root: K.node('div', 'kora-otp') };
        card.contactStep = card.root.appendChild(K.node('div', 'kora-otp__step'));
        card.contact = K.otpFieldEl(card.contactStep, T.contactLabel, 'email');
        card.contact.placeholder = T.contactPlaceholder;
        card.contactError = K.otpErrorEl(card.contactStep);
        card.send = card.contactStep.appendChild(K.buttonsEl([['primary', T.send, 'otp-send']])).children[0];
        card.codeStep = card.root.appendChild(K.node('div', 'kora-otp__step'));
        card.code = K.otpFieldEl(card.codeStep, T.codeLabel, 'one-time-code');
        card.code.setAttribute('inputmode', 'numeric');
        card.code.setAttribute('maxlength', String(K.OTP_CODE_LENGTH));
        card.hint = card.codeStep.appendChild(K.node('p', 'kora-otp__hint'));
        card.error = K.otpErrorEl(card.codeStep);
        var actions = card.codeStep.appendChild(K.buttonsEl([['primary', T.verify, 'otp-verify'], ['secondary', T.resend, 'otp-resend']]));
        card.verify = actions.children[0];
        card.resend = actions.children[1];
        return card;
    };

    /** Why the step can't go on, read out as it shows. */
    KreplingKora.otpErrorEl = function (step) {
        var error = step.appendChild(KreplingKora.node('p', 'kora-otp__error'));
        error.setAttribute('role', 'alert');
        return error;
    };

    /** A labelled text field in `step`. */
    KreplingKora.otpFieldEl = function (step, label, autocomplete) {
        var K = KreplingKora, wrap = step.appendChild(K.node('label', 'kora-otp__label'));
        wrap.appendChild(K.node('span', 'kora-otp__label-text', label));
        var field = wrap.appendChild(K.node('input', 'kora-otp__field'));
        field.type = 'text';
        field.setAttribute('autocomplete', autocomplete);
        return field;
    };

    /** The card as `otp` has it: its step, the button waiting (and the others off), where the code went, why not. */
    KreplingKora.syncOtpCard = function (card, otp) {
        var T = KreplingKora.OTP_TEXT, onCode = otp.step === 'code', busy = !!otp.busy;
        card.contactStep.hidden = onCode;
        card.codeStep.hidden = !onCode;
        card.send.textContent = otp.busy === 'send' ? T.sending : T.send;
        card.verify.textContent = otp.busy === 'verify' ? T.verifying : T.verify;
        card.resend.textContent = otp.busy === 'resend' ? T.sending : T.resend;
        card.send.disabled = card.resend.disabled = busy;
        card.verify.disabled = busy || otp.locked;
        card.hint.textContent = otp.channel === 'email' ? T.sentEmail : T.sentSms;
        card.hint.hidden = !otp.channel;
        card.contactError.textContent = onCode ? '' : otp.error;
        card.contactError.hidden = onCode || !otp.error;
        card.error.textContent = onCode ? otp.error : '';
        card.error.hidden = !onCode || !otp.error;
    };

    KreplingKora.otpField = function (card, step) {
        return step === 'code' ? card.code : card.contact;
    };

    /**
     * The shopper typing in the card when the chat is redrawn (renderTranscripts empties it): the field and its caret,
     * so the redraw gives them back. null when they're not.
     */
    KreplingKora.otpTyping = function () {
        var field = document.activeElement;
        if (!field || !field.classList || !field.classList.contains('kora-otp__field')) return null;
        return { field: field, start: field.selectionStart, end: field.selectionEnd };
    };

    /**
     * After a redraw (chat.js renderTranscripts): the field the shopper was typing in gets its caret back, and a step
     * the relay has just moved on gets the caret in its field once the card is on the page. Without scrolling: the chat
     * is scrolling itself to the bottom (smoothly), and a focus that scrolls cuts that short, leaving the card's error
     * and Verify under the fold (shop2 run, 10 Dec).
     */
    KreplingKora.otpRefocus = function (typing) {
        var K = KreplingKora, otp = K.state.otp, card = otp && K.state.otpCards.get(otp);
        if (typing && typing.field.isConnected) {
            typing.field.focus({ preventScroll: true });
            typing.field.setSelectionRange(typing.start, typing.end);
        }
        var field = card && otp.focus && K.otpField(card, otp.step);
        if (!field || !field.isConnected) return;
        otp.focus = false;
        if (!typing || typing.field !== field) field.focus({ preventScroll: true });
    };

    KreplingKora.partsLoaded = (KreplingKora.partsLoaded || []).concat('verify');
})();

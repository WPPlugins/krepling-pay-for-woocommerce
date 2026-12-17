/**
 * Kora Voice Widget v2 — part 11 of 12: the relay WebSocket (connect, end), the messages the relay
 * sends, and the voice and text controls. See aria-v2/core.js for the layout.
 */
(function () {
    'use strict';

    window.KreplingKora = window.KreplingKora || {};

    KreplingKora.CHECKOUT_CUE_DELAY_MS = 600;

    // The live relay socket stays in this part, as it was in the single file's closure: kept on KreplingKora.state, any
    // script on the page could read what is sent on it, or replace its onmessage and drop or rewrite a relay command
    // such as initiate_payment (Benny's review of #56, M1). Every use of it is in this file.
    var ws = null;

    KreplingKora.relayOpen = function () {
        return !!(ws && ws.readyState === WebSocket.OPEN);
    };

    /** Sends one JSON frame to the relay. Dropped when the socket is not open. */
    KreplingKora.sendJSON = function (frame) {
        if (KreplingKora.relayOpen()) ws.send(JSON.stringify(frame));
    };

    // ── WebSocket message handler ──────────────────────────────────────────────
    KreplingKora.handleMessage = function (event) {
        var K = KreplingKora, msg;
        try { msg = JSON.parse(event.data); } catch (e) { return; }   // not a relay frame: nothing to do

        switch (msg.type) {
            case 'session_init':   // a new relay session: in the cookie, so the next page reconnects to it
                if (msg.sessionId) K.setSessionCookie(msg.sessionId);
                K.withdrawEarlierQr(msg.sessionId);
                break;
            case 'audio':
                if (msg.data) K.onKoraAudio(K.base64ToArrayBuffer(msg.data));
                break;
            case 'transcript': K.onTranscript(msg); break;
            case 'command':    K.runCommand(msg); break;
            case 'barge_in':   K.stopAudioPlayback(); K.state.cutReply = null; break;   // after her last words (chat.js)
            case 'turn_reset': K.onTurnReset(); break;
            case 'error':
                if (msg.message === K.KORA_OFF) K.koraOff();
                else K.showProblem('snag', 'relay error: ' + (msg.message || '(no message)'));
                break;
            case 'session_end':
                K.clearSessionCookie();
                K.endSession();
                if (msg.message === K.KORA_OFF) K.koraOff();
                break;
            case 'ready':      K.resendCancels(); K.onReady(); break;
            case 'product':    K.onProduct(msg); break;
            case 'followups':  K.onFollowups(msg); break;
        }
    };

    KreplingKora.onTranscript = function (msg) {
        var K = KreplingKora;
        // Words of the reply the shopper cut short go above their message, and Kora is still thinking about it.
        if (msg.role !== 'user') { var late = !!K.cutReply(); K.addMsg(msg.text, 'aria'); if (!late) K.endThinkingInWords(); return; }
        // Filter hidden system cues — don't show in transcript
        if (msg.text && msg.text.substring(0, 8) === '[SYSTEM:') return;
        K.state.shopperAsked = true;
        if (K.isSpoken(msg.text, msg.fragment)) K.replyAloud();
        K.addMsg(msg.text, 'user', msg.fragment === true);
        if (K.state.voiceState === 'live') K.thinkAfterPause();
    };

    // Gemini marks the words it heard (fragment). Nova Sonic also sends back what was typed, so words
    // that are just what the widget last sent were not spoken.
    KreplingKora.isSpoken = function (text, fragment) {
        var K = KreplingKora, said = K.plainWords(text);
        return !!fragment || (said !== '' && said !== K.plainWords(K.state.lastSentText));
    };

    // The shopper's words arrive in pieces while they talk, and nothing says when they've finished, so
    // Kora counts as thinking once they pause: no new words for this long (just over the relay's own
    // 700 ms end-of-speech silence) and no answer started yet. Without the mic it's at once, as before.
    KreplingKora.SPEECH_PAUSE_MS = 900;

    KreplingKora.thinkAfterPause = function () {
        var K = KreplingKora, S = K.state;
        if (!K.micOn()) { K.setVoiceState('thinking'); return; }
        clearTimeout(S.speechPauseTimer);
        S.speechPauseTimer = setTimeout(function () {
            if (S.voiceState !== 'live' || S.turnAria) return;
            K.setVoiceState('thinking');
            K.renderTranscripts();
        }, K.SPEECH_PAUSE_MS);
    };

    KreplingKora.runCommand = function (msg) {
        var K = KreplingKora, args = msg.args || {};
        if (msg.name === 'add_to_cart') {
            K.handleAddToCart(args).then(function (result) {
                K.sendToolResult(msg, K.toolResultFrame(msg, result));
            });
        } else if (msg.name === 'remove_from_cart' || msg.name === 'get_cart') {
            K.runCartTool(msg.name === 'get_cart' ? K.handleGetCart : K.handleRemoveFromCart, msg, args);
        } else if (msg.name === 'navigate_to_page') {
            K.handleNavigatePage(args);
        } else if (msg.name === 'navigate_to_product') {
            K.handleNavigateToProduct(args);
        } else if (msg.name === 'show_checkout') {
            K.handleShowCheckout(msg);
        } else if (msg.name === 'initiate_payment') {
            K.handleInitiatePayment(args);
        } else if (msg.name === 'payment_confirmed') {
            K.handlePaymentConfirmed(args);
        } else if (K.OTP_COMMANDS.indexOf(msg.name) !== -1) {
            K.onOtpCommand(msg.name, args);
        } else if (msg.name === 'payment_cancelled') {
            K.onPaymentCancelled(args);
        }
    };

    /** get_cart and remove_from_cart also return the cart, and whether Kora must ask how many. */
    KreplingKora.runCartTool = function (tool, msg, args) {
        var K = KreplingKora;
        tool(args).then(function (result) {
            var frame = K.toolResultFrame(msg, result);
            frame.cart = result.cart || null;
            frame.needs_quantity = !!result.needs_quantity;
            K.sendToolResult(msg, frame);
        });
    };

    KreplingKora.toolResultFrame = function (msg, result) {
        return { type: 'tool_result', toolUseId: msg.toolUseId, success: result.success, message: result.message || '' };
    };

    KreplingKora.sendToolResult = function (msg, frame) {
        if (msg.toolUseId) KreplingKora.sendJSON(frame);
    };

    // Kora finished a reply: her next words start a new bubble. If the reply followed
    // a cart change on checkout, reload now.
    KreplingKora.onTurnReset = function () {
        var K = KreplingKora;
        K.startNewTurn();
        K.endHeldReply();
        if (K.state.reloadAfterTurn) K.whenAudioDone(K.reloadForCart);
    };

    KreplingKora.onReady = function () {
        var K = KreplingKora, S = K.state;
        K.setVoiceState('live');
        // The card-number warning is the fixed line under the field now (the design), not a message.
        S.isSessionResume = false;
        var sentWaiting = S.pendingTexts.length > 0;
        S.shopperAsked = sentWaiting;   // this connection's start: what waited to go was asked while connecting
        while (S.pendingTexts.length > 0) {
            K.sendTextViaWS(S.pendingTexts.shift());
        }
        // A question typed while connecting has just gone out: Kora is working on it.
        if (sentWaiting && K.isThinkingFor('live')) K.setVoiceState('thinking');
        if (S.isCheckoutPage) K.cueCheckout();
    };

    // Checkout page: send silent system cue so Kora proactively offers QR.
    // Express checkout: relay pre-generates QR via &express=1 — no text cue needed.
    // Non-express without checkout kick: send shopper-on-checkout cue, unless the shopper asked first
    // (typed, a button, Ask again or spoke): Kora answered twice, and her second reply took the order's
    // pay buttons (QA, 10 Dec). Suppressed when Kora navigated here via navigate_to_page("checkout").
    KreplingKora.cueCheckout = function () {
        var K = KreplingKora, S = K.state;
        var suppressCue = K.takeSessionFlag(K.SK_SUPPRESS_CUE);
        if (!suppressCue && !S.usedCheckoutKick) {
            setTimeout(function () {
                if (S.shopperAsked) return;
                K.sendTextViaWS('[SYSTEM: shopper on checkout]');
            }, K.CHECKOUT_CUE_DELAY_MS);
        }
        S.usedCheckoutKick = false;
    };

    // ── WebSocket connect/disconnect ───────────────────────────────────────────
    // page_type / page_product: where the shopper is (set per page load by PHP), so the relay
    // can record where questions Kora couldn't answer were asked. Sent on every connect,
    // including the sessionId reconnect after a navigation.
    KreplingKora.pageContextQuery = function () {
        var cfg = KreplingKora.cfg;
        var query = cfg.pageType ? '&page_type=' + encodeURIComponent(cfg.pageType) : '';
        if (cfg.pageType === 'product' && cfg.pageProduct) {
            query += '&page_product=' + encodeURIComponent(cfg.pageProduct);
        }
        return query;
    };

    KreplingKora.relayUrl = function (kickEvent, isExpress) {
        var K = KreplingKora, cfg = K.cfg;
        var url = (cfg.relayUrl || '').replace(/\/$/, '') + '?token=' + encodeURIComponent(cfg.token);
        // caps=cart: this widget answers get_cart and remove_from_cart with a quantity. cards: it shows the products
        // Kora names, and suggestions under her answer (products.js). account: it opens the store's My account page
        // (navigate.js), so it is declared only when the store has one; the relay offers that page only to widgets
        // that declare it (Benny's review of relay #1, M4). otp: it has the code card (verify.js), so Kora asks for
        // the code there, not in the chat box (Benny, 10 Dec). scope: the pages Kora is on, so she stays with them.
        url += '&caps=cart,cards' + (cfg.accountUrl ? ',account' : '') + ',otp';
        if (cfg.scope) url += '&scope=' + encodeURIComponent(cfg.scope);
        url += K.pageContextQuery();
        return url + K.connectEventQuery(kickEvent, isExpress);
    };

    /** What this connection is for: a payment just made, a kick event, or reattaching to the held session. */
    KreplingKora.connectEventQuery = function (kickEvent, isExpress) {
        var K = KreplingKora, S = K.state, query;
        if (K.takeSessionFlag(K.SK_PAYMENT_EVENT)) return '&event=payment_confirmed';
        if (kickEvent) {
            query = '&event=' + encodeURIComponent(kickEvent);
            if (kickEvent === 'checkout') S.usedCheckoutKick = true;
            return isExpress ? query + '&express=1' : query;
        }
        // Check for existing session to reattach (v2 hold state)
        var existingSessionId = K.getSessionCookie();
        if (!existingSessionId) return '';
        query = '&sessionId=' + encodeURIComponent(existingSessionId);
        S.isSessionResume = true;
        return query;
    };

    KreplingKora.connect = function (withMic, kickEvent, isExpress) {
        var K = KreplingKora;
        if (K.state.koraOff || (ws && (ws.readyState === WebSocket.OPEN || ws.readyState === WebSocket.CONNECTING))) return;
        K.setVoiceState('connecting');

        var micPromise = withMic ? K.startMic() : Promise.resolve();
        // A new voice conversation opens with the greeting recording (audio.js), fetched meanwhile. It
        // never fails (it resolves null), so a refusal here is the microphone's.
        var clipPromise = withMic && K.isFreshVisit(kickEvent) ? K.fetchGreetingClip() : Promise.resolve(null);

        Promise.all([micPromise, clipPromise]).then(function (started) {
            K.openRelay(kickEvent, isExpress, started[1]);
        }, K.onMicBlocked).catch(function (err) {
            K.showProblem('offline', 'could not open the relay connection: ' + err);
        });
    };

    /** No conversation to pick up and no kick event: a voice conversation of this kind starts with the recording. */
    KreplingKora.isFreshVisit = function (kickEvent) {
        return !kickEvent && !KreplingKora.getSessionCookie();
    };

    /**
     * Opens the relay socket, with the greeting recording when there is one — unless, checked again now
     * the microphone and the recording are in, this connection picks up a held conversation or tells of a
     * payment: those have their own start. With it, the relay leaves the live greeting out.
     */
    KreplingKora.openRelay = function (kickEvent, isExpress, clip) {
        var K = KreplingKora, url = K.relayUrl(kickEvent, isExpress);
        if (clip && (K.state.isSessionResume || /[?&]event=/.test(url))) clip = null;
        K.openSocket(clip ? url + '&skipGreeting=1' : url);
        if (clip) K.playGreetingClip(clip);
    };

    KreplingKora.openSocket = function (url) {
        var K = KreplingKora;
        ws = new WebSocket(url);
        ws.onmessage = K.handleMessage;
        ws.onclose   = K.onSocketClose;
        ws.onerror   = K.onSocketError;
    };

    KreplingKora.onSocketClose = function () {
        var K = KreplingKora, S = K.state;
        K.stopMic();
        K.stopAudioPlayback();
        // If we sent 'navigating', the WS close is expected — don't reset state. A problem keeps its
        // status ("Hit a snag", "Offline") until the shopper tries again.
        var problem = S.voiceState === 'error' || S.voiceState === 'offline';
        if (!S.isNavigating && !S.closingSession && S.panelOpen && !problem) {
            K.setVoiceState('idle');
        }
        S.closingSession = false;
        S.isNavigating   = false;
    };

    KreplingKora.onSocketError = function () {
        KreplingKora.showProblem('offline', 'relay connection error');
    };

    // ── Problems: a card in the chat says what went wrong and how to go on ─────
    /** Kora hit a snag ('snag') or can't reach the relay ('offline'). `detail` goes to the console only. */
    KreplingKora.showProblem = function (kind, detail) {
        var K = KreplingKora;
        console.warn('[Kora] ' + detail);
        K.state.card = kind;
        K.renderTranscripts();
        K.setVoiceState(kind === 'snag' ? 'error' : 'offline');
        // A tiny head-shake from the orb, no red flashing (the design).
        if (kind === 'snag') K.playOnce(K.el.panel.querySelector('.kora-top__orb'), 'kora-shake');
    };

    /**
     * The microphone can't be used: the mic greys out until a new chat or page, or until the shopper asks
     * for it again (retryMic), and the field shows typing works.
     */
    KreplingKora.onMicBlocked = function (err) {
        var K = KreplingKora, S = K.state;
        console.warn('[Kora] microphone unavailable: ' + (err && err.name ? err.name : err));
        S.micBlocked = true;
        S.card = 'mic';
        K.renderTranscripts();
        K.setVoiceState(K.relayOpen() ? S.voiceState : 'idle');
        K.playOnce(K.el.typeInput, 'kora-pulse');
    };

    /** "Ask again" / "Try again": the question Kora didn't answer goes again, on a new connection if need be. */
    KreplingKora.retry = function () {
        var K = KreplingKora, S = K.state, last = S.transcripts[S.transcripts.length - 1];
        var question = last && last.role === 'user' ? last.words || last.text : '';
        if (question) S.shopperAsked = true;
        S.card = '';
        K.renderTranscripts();
        if (K.relayOpen()) {
            if (question) K.sendTextViaWS(question);
            K.setVoiceState(question ? 'thinking' : 'live');
            return;
        }
        // A question typed while the connection failed is still waiting to go: don't send it twice.
        if (question && S.pendingTexts.length === 0) S.pendingTexts.push(question);
        K.connect(false);
    };

    KreplingKora.endSession = function () {
        var K = KreplingKora, S = K.state;
        S.closingSession = true;
        K.clearSessionCookie();
        if (ws) {
            // The socket is closed next whatever happens to this goodbye frame.
            try {
                if (ws.readyState === WebSocket.OPEN) ws.send(JSON.stringify({ type: 'end' }));
            } catch (e) {}
            ws.close();
            ws = null;
        }
        K.stopMic();
        K.stopAudioPlayback();
        K.closeOtp();   // nothing waits for a code any more
        K.setVoiceState('idle');
    };

    // ── Text and voice controls ────────────────────────────────────────────────
    KreplingKora.sendTextViaWS = function (text) {
        KreplingKora.state.lastSentText = text;   // to tell Nova Sonic's copy of it from speech (isSpoken)
        KreplingKora.sendJSON({ type: 'text', data: text });
    };

    /** The shopper's message: `text` in the chat, and `words` (when they say more, as a card's button does) to Kora. */
    KreplingKora.sendTextMessage = function (text, words) {
        var K = KreplingKora, S = K.state, said = words || text;
        if (!text || S.koraOff) return;
        S.shopperAsked = true;
        K.startShopperTurn();   // typed words always go at the end, in a bubble of their own (chat.js)
        K.addMsg(text, 'user');
        if (said !== text && S.turnUser) S.turnUser.words = said;   // "Ask again" asks the same
        // The message moves up into the chat.
        var bubbles = K.el.chatEl.querySelectorAll('.kora-msg--user');
        K.playOnce(bubbles[bubbles.length - 1], 'kora-rise');
        if (K.relayOpen()) {
            K.sendTextViaWS(said);
            K.setVoiceState('thinking');
        } else {
            S.pendingTexts.push(said);
            K.connect(false);
        }
    };

    KreplingKora.activateMic = function () {
        var K = KreplingKora;
        if (K.relayOpen()) {
            K.startMic().then(function () {
                K.setVoiceState('live'); // refresh button now micStream is set
            }, K.onMicBlocked);
        } else {
            K.setReplyByVoice(true);   // a conversation started with the mic button starts aloud
            K.connect(true);
        }
    };

    KreplingKora.toggleVoice = function () {
        var K = KreplingKora;
        if (K.micOn()) K.endSession();
        else if (K.state.micBlocked) K.retryMic();
        else K.activateMic();
    };

    /** "Try again" on the mic card, or the greyed mic tapped: the browser is asked for the microphone again. */
    KreplingKora.retryMic = function () {
        var K = KreplingKora, S = K.state;
        S.micBlocked = false;
        if (S.card === 'mic') S.card = '';
        K.renderTranscripts();
        K.activateMic();
    };

    KreplingKora.sendTyped = function () {
        var K = KreplingKora, typeInput = K.el.typeInput;
        var text = typeInput.value.trim();
        if (text) {
            K.replyInWords();
            K.sendTextMessage(text);
        }
        typeInput.value = '';
        K.noteTyping();
    };

    /** The mic turns into the send button while there's text in the field, and back when it's empty. */
    KreplingKora.noteTyping = function () {
        KreplingKora.setComposerText(KreplingKora.el.typeInput.value.trim() !== '');
    };

    /**
     * New chat (the pencil): the conversation ends and starts over at the greeting; the cart is kept.
     * A blocked mic gets another chance.
     */
    KreplingKora.newChat = function () {
        var K = KreplingKora, S = K.state;
        S.card = '';
        S.micBlocked = false;
        K.endSession();
        S.transcripts = [];
        S.pendingTexts = [];
        S.turnAria = null; S.turnUser = null; S.prevAria = null; S.prevHadUser = true; S.ariaTurns = 0;
        K.saveTranscript();
        K.showFreshStart();
    };

    // ── "End this chat?" ───────────────────────────────────────────────────────
    // While Kora is listening, the X (close) and the pencil (new chat) ask first, so a stray tap
    // doesn't cut the shopper off mid-sentence; otherwise they act at once.
    /**
     * Runs `end` (closing, or a new chat) now, or once the shopper confirms if the mic is on.
     * `button` is the one pressed; the focus goes back to it if they keep chatting.
     */
    KreplingKora.endChatThen = function (end, button) {
        var K = KreplingKora;
        if (!K.micOn()) { end(); return; }
        K.state.pendingEnd = { run: end, button: button };
        K.el.confirm.classList.add('is-open');
        K.el.confirmKeepBtn.focus();
    };

    /** Keep chatting (or the dialog's X, or Esc): nothing ends, and Kora keeps listening. */
    KreplingKora.keepChatting = function () {
        var K = KreplingKora, pending = K.state.pendingEnd;
        K.state.pendingEnd = null;
        K.el.confirm.classList.remove('is-open');
        if (pending && pending.button) pending.button.focus();
    };

    KreplingKora.confirmEndChat = function () {
        var K = KreplingKora, pending = K.state.pendingEnd;
        K.keepChatting();
        if (pending) pending.run();
    };

    KreplingKora.bindConfirm = function () {
        var K = KreplingKora, el = K.el;
        el.confirmEndBtn.addEventListener('click', K.confirmEndChat);
        el.confirmKeepBtn.addEventListener('click', K.keepChatting);
        el.confirmXBtn.addEventListener('click', K.keepChatting);
        el.confirm.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') K.keepChatting();
        });
    };

    KreplingKora.bindControls = function () {
        var K = KreplingKora, el = K.el;
        el.launcher.addEventListener('click', function () { K.openPanel(); });
        el.closeBtn.addEventListener('click', function () { K.endChatThen(K.closePanel, el.closeBtn); });
        el.newChatBtn.addEventListener('click', function () { K.endChatThen(K.newChat, el.newChatBtn); });
        K.bindConfirm();
        el.micBtn.addEventListener('click', function () { K.toggleVoice(); });
        el.typeInput.addEventListener('input', K.noteTyping);
        el.typeInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                K.sendTyped();
            }
        });
        el.sendBtn.addEventListener('click', function () { K.sendTyped(); el.typeInput.focus(); });
        // Start's suggestions and the cards' links are redrawn with the chat, so one listener on it handles them.
        el.chatEl.addEventListener('click', function (e) {
            if (!e.target.closest) return;
            var chip = e.target.closest('.kora-chip');
            if (chip) K.sendTextMessage(chip.textContent);
            if (e.target.closest('[data-kora-action="retry"]')) K.retry();
            if (e.target.closest('[data-kora-action="mic-retry"]')) K.retryMic();
            K.onProductAction(e.target.closest('[data-kora-product]'));
            K.onCheckoutAction(e.target.closest('[data-kora-action]'));
            K.onOtpAction(e.target.closest('[data-kora-action]'));
        });
        el.chatEl.addEventListener('keydown', K.onOtpKey);
        el.cartBtn.addEventListener('click', K.openCart);
    };

    KreplingKora.partsLoaded = (KreplingKora.partsLoaded || []).concat('session');
})();

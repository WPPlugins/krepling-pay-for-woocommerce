/**
 * Kora Voice Widget v2 — part 3 of 12: the chat transcript, and keeping it across page loads.
 * See aria-v2/core.js for the layout.
 */
(function () {
    'use strict';

    window.KreplingKora = window.KreplingKora || {};

    KreplingKora.SK_TRANSCRIPT = 'kora_transcript_v1';
    // A shopper caption this soon after Kora's reply ended can still belong before that reply.
    KreplingKora.LATE_CAPTION_MS = 2500;

    // ── Start: the line under "Hey, I’m Kora" and the suggestions, from the store ──
    // The relay gives them (GET /api/v2/start: the store's greeting without its "Hi, I’m Kora —", which
    // the heading says; the store's two biggest categories, a round "Under $X", "Surprise me"). They are
    // asked for on every page and every new chat, so a greeting the merchant just saved shows on the
    // next page (KAI-180); the copy kept in sessionStorage is drawn meanwhile, so Start doesn't flash
    // the default first. With none kept, or when they can't come, Start shows the default greeting's
    // line (the relay's FALLBACK_GREETING) and the general suggestions (panel.js QUICK_PROMPTS).
    KreplingKora.SK_START = 'kora_start_v1';
    KreplingKora.START_LINE = 'Ask me anything about these products or your order.';
    KreplingKora.START_TAIL = 'Ask me out loud, or type it — either works.';
    KreplingKora.MAX_START_CHIPS = 4;
    KreplingKora.MAX_START_CHIP_CHARS = 40;   // longer is not a suggestion: the relay's answer is not used
    KreplingKora.MAX_START_LINE_CHARS = 300;

    /** The relay's answer as Start can show it, { line, chips } (chips null: the general ones), or null. */
    KreplingKora.readStart = function (j) {
        var K = KreplingKora;
        if (!j || typeof j.line !== 'string' || j.line.length > K.MAX_START_LINE_CHARS) return null;
        if (j.chips !== null && !Array.isArray(j.chips)) return null;
        var chips = (j.chips || []).filter(function (c) { return typeof c === 'string' && c && c.length <= K.MAX_START_CHIP_CHARS; });
        return { line: j.line, chips: chips.length ? chips.slice(0, K.MAX_START_CHIPS) : null };
    };

    /** The Start this visit last fetched for this store, or null. */
    KreplingKora.keptStart = function () {
        var K = KreplingKora;
        try {
            var kept = JSON.parse(sessionStorage.getItem(K.SK_START) || 'null');
            return kept && kept.token === K.cfg.token ? K.readStart(kept.start) : null;
        } catch (e) { return null; }
    };

    /** Keeps `start` for this visit's next pages (not kept where sessionStorage is blocked: fetched again). */
    KreplingKora.keepStart = function (start) {
        try { sessionStorage.setItem(KreplingKora.SK_START, JSON.stringify({ token: KreplingKora.cfg.token, start: start })); } catch (e) {}
    };

    /**
     * Shows the kept Start at once and asks the relay for the store's current one (no cached copy:
     * the greeting may have changed a moment ago). It is drawn when it differs and Start is showing.
     */
    KreplingKora.loadStart = function () {
        var K = KreplingKora, cfg = K.cfg, base = K.relayHttpBase(cfg.relayUrl);
        K.state.start = K.keptStart();
        if (!base || !cfg.token || !window.fetch) return;
        fetch(base + '/api/v2/start?token=' + encodeURIComponent(cfg.token), { cache: 'no-cache' })
            .then(function (r) { return r.ok || r.status === 404 ? r.json() : null; })   // 404: no Start, or Kora is off
            .then(function (j) {
                if (j && j.error === K.KORA_OFF) { K.koraOff(); return; }
                var start = K.readStart(j);
                if (start) K.showStart(start);
            })
            .catch(function (err) { console.warn('[Kora] the store\'s Start line and suggestions not loaded: ' + err); });
    };

    /**
     * Takes the relay's Start. If it changed and Start is showing, Start is drawn again; with the panel
     * open, its entrance plays again so the new line doesn't jump in.
     */
    KreplingKora.showStart = function (start) {
        var K = KreplingKora, S = K.state;
        var changed = JSON.stringify(start) !== JSON.stringify(S.start);
        S.start = start;
        K.keepStart(start);
        if (!changed || !K.el.chatEl.querySelector('.kora-start')) return;
        K.renderTranscripts();
        if (S.panelOpen) K.playGreeting();
    };

    /** A new chat's Start: drawn at once, the store's line and suggestions asked for again (KAI-180), its entrance played. */
    KreplingKora.showFreshStart = function () {
        var K = KreplingKora;
        K.loadStart();
        K.renderTranscripts();
        K.playGreeting();
    };

    // ── Chat transcript ────────────────────────────────────────────────────────

    KreplingKora.renderTranscripts = function () {
        var K = KreplingKora, S = K.state, chatEl = K.el.chatEl, typing = K.otpTyping();
        chatEl.innerHTML = '';
        if (S.transcripts.length === 0 && !S.card) chatEl.appendChild(K.startBlock());
        S.transcripts.forEach(function (t) { chatEl.appendChild(K.messageEl(t)); });
        var last = S.transcripts[S.transcripts.length - 1];
        // None under the order, a QR code, Paid or the verification card: the design's checkout frames (12–14) have none.
        var checkout = last && (last.order || last.qr || last.paid || K.otpShownOn(last));
        if (last && last.followups && !S.card && !checkout) chatEl.appendChild(K.followupsEl(last));
        if (S.card) chatEl.appendChild(K.cardEl(S.card));
        K.updateThinking();
        chatEl.scrollTop = chatEl.scrollHeight;
        K.otpRefocus(typing);   // the shopper keeps typing in the verification card through Kora's words
    };

    // ── Cards: what went wrong, and the way on ─────────────────────────────────
    // One at a time, after the last message, until the next message. They aren't part of the
    // transcript, so they don't come back on the next page.
    KreplingKora.CARDS = {
        snag: {
            tone: 'error', icon: 'circleAlert', action: 'retry', link: 'Ask again',
            title: 'Oops! I lost my train of thought', text: 'That one’s on me. Your question is still here.',
        },
        offline: {
            tone: 'error', icon: 'circleAlert', action: 'retry', link: 'Try again',
            title: 'I can’t reach the shop right now', text: 'Check your connection and I’ll pick up where we left off.',
        },
        // "Try again" asks the browser for the microphone again (session.js retryMic).
        mic: {
            tone: 'warning', icon: 'triangleAlert', action: 'mic-retry', link: 'Try again',
            title: 'I can’t hear you yet',
            text: 'Tap the 🔒 next to the web address, allow the microphone, then tap the mic again. Or just type below — I read too.',
        },
    };

    KreplingKora.cardEl = function (kind) {
        var K = KreplingKora, c = K.CARDS[kind];
        var card = K.node('div', 'kora-card kora-card--' + c.tone);
        card.setAttribute('role', 'alert');
        var tile = K.node('span', 'kora-card__icon');
        tile.innerHTML = K.icon(c.icon, 18);
        card.appendChild(tile);
        var body = K.node('div', 'kora-card__body');
        body.appendChild(K.node('p', 'kora-card__title', c.title));
        body.appendChild(K.node('p', 'kora-card__text', c.text));
        var link = K.node('button', 'kora-card__link', c.link);
        link.type = 'button';
        link.setAttribute('data-kora-action', c.action);
        body.appendChild(link);
        card.appendChild(body);
        return card;
    };

    // ── Thinking: three dots and a line that changes every 2s, until Kora answers ──
    KreplingKora.THINKING_LINES = ['Checking the shelves…', 'Comparing a few options…', 'Almost there…'];
    KreplingKora.THINKING_LINE_MS = 2000;

    /** Kora is working on an answer: the shopper's words are the last thing in the chat. */
    KreplingKora.isThinking = function () {
        var s = KreplingKora.state.voiceState;
        return (s === 'thinking' || s === 'connecting') && KreplingKora.isThinkingFor(s);
    };

    /** Whether, in voice state `s`, the chat ends on the shopper's words still waiting for Kora. */
    KreplingKora.isThinkingFor = function (s) {
        var S = KreplingKora.state, last = S.transcripts[S.transcripts.length - 1];
        return s === S.voiceState && !!last && last.role === 'user' && !S.turnAria;
    };

    /** Shows or hides the thinking row to match the state; its line keeps its place across redraws. */
    KreplingKora.updateThinking = function () {
        var K = KreplingKora, S = K.state, chatEl = K.el.chatEl;
        var row = chatEl.querySelector('.kora-thinking');
        if (!K.isThinking()) {
            if (row) row.remove();
            if (S.thinkingTimer) clearInterval(S.thinkingTimer);
            S.thinkingTimer = 0;
            S.thinkingLine = 0;
            return;
        }
        if (!row) {
            chatEl.appendChild(K.thinkingRow());
            chatEl.scrollTop = chatEl.scrollHeight;
        }
        if (!S.thinkingTimer) S.thinkingTimer = setInterval(K.nextThinkingLine, K.THINKING_LINE_MS);
    };

    KreplingKora.thinkingRow = function () {
        var K = KreplingKora;
        var row = K.node('div', 'kora-msg kora-msg--aria kora-thinking');
        row.appendChild(K.node('span', 'kora-orb kora-msg__orb'));
        var body = K.node('div', 'kora-thinking__body');
        var dots = K.node('span', 'kora-thinking__dots');
        for (var i = 0; i < 3; i++) dots.appendChild(K.node('i', ''));
        body.appendChild(dots);
        body.appendChild(K.node('span', 'kora-thinking__line', K.THINKING_LINES[K.state.thinkingLine]));
        row.appendChild(body);
        return row;
    };

    /** The next line, ending on the last one ("Almost there…") however long the answer takes. */
    KreplingKora.nextThinkingLine = function () {
        var K = KreplingKora, S = K.state;
        S.thinkingLine = Math.min(S.thinkingLine + 1, K.THINKING_LINES.length - 1);
        var line = K.el.chatEl.querySelector('.kora-thinking__line');
        if (line) line.textContent = K.THINKING_LINES[S.thinkingLine];
    };

    /** Start: Kora's orb, "Hey, I’m Kora", a line about what she does, and suggestions to tap. */
    KreplingKora.startBlock = function () {
        var K = KreplingKora;
        var block = K.node('div', 'kora-start');
        block.appendChild(K.node('span', 'kora-orb kora-start__orb'));
        block.appendChild(K.node('p', 'kora-start__title', 'Hey, I’m Kora'));
        var start = K.state.start, line = start ? start.line : K.START_LINE;
        block.appendChild(K.node('p', 'kora-start__text', line ? line + ' ' + K.START_TAIL : K.START_TAIL));
        var chips = K.node('div', 'kora-chips');
        (start && start.chips || K.QUICK_PROMPTS).forEach(function (p) {
            var chip = K.node('button', 'kora-chip', p);
            chip.type = 'button';
            chips.appendChild(chip);
        });
        block.appendChild(chips);
        return block;
    };

    // ── Start's entrance (first open, and a new chat) ──────────────────────────
    // The greeting appears word by word, then the suggestions fade up one after another. It's all
    // laid out from the start, only invisible, so nothing shifts as it appears.
    KreplingKora.GREETING_WORD_MS = 40;
    KreplingKora.CHIP_STAGGER_MS  = 80;

    /** Plays Start's entrance, if Start is showing. */
    KreplingKora.playGreeting = function () {
        var K = KreplingKora, block = K.el.chatEl.querySelector('.kora-start');
        if (!block) return;
        block.classList.add('kora-start--intro');
        var delay = K.revealWords(block.querySelector('.kora-start__title'), 0);
        delay = K.revealWords(block.querySelector('.kora-start__text'), delay);
        Array.prototype.forEach.call(block.querySelectorAll('.kora-chip'), function (chip, i) {
            chip.style.animationDelay = delay + i * K.CHIP_STAGGER_MS + 'ms';
        });
    };

    /** Puts each word of `el` in a span that appears GREETING_WORD_MS after the last, from `start` ms; returns where it ends. */
    KreplingKora.revealWords = function (el, start) {
        var K = KreplingKora, words = el.textContent.split(' ');
        el.textContent = '';
        words.forEach(function (word, i) {
            if (i > 0) el.appendChild(document.createTextNode(' '));
            var span = el.appendChild(K.node('span', 'kora-word', word));
            span.style.animationDelay = start + i * K.GREETING_WORD_MS + 'ms';
        });
        return start + words.length * K.GREETING_WORD_MS;
    };

    /** One message: the shopper's in a bubble, Kora's (and the widget's own lines) after her orb. */
    KreplingKora.messageEl = function (t) {
        var K = KreplingKora;
        var d = K.node('div', 'kora-msg kora-msg--' + t.role);
        if (t.role === 'user') {
            d.textContent = t.text;
            // Still being heard: the words show lighter, trailing off, until the shopper pauses.
            var S = K.state;
            if (t === S.turnUser && K.micOn() && !S.turnAria && S.voiceState !== 'thinking') {
                d.classList.add('kora-msg--live');
                K.liveText(d, t);
            }
            return d;
        }
        d.appendChild(K.node('span', 'kora-orb kora-msg__orb'));
        d.appendChild(K.node('div', 'kora-msg__text', t.text));
        if (t.products) K.appendProducts(d, t);
        if (t.order || t.qr || t.paid) K.appendCheckout(d, t);
        if (K.otpShownOn(t)) d.appendChild(K.otpEl(K.state.otp));
        return d;
    };

    /** The bubble `d` of words still being heard (`t`): the words new since the last redraw fade in. */
    KreplingKora.liveText = function (d, t) {
        var S = KreplingKora.state, shown = S.liveShown;
        var kept = shown && shown.t === t && t.text.indexOf(shown.text) === 0 ? shown.text : '';
        d.textContent = kept;
        if (t.text.length > kept.length) d.appendChild(KreplingKora.node('span', 'kora-msg__new', t.text.slice(kept.length)));
        S.liveShown = { t: t, text: t.text };
    };

    /** An element with a class and, optionally, text (set as text, never as markup). */
    KreplingKora.node = function (tag, className, text) {
        var n = document.createElement(tag);
        n.className = className;
        if (text !== undefined) n.textContent = text;
        return n;
    };

    KreplingKora.mergeUserTranscript = function (existing, incoming) {
        if (!existing) return incoming;
        if (incoming === existing || existing.slice(-incoming.length) === incoming) return existing;
        // Gemini can stream either a cumulative transcript or individual fragments.
        if (incoming.indexOf(existing) === 0) return incoming;
        if (existing.indexOf(incoming) === 0) return existing;

        // Preserve a split proper name such as "Ko" + "ra" without running
        // normal words together. Punctuation belongs directly after the prior text.
        var lastWord = existing.match(/([A-Za-z]+)$/);
        var joinsName = lastWord && /^[a-z]{1,3}(?:[,.!?]|$)/.test(incoming) &&
            /^[A-Z]/.test(lastWord[1]);
        var separator = /^[,.;:!?]/.test(incoming) || joinsName ? '' : ' ';
        return existing + separator + incoming;
    };

    // Captions and Kora's words stream in as fragments, and the shopper's caption can arrive after
    // Kora has started (or even finished) answering. Each reply is kept in one bubble (a new one
    // after every turn_reset), and a caption that arrives late is placed before the reply it led to.
    // This turn's bubbles are state.turnAria / state.turnUser; the last turn's reply is prevAria.
    // isFragment: Gemini's pieces of the shopper's spoken words, whose spacing is already right.
    KreplingKora.addMsg = function (text, role, isFragment) {
        var K = KreplingKora, S = K.state;
        // A fragment keeps its own leading space: that is where the word boundary lives. Trimming it
        // turned "policies" into "poli cie s" (as the Shopify widget found).
        var clean = isFragment ? String(text || '').replace(/\s+$/, '') : String(text || '').trim();
        if (!clean.trim()) return;
        S.card = '';   // the conversation has moved on from the last problem
        if (role === 'aria') {
            S.lastKoraWordsAt = Date.now();
            K.dropStandIn();
            var reply = S.turnAria || K.cutReply();
            if (reply) reply.text = reply.text ? reply.text + ' ' + clean : clean;
            else { S.turnAria = { role: 'aria', text: clean }; S.transcripts.push(S.turnAria); }
            K.placePendingCards();   // an order or QR code that came before her words (checkout.js)
        } else if (role === 'user') {
            S.lastShopperWordsAt = Date.now();
            K.addUserCaption(clean, isFragment);
        } else {
            S.transcripts.push({ role: role, text: clean });
        }
        K.renderTranscripts();
    };

    KreplingKora.addUserCaption = function (clean, isFragment) {
        var K = KreplingKora, S = K.state;
        if (S.turnUser && S.transcripts.indexOf(S.turnUser) !== -1) {
            S.turnUser.text = isFragment
                ? S.turnUser.text + clean                          // Gemini increments: add nothing
                : K.mergeUserTranscript(S.turnUser.text, clean);   // Nova Sonic whole utterances
            return;
        }
        S.turnUser = { role: 'user', text: clean };
        // Kora's greeting (her first turn) answers nobody, so a caption never goes before it.
        var before = S.turnAria
            || (!S.prevHadUser && S.prevAria && S.ariaTurns > 1 && Date.now() - S.lastResetAt < K.LATE_CAPTION_MS ? S.prevAria : null);
        var at = before ? S.transcripts.indexOf(before) : -1;
        if (at !== -1) S.transcripts.splice(at, 0, S.turnUser);
        else S.transcripts.push(S.turnUser);
        if (before === S.prevAria) S.prevHadUser = true;
    };

    /**
     * The widget's own "Taking you to cart…" (navigate.js): a line in Kora's place until her words come,
     * which take its place, on this page or the next (QA, 5 Dec: Gemini moves the page first and speaks
     * after, so the line and her words both showed). With no words from her, it stays.
     */
    KreplingKora.addStandIn = function (text) {
        var K = KreplingKora;
        K.startNewTurn();
        K.state.transcripts.push({ role: 'aria', text: text, standIn: true });
        K.renderTranscripts();
    };

    KreplingKora.dropStandIn = function () {
        var transcripts = KreplingKora.state.transcripts, last = transcripts[transcripts.length - 1];
        if (last && last.standIn) transcripts.pop();
    };

    // A turn ends when Kora has spoken. (turn_reset also comes after a tool call, before she
    // answers; that one keeps the shopper's words with the reply that follows.)
    KreplingKora.startNewTurn = function () {
        var S = KreplingKora.state;
        S.cutReply = null;
        if (!S.turnAria) return;
        S.prevAria = S.turnAria; S.prevHadUser = !!S.turnUser; S.lastResetAt = Date.now(); S.ariaTurns++;
        S.turnAria = null;
        S.turnUser = null;
    };

    /**
     * A message the shopper sends Kora (typed, or a card's button): a turn of its own, at the end of the chat. When it
     * cuts her reply short, her words already on their way still belong to that reply, so they join it above the
     * message (cutReply) instead of starting a bubble under it (shop2, 10 Dec: "Pay here," and then, under "Pay on my
     * phone.", "or on your phone if that's").
     */
    KreplingKora.startShopperTurn = function () {
        var K = KreplingKora, S = K.state, cut = S.turnAria;
        K.startNewTurn();
        S.prevHadUser = true;
        S.turnUser = null;
        if (cut) S.cutReply = { reply: cut, until: Date.now() + K.LATE_WORDS_MS };
    };

    // Her words still on their way come before the relay's barge_in or turn_reset, and either ends the wait (session.js).
    // The Nova Sonic fallback sends neither when she had already finished, so the wait also ends after LATE_WORDS_MS:
    // on shop2 her last words came 10 ms after the message, and her next reply's first ones 0.85 s after it.
    KreplingKora.LATE_WORDS_MS = 500;

    /** The reply the shopper's message cut short, while her words already on their way may still come; else null. */
    KreplingKora.cutReply = function () {
        var S = KreplingKora.state, cut = S.cutReply;
        return cut && Date.now() < cut.until && S.transcripts.indexOf(cut.reply) !== -1 ? cut.reply : null;
    };

    // ── Session persistence (transcript for display; the cookie for reconnect is in core.js) ──
    KreplingKora.saveTranscript = function () {
        try { sessionStorage.setItem(KreplingKora.SK_TRANSCRIPT, JSON.stringify(KreplingKora.state.transcripts)); } catch (e) {}
    };

    KreplingKora.loadTranscript = function () {
        var S = KreplingKora.state;
        try {
            var s = sessionStorage.getItem(KreplingKora.SK_TRANSCRIPT);
            if (s) {
                sessionStorage.removeItem(KreplingKora.SK_TRANSCRIPT);
                var arr = JSON.parse(s);
                if (Array.isArray(arr) && arr.length > 0) {
                    S.transcripts = arr;
                    return true;
                }
            }
        } catch (e) {}
        return false;
    };

    KreplingKora.partsLoaded = (KreplingKora.partsLoaded || []).concat('chat');
})();

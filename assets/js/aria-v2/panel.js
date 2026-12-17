/**
 * Kora Voice Widget v2 — part 2 of 12: the launcher and panel DOM, the launcher stepping
 * aside on checkout, the voice state the panel shows and the feedback toast.
 * See aria-v2/core.js for the layout.
 */
(function () {
    'use strict';

    window.KreplingKora = window.KreplingKora || {};

    // Start's suggestions until the store's own come from the relay, or when they can't (chat.js loadStart).
    KreplingKora.QUICK_PROMPTS   = ['What’s new?', 'Show me products', 'Under $100', 'Help me choose'];
    KreplingKora.FOCUS_DELAY_MS  = 50;     // focus after the panel's open transition has started
    KreplingKora.FEEDBACK_MS     = 3000;   // how long a toast stays up
    KreplingKora.PLACEHOLDER           = 'Ask Kora anything…';
    KreplingKora.LISTENING_PLACEHOLDER = 'Listening… or type here';

    // ── Icons (Lucide-style line icons, as in the design) ──────────────────────
    KreplingKora.ICON_PATHS = {
        mic:      '<path d="M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3Z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><line x1="12" x2="12" y1="19" y2="22"/>',
        arrowUp:  '<path d="m5 12 7-7 7 7"/><path d="M12 19V5"/>',
        pen:      '<path d="M12 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.375 2.625a1 1 0 0 1 3 3l-9.013 9.014a2 2 0 0 1-.853.505l-2.873.84a.5.5 0 0 1-.62-.62l.84-2.873a2 2 0 0 1 .506-.852z"/>',
        bag:      '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/>',
        x:        '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
        shield:   '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/>',
        circleAlert:   '<circle cx="12" cy="12" r="10"/><line x1="12" x2="12" y1="8" y2="12"/><line x1="12" x2="12.01" y1="16" y2="16"/>',
        circleCheck:   '<circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/>',
        triangleAlert: '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
        box:      '<path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/>',
    };

    /** An icon as SVG markup, `size` px square. */
    KreplingKora.icon = function (name, size) {
        return '<svg width="' + size + '" height="' + size + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" ' +
            'stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + KreplingKora.ICON_PATHS[name] + '</svg>';
    };

    // ── DOM construction ───────────────────────────────────────────────────────
    KreplingKora.launcherHtml = function () {
        var K = KreplingKora;
        return '<span class="kora-orb kora-launch__orb" aria-hidden="true"></span>' +
            '<span class="kora-launch__pill">' +
                '<span class="kora-launch__title">' + K.icon('mic', 16) + 'Ask Kora</span>' +
                '<span class="kora-launch__sub">Shopping help, by voice or text</span>' +
            '</span>';
    };

    KreplingKora.panelTopHtml = function () {
        var K = KreplingKora;
        return '<div class="kora-top">' +
                '<span class="kora-orb kora-top__orb" aria-hidden="true"></span>' +
                '<div class="kora-top__id">' +
                    '<span class="kora-top__title">Kora</span>' +
                    '<span class="kora-state"><i class="kora-state__dot" aria-hidden="true"></i><span class="kora-state__text">Ready to help</span></span>' +
                '</div>' +
                '<div class="kora-top__actions">' +
                    '<button class="kora-top__btn kora-top__new" aria-label="New chat">' + K.icon('pen', 18) + '</button>' +
                    '<button class="kora-top__btn kora-top__cart" aria-label="Cart">' + K.icon('bag', 18) +
                        '<span class="kora-top__cart-count" style="display:none">0</span>' +
                    '</button>' +
                    '<button class="kora-top__btn kora-top__close" aria-label="Close">' + K.icon('x', 18) + '</button>' +
                '</div>' +
            '</div>';
    };

    KreplingKora.panelBodyHtml = function () {
        var K = KreplingKora;
        return '<div class="kora-chat" aria-live="polite"></div>' +
            '<div class="kora-composer">' +
                '<div class="kora-composer__row">' +
                    '<div class="kora-type-wrap">' +
                        '<textarea class="kora-input" placeholder="' + K.PLACEHOLDER + '" rows="1" aria-label="Message Kora"></textarea>' +
                    '</div>' +
                    '<div class="kora-composer__btns">' +
                        '<button class="kora-mic" aria-label="Start voice">' + K.icon('mic', 16) +
                            '<span class="kora-mic__rings" aria-hidden="true"><i></i><i></i><i></i></span>' +
                        '</button>' +
                        '<button class="kora-send" aria-label="Send" tabindex="-1" aria-hidden="true">' + K.icon('arrowUp', 16) + '</button>' +
                    '</div>' +
                '</div>' +
                '<p class="kora-foot-note">' + K.icon('shield', 12) + 'Kora never asks for card numbers or passwords.</p>' +
            '</div>';
    };

    /** "End this chat?", over the whole panel; asked only while Kora is listening. */
    KreplingKora.confirmHtml = function () {
        return '<div class="kora-confirm">' +
                '<div class="kora-confirm__box" role="alertdialog" aria-modal="true" ' +
                    'aria-labelledby="kora-confirm-title" aria-describedby="kora-confirm-text">' +
                    '<div class="kora-confirm__top">' +
                        '<p class="kora-confirm__title" id="kora-confirm-title">End this chat?</p>' +
                        '<p class="kora-confirm__text" id="kora-confirm-text">I’ll stop listening. Anything in your cart stays there.</p>' +
                        '<button class="kora-confirm__x" aria-label="Keep chatting">' + KreplingKora.icon('x', 18) + '</button>' +
                    '</div>' +
                    '<div class="kora-confirm__actions">' +
                        '<button class="kora-confirm__keep">Keep chatting</button>' +
                        '<button class="kora-confirm__end">End chat</button>' +
                    '</div>' +
                '</div>' +
            '</div>';
    };

    /**
     * Builds the launcher and the panel, in that order, and keeps refs in `el`. Kora is
     * always the design's purple: the store's button colour (cfg.accentColor) isn't applied.
     */
    KreplingKora.buildDom = function () {
        var K = KreplingKora;
        var launcher = document.createElement('button');
        launcher.id = 'kora-launch';
        launcher.setAttribute('aria-label', 'Ask Kora');
        launcher.innerHTML = K.launcherHtml();
        document.body.appendChild(launcher);

        var panel = document.createElement('div');
        panel.id = 'kora-panel';
        panel.setAttribute('role', 'dialog');
        panel.setAttribute('aria-label', 'Kora');
        panel.setAttribute('tabindex', '-1');   // can take the keyboard itself on open (openPanel), but Tab passes it by
        panel.innerHTML = K.panelTopHtml() + K.panelBodyHtml() + K.confirmHtml();
        panel.addEventListener('keydown', function (e) { K.onPanelKey(e); });
        document.body.appendChild(panel);

        K.el = K.elementRefs(launcher, panel);
    };

    KreplingKora.elementRefs = function (launcher, panel) {
        return {
            launcher:    launcher,
            panel:       panel,
            stateEl:     panel.querySelector('.kora-state__text'),
            chatEl:      panel.querySelector('.kora-chat'),
            composer:    panel.querySelector('.kora-composer'),
            typeWrap:    panel.querySelector('.kora-type-wrap'),
            typeInput:   panel.querySelector('.kora-input'),
            micBtn:      panel.querySelector('.kora-mic'),
            sendBtn:     panel.querySelector('.kora-send'),
            cartCountEl: panel.querySelector('.kora-top__cart-count'),
            cartBtn:     panel.querySelector('.kora-top__cart'),
            newChatBtn:  panel.querySelector('.kora-top__new'),
            closeBtn:    panel.querySelector('.kora-top__close'),
            confirm:     panel.querySelector('.kora-confirm'),
            confirmKeepBtn: panel.querySelector('.kora-confirm__keep'),
            confirmEndBtn:  panel.querySelector('.kora-confirm__end'),
            confirmXBtn:    panel.querySelector('.kora-confirm__x'),
        };
    };

    /**
     * The mic and Send share one spot, and only one shows: Send while there's text in the field. The other one is
     * see-through and can't be clicked (kora-panel.css), so it is also taken out of the tab order and hidden from
     * screen readers: the keyboard only meets the button on screen (Benny's QA, C8: the hidden Send measured 19×19).
     */
    KreplingKora.setComposerText = function (hasText) {
        var K = KreplingKora, el = K.el;
        el.composer.classList.toggle('has-text', hasText);
        K.setButtonShown(el.sendBtn, hasText);
        K.setButtonShown(el.micBtn, !hasText);
    };

    KreplingKora.setButtonShown = function (button, shown) {
        if (shown) {
            button.removeAttribute('tabindex');
            button.removeAttribute('aria-hidden');
        } else {
            button.setAttribute('tabindex', '-1');
            button.setAttribute('aria-hidden', 'true');
        }
    };

    // ── Launcher on checkout ───────────────────────────────────────────────────
    // The launcher always rests where the design puts it, 24px from the corner (16px on phones): it
    // doesn't move for the store's buttons or text (user decision, 4 Dec). On checkout the shopper's
    // fields run the whole height of the page: where a column of fields reaches the launcher's corner
    // (tablet widths, or a form on the right), Kora steps aside like she does on phones. Only the field
    // columns count, so on a wide screen with the order summary in her corner she stays. (Counting the
    // whole checkout hid her at every width on WooCommerce's block checkout, which spans the page.) A
    // layout without these columns: the whole checkout counts, as before.
    KreplingKora.LAUNCHER_CHECK_MS = 1000;   // the page can change under it (cart updates, notices)
    KreplingKora.CHECKOUT_FORM = '.kp-fullpage-grid, form.woocommerce-checkout, .wc-block-checkout';
    KreplingKora.CHECKOUT_FIELD_COLUMNS = '.wc-block-checkout__main, form.woocommerce-checkout #customer_details, ' +
        'form.woocommerce-checkout #order_review, .kp-fullpage-grid [data-kp-fullpage]';
    KreplingKora.checkoutUnderLauncher = function (l) {
        var K = KreplingKora, body = document.body.classList;
        if (!body.contains('woocommerce-checkout') || body.contains('woocommerce-order-received')) return false;
        var columns = document.querySelectorAll(K.CHECKOUT_FIELD_COLUMNS);
        var parts = columns.length ? columns : document.querySelectorAll(K.CHECKOUT_FORM);
        return Array.prototype.some.call(parts, function (el) {
            var r = el.getBoundingClientRect();
            return r.width && r.right > l.left - 8 && r.left < l.right + 8;
        });
    };

    KreplingKora.checkLauncherAside = function () {
        var K = KreplingKora, launcher = K.el.launcher;
        K.state.launcherCheckQueued = false;
        if (launcher.style.display === 'none') return;
        var box = launcher.getBoundingClientRect();
        if (!box.width) return;
        launcher.classList.toggle('kora-launch--aside', K.checkoutUnderLauncher(box));
    };

    KreplingKora.queueLauncherCheck = function () {
        var K = KreplingKora;
        if (K.state.launcherCheckQueued) return;
        K.state.launcherCheckQueued = true;
        requestAnimationFrame(K.checkLauncherAside);
    };

    KreplingKora.installLauncherCheck = function () {
        var K = KreplingKora;
        window.addEventListener('scroll', K.queueLauncherCheck, { passive: true });
        window.addEventListener('resize', K.queueLauncherCheck);
        window.addEventListener('load', K.queueLauncherCheck);
        if (window.ResizeObserver) new ResizeObserver(K.queueLauncherCheck).observe(document.documentElement);
        K.queueLauncherCheck();
        setInterval(K.queueLauncherCheck, K.LAUNCHER_CHECK_MS);
    };

    // ── Panel open/close ───────────────────────────────────────────────────────
    KreplingKora.openPanel = function () {
        var K = KreplingKora, el = K.el;
        K.state.panelOpen = true;
        el.panel.classList.add('is-open');
        el.launcher.style.display = 'none';
        // The badge shows the store's cart as it is now: the shopper may have changed it without Kora.
        K.refreshCartCount();
        // Start's entrance plays on the first open on a page (and on a new chat), not on every reopen.
        if (!K.state.greeted) {
            K.state.greeted = true;
            K.playGreeting();
        }
        // With a mouse the field takes the keyboard. On touch screens it doesn't, as that would bring up the on-screen
        // keyboard, so the panel itself does: with nothing in it focused, Tab went to the page behind the sheet
        // (Benny's QA, 11 Dec, 390 px).
        var hover = window.matchMedia && window.matchMedia('(hover: hover)').matches;
        setTimeout(function () { (hover ? el.typeInput : el.panel).focus(); }, K.FOCUS_DELAY_MS);
        K.markModal();
    };

    KreplingKora.closePanel = function () {
        var K = KreplingKora, S = K.state, hadFocus = K.el.panel.contains(document.activeElement);
        S.panelOpen = false;
        K.el.panel.classList.remove('is-open');
        K.el.launcher.style.display = S.koraOff ? 'none' : '';   // Kora switched off: no way back in on this page
        // The keyboard goes back to the launcher, which brings the panel back, instead of to the top of the page with
        // the panel gone (Benny's QA, C8). Only when the keyboard was in the panel, and not with Kora switched off.
        if (hadFocus && !S.koraOff) K.el.launcher.focus();
        K.markModal();
        // Closing ends the session, so a snag or offline card no longer applies; a blocked mic still does.
        if (S.card && S.card !== 'mic') {
            S.card = '';
            K.renderTranscripts();
        }
        if (S.voiceState !== 'idle') K.endSession();
    };

    /**
     * Keys in the panel. Esc closes it as the × does, so while Kora is listening "End this chat?" asks first (Benny's
     * QA, C8). Not inside that question, which takes Esc as Keep chatting itself, nor while it's open, nor while an
     * input method is composing, where Esc cancels the composition. Tab stays in the open panel (markModal).
     */
    KreplingKora.onPanelKey = function (e) {
        var K = KreplingKora, el = K.el;
        if (e.key === 'Tab') K.keepTabInside(e);
        if (e.key !== 'Escape' || e.isComposing || el.confirm.classList.contains('is-open')) return;
        if (e.target && e.target.closest && e.target.closest('.kora-confirm')) return;
        e.preventDefault();
        K.endChatThen(K.closePanel, el.closeBtn);
    };

    // ── The open panel as a modal dialog ──
    // While it's open the panel is a modal dialog at every width: aria-modal, and Tab stays in it (Benny's QA, C8, as
    // he asked; user decision, 11 Dec). On a desktop the page beside it stays visible, but screen readers and the
    // keyboard keep to the panel until it closes.
    KreplingKora.TAB_STOPS = 'button, textarea, input, select, a[href], [tabindex]';

    /** aria-modal while the panel is open: set on open, taken off on close. */
    KreplingKora.markModal = function () {
        var K = KreplingKora, panel = K.el.panel;
        if (K.state.panelOpen) panel.setAttribute('aria-modal', 'true');
        else panel.removeAttribute('aria-modal');
    };

    /** What Tab can reach in the panel: on screen, not taken out of the tab order, not in "End this chat?" while it's shut. */
    KreplingKora.tabStops = function () {
        var K = KreplingKora;
        return Array.prototype.filter.call(K.el.panel.querySelectorAll(K.TAB_STOPS), function (node) {
            return !node.disabled && node.getAttribute('tabindex') !== '-1' && node.getClientRects().length > 0 &&
                !node.closest('.kora-confirm:not(.is-open)');
        });
    };

    /**
     * Tab and Shift+Tab move to the panel's next and previous stop, going round at the ends. The widget moves the
     * keyboard itself rather than leaving it to the browser, whose order differs: Safari's Tab skips buttons, so it
     * never reached the last stop and went on from the field to the page behind (Benny's QA, 11 Dec, WebKit).
     */
    KreplingKora.keepTabInside = function (e) {
        var stops = KreplingKora.tabStops();
        if (!stops.length) return;
        e.preventDefault();
        KreplingKora.nextStop(stops, document.activeElement, e.shiftKey).focus();
    };

    KreplingKora.DOC_FOLLOWING = 4;   // Node.DOCUMENT_POSITION_FOLLOWING: `node` comes after (or inside) the one asked

    /**
     * The stop after `at` (before it when `back`), going round at the ends. `at` may be no stop: the panel itself
     * (focused on open on touch screens), or a button that has just turned off. Then the page order decides.
     */
    KreplingKora.nextStop = function (stops, at, back) {
        var i = stops.indexOf(at), n = stops.length;
        if (i !== -1) return stops[(i + (back ? n - 1 : 1)) % n];
        var after = stops.filter(function (node) {
            return at.compareDocumentPosition(node) & KreplingKora.DOC_FOLLOWING;
        });
        if (!back) return after[0] || stops[0];
        return n > after.length ? stops[n - after.length - 1] : stops[n - 1];
    };

    // ── Kora switched off ──────────────────────────────────────────────────────
    // The relay's words when the merchant has switched Kora off: on a new connection (error), at the shopper's next
    // turn in an open one (session_end) and from /api/v2/start (404). The plugin leaves the widget out of the next page.
    KreplingKora.KORA_OFF = 'Kora is not live on this store';
    KreplingKora.KORA_OFF_CLOSE_MS = 3000;   // time to read her last line before the panel closes

    /**
     * Kora was switched off: her last line says so, then the panel closes and the launcher goes for this page, with no
     * reconnect or retry (connect and sendTextMessage check state.koraOff). The line is not saved with the chat.
     * Benny's 17 Dec list (a should); the moment to read the line before the close was the user's choice (10 Dec).
     */
    KreplingKora.koraOff = function () {
        var K = KreplingKora, S = K.state;
        if (S.koraOff) return;
        S.koraOff = true;
        K.clearSessionCookie();
        if (!S.panelOpen) {
            K.el.launcher.style.display = 'none';
            return;
        }
        K.startNewTurn();
        S.card = '';
        S.transcripts.push({ role: 'aria', text: K.KORA_OFF });
        K.renderTranscripts();
        setTimeout(function () { if (S.panelOpen) K.closePanel(); }, K.KORA_OFF_CLOSE_MS);
    };

    // ── Voice state: the header's status line ──────────────────────────────────
    // The design's wording; the dot is green when ready, purple while busy, red on a problem. There's
    // no "speaking" status: while Kora talks the header says she's ready to help.
    KreplingKora.STATUS = {
        ready:     { text: 'Ready to help', tone: 'ready' },
        listening: { text: 'I’m all ears…', tone: 'busy' },
        thinking:  { text: 'Thinking…', tone: 'busy' },
        waiting:   { text: 'Waiting for payment', tone: 'busy' },
        error:     { text: 'Hit a snag', tone: 'problem' },
        offline:   { text: 'Offline', tone: 'problem' },
    };

    /** The status a voice state shows: live means listening only while the microphone streams. */
    KreplingKora.statusFor = function (s) {
        var listening = KreplingKora.micOn();
        if (s === 'connecting' || s === 'thinking') return 'thinking';
        if (s !== 'error' && s !== 'offline' && KreplingKora.paymentWaiting()) return 'waiting';   // a QR code to pay (checkout.js)
        if (s === 'live') return listening ? 'listening' : 'ready';
        if (s === 'error' || s === 'offline') return s;
        return 'ready';
    };

    KreplingKora.setVoiceState = function (s) {
        var K = KreplingKora, el = K.el;
        var status = K.STATUS[K.statusFor(s)];
        K.state.voiceState = s;
        el.panel.dataset.state = s;
        el.panel.dataset.tone = status.tone;
        el.stateEl.textContent = status.text;
        // While the microphone streams, the mic is the rippling orb (tap it to stop) and the field says
        // typing still works; a text-only session keeps the plain mic.
        var listening = K.micOn();
        el.composer.classList.toggle('is-listening', listening);
        el.micBtn.setAttribute('aria-label', listening ? 'Stop voice' : 'Start voice');
        el.micBtn.classList.toggle('is-blocked', !!K.state.micBlocked);   // greyed, and a tap asks again
        el.typeInput.placeholder = listening ? K.LISTENING_PLACEHOLDER : K.PLACEHOLDER;
        // "End this chat?" is only asked while Kora is listening: when that stops, the question goes.
        if (!listening && K.state.pendingEnd) K.keepChatting();
        K.updateThinking();
    };

    /** Plays a one-off CSS animation (`className`) on `node`, again even if it played a moment ago. */
    KreplingKora.playOnce = function (node, className) {
        if (!node) return;
        node.classList.remove(className);
        node.getBoundingClientRect();   // the browser has to see the class gone before it's added again (SVG too)
        node.classList.add(className);
        node.addEventListener('animationend', function () { node.classList.remove(className); }, { once: true });
    };

    // ── Toast: dark, just under the header, gone after 3s; a new one replaces the last ──
    KreplingKora.showFeedback = function (text) {
        KreplingKora.showToast([KreplingKora.node('span', 'kora-feedback__text', text)]);
    };

    /** "In the bag! <name> added", with View cart. */
    KreplingKora.showAdded = function (name) {
        var K = KreplingKora;
        var icon = K.node('span', 'kora-feedback__icon');
        icon.innerHTML = K.icon('circleCheck', 16);
        var text = K.node('span', 'kora-feedback__text', name ? 'In the bag! ' + name + ' added' : 'In the bag!');
        var link = K.node('button', 'kora-feedback__link', 'View cart');
        link.type = 'button';
        link.addEventListener('click', K.openCart);
        K.showToast([icon, text, link]);
    };

    KreplingKora.showToast = function (parts) {
        var K = KreplingKora, panel = K.el.panel, last = panel.querySelector('.kora-feedback');
        if (last) last.remove();
        var toast = K.node('div', 'kora-feedback');
        toast.setAttribute('role', 'status');
        parts.forEach(function (part) { toast.appendChild(part); });
        panel.appendChild(toast);
        setTimeout(function () { toast.remove(); }, K.FEEDBACK_MS);
    };

    KreplingKora.partsLoaded = (KreplingKora.partsLoaded || []).concat('panel');
})();

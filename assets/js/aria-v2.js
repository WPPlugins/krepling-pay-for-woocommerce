/**
 * Kora Voice Widget v2 — Session Hold State
 * Uses relay v2: sends { type:'navigating' } before page navigation so the
 * Nova Sonic session stays alive on the server. Reconnects by including the
 * sessionId cookie in the WS URL — no re-greeting, buffered audio flushed.
 */
(function () {
    'use strict';

    var cfg = window.kreplingAria;
    if (!cfg) return;

    var BAR_COUNT    = 60;
    var SK_TRANSCRIPT = 'kora_transcript_v1';
    var CK_SESSION   = 'kora_session_id';   // cookie key for v2 session persistence
    var QUICK_PROMPTS = ["What's new?", 'Show me products', 'Under $100', 'Help me choose'];

    var isCheckoutPage = window.location.pathname.indexOf('/checkout') !== -1 &&
                         window.location.pathname.indexOf('/order-received') === -1;
    var isCartPage = window.location.pathname.indexOf('/cart') !== -1;
    var disableAutoOpen = !!(window.kreplingAria && window.kreplingAria.disableAutoOpen);

    // ── State ──────────────────────────────────────────────────────────────────
    var panelOpen      = false;
    var voiceState     = 'idle';
    var ws             = null;
    var audioCtx       = null;
    var micStream      = null;
    var processor      = null;
    var muted          = false;
    var playbackCtx    = null;
    var currentSource  = null;
    var audioQueue     = [];
    var isPlayingAudio = false;
    var suppressMicUntil = 0;
    var lastCartData   = null;
    var closingSession = false;
    var transcripts    = [];
    var typeVisible    = true;   // the text box is open by default (KRPL-500); the T button hides it
    var rafHandle      = 0;
    var frame          = 0;
    var cartCount      = 0;
    var pendingTexts   = [];
    var isSessionResume   = false;  // true when reconnecting to existing session
    var isNavigating      = false;  // true after sending 'navigating', until close
    var usedCheckoutKick  = false;  // true when event=checkout sent in WS URL (skip delayed cue)
    var reloadAfterTurn   = false;  // checkout page: reload once Kora finishes her reply to a cart change
    var nextPlayAt        = 0;      // AudioContext-time cursor for gap-free scheduled playback

    // ── Cookie helpers (sessionId survives page navigations) ───────────────────
    function setSessionCookie(id) {
        try {
            var expires = new Date(Date.now() + 90 * 60 * 1000).toUTCString(); // 90 min TTL
            document.cookie = CK_SESSION + '=' + encodeURIComponent(id) +
                '; path=/; expires=' + expires + '; SameSite=Lax';
        } catch (e) {}
    }

    function getSessionCookie() {
        try {
            var match = document.cookie.match('(?:^|;)\\s*' + CK_SESSION + '=([^;]+)');
            return match ? decodeURIComponent(match[1]) : '';
        } catch (e) { return ''; }
    }

    function clearSessionCookie() {
        try {
            document.cookie = CK_SESSION + '=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT; SameSite=Lax';
        } catch (e) {}
    }

    // ── DOM construction ───────────────────────────────────────────────────────
    var storeName = cfg.storeName || 'Your Store';

    if (cfg.accentColor) {
        document.documentElement.style.setProperty('--kora-accent', cfg.accentColor);
    }

    var launcher = document.createElement('button');
    launcher.id = 'kora-launch';
    launcher.innerHTML =
        '<div class="kora-launch__orb">' +
            '<div class="halo"></div><div class="halo"></div>' +
        '</div>' +
        '<div class="kora-launch__lbl">' +
            '<div class="l1">' +
                '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0">' +
                    '<path d="M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z"/>' +
                    '<path d="M19 10v2a7 7 0 0 1-14 0v-2"/>' +
                    '<line x1="12" y1="19" x2="12" y2="23"/><line x1="8" y1="23" x2="16" y2="23"/>' +
                '</svg>' +
                'Chat with Kora' +
            '</div>' +
            '<div class="l2">AI voice shopping assistant</div>' +
        '</div>';
    document.body.appendChild(launcher);

    // The launcher floats bottom-right; on a narrow screen it can sit on top of "Proceed to
    // checkout", "Update cart", the place-order button, a quantity box or a price. While any of
    // those is under it, lift the launcher just above them. Controls come first: if there's no
    // spot clear of the prices too, it stays clear of the controls.
    var AVOID = '.wc-proceed-to-checkout a, a.checkout-button, button[name="update_cart"], #place_order, ' +
        '.single_add_to_cart_button, .wc-block-cart__submit-button, .wc-block-components-checkout-place-order-button, ' +
        '[data-kp-pay-button], .kp-pay-button, .woocommerce-cart-form .quantity, .woocommerce-cart-form a.remove, ' +
        '.cart_totals a, .cart_totals button, .cart_totals select';
    var AVOID_TEXT = '.woocommerce-Price-amount, .wc-block-components-formatted-money-amount';
    var AVOID_MORE = '.woocommerce-cart-form .product-name a, .wc-block-cart-item__product a, footer a, [class*="footer"]:not(body):not(html) a';
    var avoidQueued = false;
    function visibleRects(selector) {
        return Array.prototype.map.call(document.querySelectorAll(selector), function (el) { return el.getBoundingClientRect(); })
            .filter(function (r) { return r.width && r.height && r.bottom > 0 && r.top < window.innerHeight; });
    }
    // How far to lift the launcher (resting at `l`) so it sits clear of every rect; -1 if that
    // needs more than `share` of the screen height (past that the shopper can scroll instead).
    function liftClearOf(l, rects, share) {
        var lift = 0, moved = true;
        while (moved) {
            moved = false;
            for (var i = 0; i < rects.length; i++) {
                var r = rects[i], top = l.top - lift, bottom = l.bottom - lift;
                if (r.left < l.right + 6 && r.right > l.left - 6 && r.top < bottom + 6 && r.bottom > top - 6) {
                    lift = l.bottom - r.top + 10;
                    moved = true;
                }
            }
            if (lift >= window.innerHeight * share) return -1;
        }
        return lift;
    }
    // On checkout the form's fields run the whole height of the page, so lifting can't help: when
    // the checkout reaches the launcher's corner (tablet widths), Kora steps aside like she does on
    // phones; on a wide screen there's free space beside the form and she stays.
    var CHECKOUT_FORM = '.kp-fullpage-grid, form.woocommerce-checkout, .wc-block-checkout';
    function checkoutUnderLauncher(l) {
        if (!document.body.classList.contains('woocommerce-checkout') || document.body.classList.contains('woocommerce-order-received')) return false;
        return Array.prototype.some.call(document.querySelectorAll(CHECKOUT_FORM), function (el) {
            var r = el.getBoundingClientRect();
            return r.width && r.right > l.left - 8 && r.left < l.right + 8;
        });
    }

    function keepLauncherClear() {
        avoidQueued = false;
        if (launcher.style.display === 'none') return;
        // Where it rests without a lift (from its CSS, since a lift may still be animating).
        var box = launcher.getBoundingClientRect();
        if (!box.width) return;
        var restBottom = window.innerHeight - (parseFloat(getComputedStyle(launcher).bottom) || 0);
        var l = { left: box.left, right: box.right, top: restBottom - launcher.offsetHeight, bottom: restBottom };
        launcher.classList.toggle('kora-launch--aside', checkoutUnderLauncher(l));
        // Clear as much as there's room for: controls + prices + product names, then controls +
        // prices, then controls only.
        var controls = visibleRects(AVOID), prices = visibleRects(AVOID_TEXT);
        var lift = liftClearOf(l, controls.concat(prices, visibleRects(AVOID_MORE)), 0.5);
        if (lift < 0) lift = liftClearOf(l, controls.concat(prices), 0.5);
        if (lift < 0) lift = liftClearOf(l, controls, 0.5);
        var next = lift > 0 ? 'translateY(' + (-lift) + 'px)' : '';
        if (launcher.style.transform !== next) launcher.style.transform = next;
    }
    function queueLauncherCheck() {
        if (avoidQueued) return;
        avoidQueued = true;
        requestAnimationFrame(keepLauncherClear);
    }
    window.addEventListener('scroll', queueLauncherCheck, { passive: true });
    window.addEventListener('resize', queueLauncherCheck);
    window.addEventListener('load', queueLauncherCheck);
    if (window.ResizeObserver) new ResizeObserver(queueLauncherCheck).observe(document.documentElement);
    queueLauncherCheck();
    setInterval(queueLauncherCheck, 1000);   // the page can change under it (cart updates, notices)

    var panel = document.createElement('div');
    panel.id = 'kora-panel';
    panel.innerHTML =
        '<div class="kora-aura a1"></div>' +
        '<div class="kora-aura a2"></div>' +
        '<div class="kora-top">' +
            '<button class="kora-top__close" aria-label="Close"><svg width="14" height="14" viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="1" y1="1" x2="11" y2="11"/><line x1="11" y1="1" x2="1" y2="11"/></svg></button>' +
            '<span class="kora-top__title"></span>' +
            '<button class="kora-top__cart" aria-label="Cart">' +
                '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' +
                    '<path d="M6 2L3 6v14a2 2 0 002 2h14a2 2 0 002-2V6l-3-4z"/>' +
                    '<line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 01-8 0"/>' +
                '</svg>' +
                '<span class="kora-top__cart-count" style="display:none">0</span>' +
            '</button>' +
        '</div>' +
        '<div class="kora-orb-wrap">' +
            '<div class="kora-orb" role="button" aria-label="Start voice"></div>' +
            '<div class="kora-bars"></div>' +
        '</div>' +
        '<div class="kora-state">Ready</div>' +
        '<div class="kora-chat"></div>' +
        '<div class="kora-quick">' +
            QUICK_PROMPTS.map(function (p) { return '<button>' + p + '</button>'; }).join('') +
        '</div>' +
        '<div class="kora-type-wrap show">' +
            '<textarea class="kora-input" placeholder="Type a message…" rows="1" aria-label="Message Kora"></textarea>' +
            '<button class="kora-send" aria-label="Send">' +
                '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="19" x2="12" y2="5"/><polyline points="5 12 12 5 19 12"/></svg>' +
            '</button>' +
        '</div>' +
        '<div class="kora-foot">' +
            '<button class="kora-mic" aria-label="Start voice">' + micIconSvg(false) + '</button>' +
            '<button class="kora-type-btn active" aria-label="Hide the text box" style="margin-left:auto">' +
                '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' +
                    '<polyline points="4 7 4 4 20 4 20 7"/>' +
                    '<line x1="9" y1="20" x2="15" y2="20"/>' +
                    '<line x1="12" y1="4" x2="12" y2="20"/>' +
                '</svg>' +
            '</button>' +
        '</div>';
    document.body.appendChild(panel);
    // Set panel title via textContent — never via innerHTML — so the store
    // name cannot inject markup even if it contains HTML characters.
    var titleEl = panel.querySelector('.kora-top__title');
    if (titleEl) {
        titleEl.textContent = 'Kora · ' + storeName;
    }

    // QR overlay
    var qrOverlay = document.createElement('div');
    qrOverlay.id = 'kora-qr-overlay';
    qrOverlay.innerHTML =
        '<div class="kora-qr-card">' +
            '<button class="kora-qr-close" aria-label="Cancel"><svg width="12" height="12" viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="1" y1="1" x2="11" y2="11"/><line x1="11" y1="1" x2="1" y2="11"/></svg></button>' +
            '<div class="kora-qr-head">' +
                '<h3>Complete your order</h3>' +
            '</div>' +
            '<img class="kora-qr-img" src="" alt="Payment QR code" width="220" height="220">' +
            '<p class="kora-qr-hint">Scan with your phone to enter shipping &amp; payment info</p>' +
        '</div>';
    document.body.appendChild(qrOverlay);

    // Build waveform bars
    var barsEl = panel.querySelector('.kora-bars');
    for (var b = 0; b < BAR_COUNT; b++) {
        barsEl.appendChild(document.createElement('i'));
    }

    // ── Element refs ───────────────────────────────────────────────────────────
    var stateEl    = panel.querySelector('.kora-state');
    var chatEl     = panel.querySelector('.kora-chat');
    var quickEl    = panel.querySelector('.kora-quick');
    var typeWrap   = panel.querySelector('.kora-type-wrap');
    var typeInput  = panel.querySelector('.kora-input');
    var micBtn     = panel.querySelector('.kora-mic');
    var typeBtn    = panel.querySelector('.kora-type-btn');
    var sendBtn    = panel.querySelector('.kora-send');
    var orbEl      = panel.querySelector('.kora-orb');
    var cartCountEl= panel.querySelector('.kora-top__cart-count');
    var cartBtn    = panel.querySelector('.kora-top__cart');
    var closeBtn   = panel.querySelector('.kora-top__close');
    var qrImg      = qrOverlay.querySelector('.kora-qr-img');
    var qrCloseBtn = qrOverlay.querySelector('.kora-qr-close');
    var barEls     = Array.prototype.slice.call(barsEl.querySelectorAll('i'));

    // ── SVG helpers ────────────────────────────────────────────────────────────
    function micIconSvg(active) {
        if (active) {
            return '<svg viewBox="0 0 24 24" fill="currentColor"><rect x="6" y="6" width="12" height="12" rx="2"/></svg>';
        }
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' +
            '<path d="M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z"/>' +
            '<path d="M19 10v2a7 7 0 0 1-14 0v-2"/>' +
            '<line x1="12" y1="19" x2="12" y2="23"/><line x1="8" y1="23" x2="16" y2="23"/>' +
            '</svg>';
    }

    // ── Panel open/close ───────────────────────────────────────────────────────
    function openPanel() {
        panelOpen = true;
        panel.classList.add('is-open');
        launcher.style.display = 'none';
        startAnimation();
        if (typeVisible && window.matchMedia && window.matchMedia('(hover: hover)').matches) {
            setTimeout(function () { typeInput.focus(); }, 50);
        }
    }

    function closePanel() {
        panelOpen = false;
        panel.classList.remove('is-open');
        launcher.style.display = '';
        stopAnimation();
        if (voiceState !== 'idle') endSession();
    }

    // ── Voice state ────────────────────────────────────────────────────────────
    var STATE_LABELS = {
        idle: 'Ready', connecting: 'Connecting', live: 'Listening',
        thinking: 'Thinking', speaking: 'Speaking', error: 'Error',
    };

    function setVoiceState(s) {
        voiceState = s;
        panel.dataset.state = s;
        stateEl.textContent = STATE_LABELS[s] || 'Ready';
        orbEl.classList.toggle('live', s === 'live' || s === 'speaking');
        // Show stop icon only when mic is actually streaming, not text-only live
        var micActive = !!micStream || s === 'connecting';
        micBtn.classList.toggle('active', micActive);
        micBtn.innerHTML = micIconSvg(micActive);
    }

    // ── Waveform animation ─────────────────────────────────────────────────────
    function startAnimation() {
        if (rafHandle) return;
        function animate() {
            frame++;
            var isLive       = voiceState === 'live' || voiceState === 'speaking';
            var isConnecting = voiceState === 'connecting';
            var baseEnergy   = isLive ? 1 : isConnecting ? 0.4 : 0.12;
            for (var idx = 0; idx < barEls.length; idx++) {
                var bar    = barEls[idx];
                var angle  = (idx / BAR_COUNT) * Math.PI * 2;
                var noise  = Math.sin(frame * 0.06 + idx * 0.4) * 0.5 +
                             Math.sin(frame * 0.13 + idx * 0.7) * 0.3 +
                             Math.sin(frame * 0.22 + idx * 1.1) * 0.2;
                var energy = baseEnergy * (0.3 + 0.7 * Math.abs(noise));
                var h      = 8 + energy * (isLive ? 44 : isConnecting ? 20 : 8);
                bar.style.height    = h + 'px';
                bar.style.opacity   = String(0.3 + energy * 0.7);
                bar.style.transform = 'rotate(' + (angle * 180 / Math.PI) + 'deg) translateY(' + (-65 - h / 2) + 'px)';
            }
            rafHandle = requestAnimationFrame(animate);
        }
        rafHandle = requestAnimationFrame(animate);
    }

    function stopAnimation() {
        if (rafHandle) { cancelAnimationFrame(rafHandle); rafHandle = 0; }
    }

    // ── Chat transcript ────────────────────────────────────────────────────────
    function renderTranscripts() {
        chatEl.innerHTML = '';
        if (transcripts.length === 0) {
            var g = document.createElement('p');
            g.className   = 'kora-chat__greeting';
            g.textContent = (cfg && cfg.greeting) || "Hi, I'm Kora. How can I help you today?";
            chatEl.appendChild(g);
        } else {
            transcripts.forEach(function (t) {
                var d = document.createElement('div');
                d.className   = 'kora-msg kora-msg--' + t.role;
                d.textContent = t.text;
                chatEl.appendChild(d);
            });
        }
        chatEl.scrollTop = chatEl.scrollHeight;
        quickEl.classList.toggle('hide', transcripts.length > 0);
    }

    function mergeUserTranscript(existing, incoming) {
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
    }

    // Captions and Kora's words stream in as fragments, and the shopper's caption can arrive after
    // Kora has started (or even finished) answering. Each reply is kept in one bubble (a new one
    // after every turn_reset), and a caption that arrives late is placed before the reply it led to.
    var turnAria = null, turnUser = null;      // this turn's bubbles
    var prevAria = null, prevHadUser = true, lastResetAt = 0, ariaTurns = 0;

    function addMsg(text, role) {
        var clean = String(text || '').trim();
        if (!clean) return;
        if (role === 'aria') {
            if (turnAria) turnAria.text += ' ' + clean;
            else { turnAria = { role: 'aria', text: clean }; transcripts.push(turnAria); }
        } else if (role === 'user') {
            if (turnUser && transcripts.indexOf(turnUser) !== -1) {
                turnUser.text = mergeUserTranscript(turnUser.text, clean);
            } else {
                turnUser = { role: 'user', text: clean };
                // Kora's greeting (her first turn) answers nobody, so a caption never goes before it.
                var before = turnAria
                    || (!prevHadUser && prevAria && ariaTurns > 1 && Date.now() - lastResetAt < 2500 ? prevAria : null);
                var at = before ? transcripts.indexOf(before) : -1;
                if (at !== -1) transcripts.splice(at, 0, turnUser);
                else transcripts.push(turnUser);
                if (before === prevAria) prevHadUser = true;
            }
        } else {
            transcripts.push({ role: role, text: clean });
        }
        renderTranscripts();
    }

    // A turn ends when Kora has spoken. (turn_reset also comes after a tool call, before she
    // answers; that one keeps the shopper's words with the reply that follows.)
    function startNewTurn() {
        if (!turnAria) return;
        prevAria = turnAria; prevHadUser = !!turnUser; lastResetAt = Date.now(); ariaTurns++;
        turnAria = null;
        turnUser = null;
    }

    // ── Session persistence (transcript for display, cookie for reconnect) ─────
    function saveTranscript() {
        try { sessionStorage.setItem(SK_TRANSCRIPT, JSON.stringify(transcripts)); } catch (e) {}
    }

    function loadTranscript() {
        try {
            var s = sessionStorage.getItem(SK_TRANSCRIPT);
            if (s) {
                sessionStorage.removeItem(SK_TRANSCRIPT);
                var arr = JSON.parse(s);
                if (Array.isArray(arr) && arr.length > 0) {
                    transcripts = arr;
                    return true;
                }
            }
        } catch (e) {}
        return false;
    }

    // ── Cart helpers ───────────────────────────────────────────────────────────
    function updateCartCount(count) {
        cartCount = parseInt(count, 10) || 0;
        cartCountEl.textContent  = cartCount;
        cartCountEl.style.display = cartCount > 0 ? '' : 'none';
    }

    // After Kora changes the cart, bring the store page up to date so the shopper never sees
    // (or pays) a stale total, without cutting Kora off (KRPL-496/498: a reload 1.5 s after the
    // change ended the conversation mid-sentence).
    // - Classic cart page: swap in the cart from a fresh copy of the page, like WooCommerce's own
    //   "Update cart" does. Block cart: the cart store refetches.
    // - Checkout: totals come from the server, so the page reloads once Kora has finished her reply
    //   (turn_reset), as a Kora navigation so the session carries on.
    // - Other pages refresh the header/mini cart in place.
    function syncStoreCart() {
        var body = document.body.classList;
        if (body.contains('woocommerce-checkout') && !body.contains('woocommerce-order-received')) {
            reloadAfterTurn = true;
            setTimeout(function () { if (reloadAfterTurn) reloadForCart(); }, 12000);
            return;
        }
        if (window.jQuery) window.jQuery(document.body).trigger('wc_fragment_refresh');
        try {
            var store = window.wp && window.wp.data && window.wp.data.dispatch('wc/store/cart');
            if (store && store.invalidateResolutionForStore) store.invalidateResolutionForStore();
        } catch (e) {}
        if (body.contains('woocommerce-cart')) refreshClassicCart();
    }

    function refreshClassicCart() {
        var current = document.querySelector('.woocommerce-cart-form, .wc-empty-cart-message, .cart-empty');
        var wrap = current && current.closest('.woocommerce');
        if (!wrap) return;
        fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store' })
            .then(function (res) { return res.ok ? res.text() : null; })
            .then(function (html) {
                if (!html) return;
                var doc = new DOMParser().parseFromString(html, 'text/html');
                var fresh = doc.querySelector('.woocommerce-cart-form, .wc-empty-cart-message, .cart-empty');
                var freshWrap = fresh && fresh.closest('.woocommerce');
                if (!freshWrap) return;
                wrap.innerHTML = freshWrap.innerHTML;
                if (window.jQuery) window.jQuery(document.body).trigger('updated_wc_div');
            })
            .catch(function () {});
    }

    function reloadForCart() {
        reloadAfterTurn = false;
        try { sessionStorage.setItem('kora_suppress_checkout_cue', '1'); } catch (e) {}
        doNavigate(window.location.href);
    }

    // The WooCommerce cart as Kora sees it (get_cart and the result of remove_from_cart).
    function storeApiBase() {
        return (cfg.cartEndpoint || '').replace(/\/add-item$/, '');
    }

    function readCart() {
        return fetch(storeApiBase(), { credentials: 'same-origin', cache: 'no-store' })
            .then(function (res) { return res.ok ? res.json() : null; });
    }

    function cartSummary(cart) {
        if (!cart || !Array.isArray(cart.items)) return null;
        var minor = cart.totals && cart.totals.currency_minor_unit !== undefined ? parseInt(cart.totals.currency_minor_unit, 10) : 2;
        var money = function (v) { return (parseInt(v || '0', 10) / Math.pow(10, minor)).toFixed(minor); };
        return {
            items: cart.items.map(function (i) {
                return {
                    product_id: i.id, name: i.name, quantity: i.quantity,
                    price: i.prices ? money(i.prices.price) : '',
                };
            }),
            items_count: cart.items_count || 0,
            total: cart.totals ? money(cart.totals.total_price) : '',
            currency: cart.totals ? cart.totals.currency_code : '',
        };
    }

    function describeCart(summary) {
        if (!summary || summary.items.length === 0) return 'The cart is empty.';
        return 'The cart has ' + summary.items.map(function (i) {
            return i.quantity + ' × ' + i.name + ' (product_id ' + i.product_id + ')';
        }).join(', ') + '; total ' + summary.total + ' ' + summary.currency + '.';
    }

    function handleGetCart() {
        return readCart().then(function (cart) {
            var summary = cartSummary(cart);
            if (!summary) return { success: false, message: "Couldn't read the cart. Try again." };
            updateCartCount(summary.items_count);
            return { success: true, message: describeCart(summary), cart: summary };
        }).catch(function () {
            return { success: false, message: "Couldn't read the cart. Try again." };
        });
    }

    function handleAddToCart(args) {
        var productId = args.product_id;
        var quantity  = args.quantity || 1;
        if (!productId) return Promise.resolve({ success: false, message: 'No product ID' });

        return fetch(cfg.cartEndpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Nonce': cfg.nonce },
            body: JSON.stringify({ id: productId, quantity: quantity }),
        }).then(function (res) {
            if (res.ok) {
                return res.clone().json().catch(function () { return null; }).then(function (data) {
                    if (data) {
                        lastCartData = data;
                        if (data.items_count) updateCartCount(data.items_count);
                    }
                    showFeedback('Added to cart!');
                    syncStoreCart();
                    return { success: true };
                });
            }
            return res.json().catch(function () { return {}; }).then(function (err) {
                var msg = err.message || res.statusText;
                showFeedback('Could not add: ' + msg);
                return { success: false, message: msg };
            });
        }).catch(function () {
            showFeedback('Network error adding to cart.');
            return { success: false, message: 'Network error' };
        });
    }

    // Removes a product, or `quantity` of it (KRPL-498). With more than one in the cart and no
    // quantity, nothing is removed: Kora is told to ask the shopper how many first.
    function handleRemoveFromCart(args) {
        var productId = parseInt(args.product_id, 10);
        if (!productId) return Promise.resolve({ success: false, message: 'No product ID' });
        var wanted = parseInt(args.quantity, 10) || 0;
        var base = storeApiBase();

        return readCart().then(function (cart) {
            var items = (cart && cart.items) || [];
            var item = items.find(function (i) { return i.id === productId; });
            if (!item) {
                return { success: false, message: 'That product is not in the cart. ' + describeCart(cartSummary(cart)), cart: cartSummary(cart) };
            }
            if (!wanted && item.quantity > 1) {
                return {
                    success: false, needs_quantity: true, cart: cartSummary(cart),
                    message: 'The cart has ' + item.quantity + ' × ' + item.name + '. Nothing was removed: ask the shopper whether to remove all ' +
                        item.quantity + ' or how many, then call remove_from_cart again with quantity.',
                };
            }
            var removeAll = !wanted || wanted >= item.quantity;
            var request = removeAll
                ? { path: '/remove-item', body: { key: item.key } }
                : { path: '/update-item', body: { key: item.key, quantity: item.quantity - wanted } };
            return fetch(base + request.path, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Nonce': cfg.nonce },
                body: JSON.stringify(request.body),
            }).then(function (res) {
                return res.json().catch(function () { return null; }).then(function (data) {
                    if (!res.ok) {
                        var msg = (data && data.message) || res.statusText;
                        showFeedback('Could not remove: ' + msg);
                        return { success: false, message: msg };
                    }
                    var summary = cartSummary(data);
                    if (summary) updateCartCount(summary.items_count);
                    showFeedback('Removed from cart!');
                    syncStoreCart();
                    var removed = removeAll ? item.quantity : wanted;
                    return {
                        success: true, cart: summary,
                        message: 'Removed ' + removed + ' × ' + item.name + '. ' + describeCart(summary),
                    };
                });
            });
        }).catch(function () {
            showFeedback('Network error removing from cart.');
            return { success: false, message: 'Network error' };
        });
    }

    // ── Navigation helpers ─────────────────────────────────────────────────────
    var storeBase = (cfg.storeUrl || '').replace(/\/$/, '');

    // Wait for audio playback to finish (up to 6 s), then call cb.
    // This ensures Kora finishes her sentence before the page navigates.
    function whenAudioDone(cb) {
        if (!isPlayingAudio) { cb(); return; }
        var deadline = Date.now() + 6000;
        var poll = setInterval(function () {
            if (!isPlayingAudio || Date.now() >= deadline) {
                clearInterval(poll);
                cb();
            }
        }, 80);
    }

    // Signal the relay to hold the session, then navigate.
    // Waits for current audio to finish so Kora's sentence isn't cut off.
    function doNavigate(url) {
        if (micStream) {
            try { sessionStorage.setItem('kora_resume_voice', '1'); } catch (e) {}
        }
        try { sessionStorage.setItem('kora_navigating', '1'); } catch (e) {}
        saveTranscript();
        whenAudioDone(function () {
            isNavigating = true;
            if (ws && ws.readyState === WebSocket.OPEN) {
                ws.send(JSON.stringify({ type: 'navigating' }));
            }
            setTimeout(function () { window.location.href = url; }, 200);
        });
    }

    function handleNavigatePage(args) {
        var dest = (args.destination || args.page || '').toLowerCase();
        var url  = null;
        if      (dest === 'cart')                url = storeBase + '/cart/';
        else if (dest === 'shop' || dest === 'store') url = storeBase + '/shop/';
        else if (dest === 'checkout')            url = storeBase + '/checkout/';
        else if (dest === 'home')                url = storeBase + '/';
        else if (args.url)                       url = args.url;

        if (url) {
            if (dest === 'checkout') {
                // Suppress the auto [SYSTEM: shopper on checkout] cue on arrival —
                // Kora already has context from this conversation and may have
                // already called initiate_payment in the same turn.
                try { sessionStorage.setItem('kora_suppress_checkout_cue', '1'); } catch (e) {}
            }
            addMsg('Taking you to ' + dest + '…', 'aria');
            doNavigate(url);
        }
    }

    function handleNavigateToProduct(args) {
        var url  = args.url;
        var name = args.product_name || 'the product page';
        if (!url) return;
        addMsg('Sure! Taking you to the ' + name + ' page now.', 'aria');
        doNavigate(url);
    }

    // ── QR Payment ────────────────────────────────────────────────────────────
    function handleInitiatePayment(args) {
        var paymentUrl = args.paymentUrl;
        if (!paymentUrl) return;
        var qrSrc = 'https://api.qrserver.com/v1/create-qr-code/?size=220x220&margin=10&data=' +
                    encodeURIComponent(paymentUrl);
        qrImg.src = qrSrc;
        qrOverlay.classList.add('show');
        sendCartSnapshot(args.uuid);
    }

    // The QR opens this store's checkout on another device with the cart rebuilt from the relay.
    // Kora only knows what it added itself, so send the real WooCommerce cart (ids + quantities;
    // WooCommerce prices it again on the other device).
    function sendCartSnapshot(uuid) {
        if (!uuid) return;
        fetch('/wp-json/wc/store/v1/cart', { credentials: 'include' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (cart) {
                if (!cart || !Array.isArray(cart.items) || !ws || ws.readyState !== WebSocket.OPEN) return;
                var items = cart.items.map(function (item) { return { product_id: item.id, qty: item.quantity }; });
                if (items.length) ws.send(JSON.stringify({ type: 'cart_snapshot', uuid: uuid, items: items }));
            })
            .catch(function () {});
    }

    function handlePaymentConfirmed(args) {
        qrOverlay.classList.remove('show');
        var redirectUrl = args && args.redirectUrl;
        if (redirectUrl) {
            addMsg('Payment confirmed! Taking you to your order confirmation…', 'system');
            saveTranscript();
            clearSessionCookie();
            sessionStorage.setItem('kora_payment_confirmed', '1');
            setTimeout(function () { window.location.href = redirectUrl; }, 1000);
        } else {
            addMsg('Payment confirmed! Your order has been placed.', 'aria');
        }
    }

    // ── Feedback toast ─────────────────────────────────────────────────────────
    function showFeedback(text) {
        var el = document.createElement('div');
        el.className   = 'kora-feedback';
        el.textContent = text;
        document.body.appendChild(el);
        setTimeout(function () { el.remove(); }, 3000);
    }

    // ── Audio: capture ─────────────────────────────────────────────────────────
    var TARGET_RATE = 16000;

    function downsampleTo16k(float32, fromRate) {
        if (fromRate === TARGET_RATE) return float32;
        var ratio  = fromRate / TARGET_RATE;
        var outLen = Math.round(float32.length / ratio);
        var out    = new Float32Array(outLen);
        for (var i = 0; i < outLen; i++) {
            var src  = i * ratio;
            var idx  = Math.floor(src);
            var frac = src - idx;
            out[i]   = (idx + 1 < float32.length)
                ? float32[idx] * (1 - frac) + float32[idx + 1] * frac
                : float32[idx];
        }
        return out;
    }

    function startMic() {
        return navigator.mediaDevices.getUserMedia({
            audio: { channelCount: 1, echoCancellation: true, noiseSuppression: true, autoGainControl: true },
            video: false,
        }).then(function (stream) {
            micStream = stream;
            audioCtx  = new (window.AudioContext || window.webkitAudioContext)();
            var resume = audioCtx.state === 'suspended' ? audioCtx.resume() : Promise.resolve();
            return resume.then(function () {
                var nativeRate  = audioCtx.sampleRate;
                var source      = audioCtx.createMediaStreamSource(micStream);
                var bufferSize  = Math.pow(2, Math.round(Math.log2(nativeRate * 0.256)));
                processor       = audioCtx.createScriptProcessor(bufferSize, 1, 1);

                processor.onaudioprocess = function (e) {
                    if (muted || !ws || ws.readyState !== WebSocket.OPEN) return;
                    if (isPlayingAudio || Date.now() < suppressMicUntil) return;
                    var float32   = e.inputBuffer.getChannelData(0);
                    var resampled = downsampleTo16k(float32, nativeRate);
                    var int16     = float32ToInt16(resampled);
                    ws.send(JSON.stringify({ type: 'audio', data: arrayBufferToBase64(int16.buffer) }));
                };

                var silentGain = audioCtx.createGain();
                silentGain.gain.value = 0;
                source.connect(processor);
                processor.connect(silentGain);
                silentGain.connect(audioCtx.destination);
            });
        });
    }

    function stopMic() {
        if (processor)  { processor.disconnect(); processor = null; }
        if (micStream)  { micStream.getTracks().forEach(function (t) { t.stop(); }); micStream = null; }
        if (audioCtx)   { audioCtx.close().catch(function () {}); audioCtx = null; }
    }

    // ── Audio: playback ────────────────────────────────────────────────────────
    // Buffers are scheduled ahead-of-time using precise AudioContext timestamps
    // so consecutive chunks play back-to-back without gaps (no crackling).
    function enqueueAudio(pcmBuf) {
        if (!playbackCtx) {
            playbackCtx = new (window.AudioContext || window.webkitAudioContext)({ sampleRate: 24000 });
            nextPlayAt  = playbackCtx.currentTime;
        }
        var int16    = new Int16Array(pcmBuf);
        var float32  = int16ToFloat32(int16);
        var audioBuf = playbackCtx.createBuffer(1, float32.length, 24000);
        audioBuf.copyToChannel(float32, 0);

        var src  = playbackCtx.createBufferSource();
        var gain = playbackCtx.createGain();
        src.buffer = audioBuf;
        gain.gain.value = 0.82;
        src.connect(gain);
        gain.connect(playbackCtx.destination);

        // Schedule at nextPlayAt or now+2ms, whichever is later
        var startAt = Math.max(playbackCtx.currentTime + 0.002, nextPlayAt);
        src.start(startAt);
        nextPlayAt = startAt + audioBuf.duration;

        isPlayingAudio   = true;
        suppressMicUntil = Date.now() + 200;
        setVoiceState('speaking');
        currentSource = src;

        src.onended = function () {
            // Only clear speaking state when no future audio is scheduled
            if (playbackCtx && nextPlayAt <= playbackCtx.currentTime + 0.05) {
                currentSource    = null;
                isPlayingAudio   = false;
                suppressMicUntil = Date.now() + 300;
                if (voiceState === 'speaking' || voiceState === 'thinking') setVoiceState('live');
            }
        };
    }

    function stopAudioPlayback() {
        audioQueue = [];
        if (currentSource) {
            try { currentSource.stop(); } catch (e) {}
            currentSource = null;
        }
        isPlayingAudio   = false;
        suppressMicUntil = Date.now() + 500;
        nextPlayAt       = 0;
        if (playbackCtx) {
            playbackCtx.close().catch(function () {});
            playbackCtx = null;
        }
        if (voiceState === 'speaking') setVoiceState('live');
    }

    // ── WebSocket message handler ──────────────────────────────────────────────
    function handleMessage(event) {
        var msg;
        try { msg = JSON.parse(event.data); } catch (e) { return; }

        switch (msg.type) {
            case 'session_init':
                // Store sessionId in cookie so next page can reconnect to same session
                if (msg.sessionId) setSessionCookie(msg.sessionId);
                break;

            case 'audio':
                if (msg.data) enqueueAudio(base64ToArrayBuffer(msg.data));
                break;

            case 'transcript':
                if (msg.role === 'user') {
                    // Filter hidden system cues — don't show in transcript
                    if (msg.text && msg.text.substring(0, 8) === '[SYSTEM:') break;
                    addMsg(msg.text, 'user');
                    if (voiceState === 'live') setVoiceState('thinking');
                } else {
                    addMsg(msg.text, 'aria');
                }
                break;

            case 'command':
                if (msg.name === 'add_to_cart') {
                    handleAddToCart(msg.args || {}).then(function (result) {
                        if (msg.toolUseId && ws && ws.readyState === WebSocket.OPEN) {
                            ws.send(JSON.stringify({
                                type: 'tool_result', toolUseId: msg.toolUseId,
                                success: result.success, message: result.message || '',
                            }));
                        }
                    });
                } else if (msg.name === 'remove_from_cart' || msg.name === 'get_cart') {
                    var cartTool = msg.name === 'get_cart' ? handleGetCart : handleRemoveFromCart;
                    cartTool(msg.args || {}).then(function (result) {
                        if (msg.toolUseId && ws && ws.readyState === WebSocket.OPEN) {
                            ws.send(JSON.stringify({
                                type: 'tool_result', toolUseId: msg.toolUseId,
                                success: result.success, message: result.message || '',
                                cart: result.cart || null, needs_quantity: !!result.needs_quantity,
                            }));
                        }
                    });
                } else if (msg.name === 'navigate_to_page') {
                    handleNavigatePage(msg.args || {});
                } else if (msg.name === 'navigate_to_product') {
                    handleNavigateToProduct(msg.args || {});
                } else if (msg.name === 'initiate_payment') {
                    handleInitiatePayment(msg.args || {});
                } else if (msg.name === 'payment_confirmed') {
                    handlePaymentConfirmed(msg.args || {});
                }
                break;

            case 'barge_in':
                stopAudioPlayback();
                break;

            case 'turn_reset':
                // Kora finished a reply: her next words start a new bubble. If the reply followed
                // a cart change on checkout, reload now.
                startNewTurn();
                if (reloadAfterTurn) whenAudioDone(reloadForCart);
                break;

            case 'error':
                addMsg('Error: ' + (msg.message || 'Something went wrong.'), 'error');
                setVoiceState('error');
                break;

            case 'session_end':
                clearSessionCookie();
                endSession();
                break;

            case 'ready':
                setVoiceState('live');
                if (!isSessionResume) {
                    addMsg('⚠️ Never share your card number or passwords by voice.', 'system');
                }
                isSessionResume = false;
                while (pendingTexts.length > 0) {
                    sendTextViaWS(pendingTexts.shift());
                }
                // Checkout page: send silent system cue so Kora proactively offers QR.
                // Express checkout always sends its cue regardless of how we connected.
                // Suppressed when Kora navigated here via navigate_to_page("checkout") —
                // conversation already has context; avoid double-speech on arrival.
                if (isCheckoutPage) {
                    var suppressCue = false;
                    try {
                        suppressCue = !!sessionStorage.getItem('kora_suppress_checkout_cue');
                        if (suppressCue) sessionStorage.removeItem('kora_suppress_checkout_cue');
                    } catch (ex) {}
                    // Express checkout: relay pre-generates QR via &express=1 — no text cue needed.
                    // Non-express without checkout kick: send shopper-on-checkout cue.
                    if (!suppressCue && !usedCheckoutKick) {
                        setTimeout(function () {
                            if (ws && ws.readyState === WebSocket.OPEN) {
                                ws.send(JSON.stringify({ type: 'text', data: '[SYSTEM: shopper on checkout]' }));
                            }
                        }, 600);
                    }
                    usedCheckoutKick = false;
                }
                break;
        }
    }

    // ── WebSocket connect/disconnect ───────────────────────────────────────────
    function connect(withMic, kickEvent, isExpress) {
        if (ws && (ws.readyState === WebSocket.OPEN || ws.readyState === WebSocket.CONNECTING)) return;
        setVoiceState('connecting');

        var micPromise = withMic ? startMic() : Promise.resolve();

        micPromise.then(function () {
            var url = (cfg.relayUrl || '').replace(/\/$/, '') + '?token=' + encodeURIComponent(cfg.token);
            // caps=cart: this widget answers get_cart and remove_from_cart with a quantity.
            // scope: the pages Kora is on, so she doesn't send the shopper somewhere without her.
            url += '&caps=cart';
            if (cfg.scope) url += '&scope=' + encodeURIComponent(cfg.scope);

            var paymentConfirmedEvent = sessionStorage.getItem('kora_payment_confirmed_event');
            if (paymentConfirmedEvent) {
                url += '&event=payment_confirmed';
                sessionStorage.removeItem('kora_payment_confirmed_event');
            } else if (kickEvent) {
                url += '&event=' + encodeURIComponent(kickEvent);
                if (kickEvent === 'checkout') usedCheckoutKick = true;
                if (isExpress) url += '&express=1';
            } else {
                // Check for existing session to reattach (v2 hold state)
                var existingSessionId = getSessionCookie();
                if (existingSessionId) {
                    url += '&sessionId=' + encodeURIComponent(existingSessionId);
                    isSessionResume = true;
                }
            }

            ws = new WebSocket(url);

            ws.onopen    = function () {};
            ws.onmessage = handleMessage;

            ws.onclose = function () {
                stopMic();
                stopAudioPlayback();
                // If we sent 'navigating', the WS close is expected — don't reset state
                if (!isNavigating && !closingSession && panelOpen) {
                    setVoiceState('idle');
                }
                closingSession = false;
                isNavigating   = false;
            };

            ws.onerror = function () {
                addMsg('Connection error. Please try again.', 'error');
                setVoiceState('error');
            };
        }).catch(function () {
            addMsg('Microphone access denied. Please allow microphone access to use voice.', 'error');
            setVoiceState('error');
        });
    }

    function endSession() {
        closingSession = true;
        clearSessionCookie();
        if (ws) {
            try {
                if (ws.readyState === WebSocket.OPEN) ws.send(JSON.stringify({ type: 'end' }));
            } catch (e) {}
            ws.close();
            ws = null;
        }
        stopMic();
        stopAudioPlayback();
        setVoiceState('idle');
    }

    function sendTextViaWS(text) {
        if (ws && ws.readyState === WebSocket.OPEN) {
            ws.send(JSON.stringify({ type: 'text', data: text }));
        }
    }

    function sendTextMessage(text) {
        if (!text) return;
        // Typed words always go at the end, in a bubble of their own.
        startNewTurn();
        prevHadUser = true;
        turnUser = null;
        addMsg(text, 'user');
        if (ws && ws.readyState === WebSocket.OPEN) {
            sendTextViaWS(text);
        } else {
            pendingTexts.push(text);
            connect(false);
        }
    }

    // ── Button handlers ────────────────────────────────────────────────────────
    launcher.addEventListener('click', function () { openPanel(); });
    closeBtn.addEventListener('click', function () { closePanel(); });

    function activateMic() {
        if (ws && ws.readyState === WebSocket.OPEN) {
            startMic().then(function () {
                setVoiceState('live'); // refresh button now micStream is set
            }).catch(function () {
                addMsg('Microphone access denied.', 'error');
            });
        } else { connect(true); }
    }

    orbEl.addEventListener('click', function () {
        if (micStream) endSession(); else activateMic();
    });

    micBtn.addEventListener('click', function () {
        if (micStream) endSession(); else activateMic();
    });

    typeBtn.addEventListener('click', function () {
        typeVisible = !typeVisible;
        typeWrap.classList.toggle('show', typeVisible);
        typeBtn.classList.toggle('active', typeVisible);
        typeBtn.setAttribute('aria-label', typeVisible ? 'Hide the text box' : 'Type message');
        if (typeVisible) {
            setTimeout(function () {
                typeInput.focus();
                chatEl.scrollTop = chatEl.scrollHeight;
            }, 50);
        }
    });

    function sendTyped() {
        var text = typeInput.value.trim();
        if (text) sendTextMessage(text);
        typeInput.value = '';
    }

    typeInput.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            sendTyped();
        }
    });
    sendBtn.addEventListener('click', function () { sendTyped(); typeInput.focus(); });

    quickEl.querySelectorAll('button').forEach(function (btn) {
        btn.addEventListener('click', function () { sendTextMessage(btn.textContent); });
    });

    cartBtn.addEventListener('click', function () {
        window.location.href = storeBase + '/cart/';
    });

    qrCloseBtn.addEventListener('click', function () {
        qrOverlay.classList.remove('show');
    });

    // ── Utility functions ──────────────────────────────────────────────────────
    function float32ToInt16(f32) {
        var out = new Int16Array(f32.length);
        for (var i = 0; i < f32.length; i++) {
            var s = Math.max(-1, Math.min(1, f32[i]));
            out[i] = s < 0 ? s * 0x8000 : s * 0x7FFF;
        }
        return out;
    }

    function int16ToFloat32(i16) {
        var out = new Float32Array(i16.length);
        for (var i = 0; i < i16.length; i++) { out[i] = i16[i] / 32768.0; }
        return out;
    }

    function arrayBufferToBase64(buf) {
        var bytes  = new Uint8Array(buf);
        var binary = '';
        for (var i = 0; i < bytes.byteLength; i++) binary += String.fromCharCode(bytes[i]);
        return btoa(binary);
    }

    function base64ToArrayBuffer(b64) {
        var binary = atob(b64);
        var buf    = new ArrayBuffer(binary.length);
        var view   = new Uint8Array(buf);
        for (var i = 0; i < binary.length; i++) view[i] = binary.charCodeAt(i);
        return buf;
    }

    // ── On page load: restore transcript and reconnect if session cookie exists ─
    var paymentConfirmed = sessionStorage.getItem('kora_payment_confirmed');
    if (paymentConfirmed) {
        sessionStorage.removeItem('kora_payment_confirmed');
        sessionStorage.setItem('kora_payment_confirmed_event', '1');
    }

    var resumeVoice = false;
    try {
        resumeVoice = !!sessionStorage.getItem('kora_resume_voice');
        if (resumeVoice) sessionStorage.removeItem('kora_resume_voice');
    } catch (e) {}

    // kora_navigating is set by doNavigate() — distinguishes a Kora-guided page
    // navigation from a manual browser refresh. On refresh we keep the panel closed.
    var isNavigation = false;
    try {
        isNavigation = !!sessionStorage.getItem('kora_navigating');
        if (isNavigation) sessionStorage.removeItem('kora_navigating');
    } catch (e) {}

    var existingSession = getSessionCookie();

    if (paymentConfirmed) {
        openPanel();
        renderTranscripts();
        setTimeout(function () { connect(true); }, 200);
    } else if (existingSession && isNavigation) {
        // Kora-guided navigation: auto-open, reconnect, restore voice mode if active.
        loadTranscript();
        openPanel();
        renderTranscripts();
        setTimeout(function () { connect(resumeVoice); }, 200);
    } else if (existingSession && !isNavigation) {
        // Browser refresh with stale session cookie — keep panel closed.
        // The relay already closed the Nova Sonic session when the WS dropped.
        clearSessionCookie();
        if (loadTranscript()) renderTranscripts();
        else renderTranscripts();
    } else if (loadTranscript()) {
        // Transcript exists but no live session cookie — show history, connect fresh
        if (!disableAutoOpen) openPanel();
        renderTranscripts();
        if (isCheckoutPage) {
            initCheckoutConnect();
        } else {
            setTimeout(function () { connect(false); }, 200);
        }
    } else if (isCheckoutPage && !disableAutoOpen) {
        // On checkout with no prior session — auto-open and connect so Kora offers QR
        openPanel();
        renderTranscripts();
        initCheckoutConnect();
    } else {
        renderTranscripts();
    }

    setVoiceState('idle');

    // ── Checkout page init helper (KAI-61/62) ─────────────────────────────────
    // Fetches WC cart for context, then connects with event=checkout so relay
    // uses the checkout-aware kick instead of the generic greeting trigger.
    function initCheckoutConnect() {
        var isExpress = false;
        try { isExpress = !!sessionStorage.getItem('kora_express_checkout'); } catch (ex) {}
        if (isExpress) {
            try { sessionStorage.removeItem('kora_express_checkout'); } catch (ex) {}
            // Express checkout path — relay pre-generates QR via &express=1 (KAI-61)
            setTimeout(function () { connect(false, 'checkout', true); }, 200);
            return;
        }
        // Pre-fetch WC cart so Kora knows what's in it (KAI-61)
        fetch('/wp-json/wc/store/v1/cart', { credentials: 'include' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (cart) {
                if (cart && cart.items && cart.items.length > 0) {
                    var items = cart.items.map(function (i) {
                        return '"' + (i.name || i.id) + '" ×' + (i.quantity || 1);
                    }).join(', ');
                    var total = '';
                    if (cart.totals && cart.totals.total_price) {
                        var cents = parseInt(cart.totals.total_price, 10);
                        total = ', total: ' + (cents / 100).toFixed(2) + ' ' + (cart.totals.currency_code || 'CAD');
                    }
                    pendingTexts.push('[SYSTEM: cart contains: ' + items + total + ']');
                }
            })
            .catch(function () {})
            .then(function () {
                // Connect with event=checkout so relay uses checkout-aware kick (KAI-62)
                setTimeout(function () { connect(false, 'checkout'); }, 200);
            });
    }

    // Express-checkout interception removed: hooking WooCommerce's Apple Pay
    // and express payment buttons with preventDefault/stopImmediatePropagation
    // breaks the real payment flow for merchants who have not opted into Kora
    // express mode. Kora opens via its own launcher button only.
})();

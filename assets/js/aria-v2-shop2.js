/**
 * Kora Voice Widget v2 — Shop2 Overlay Checkout Variant
 * Same as aria-v2.js but checkout never navigates to WP /checkout.
 * Instead, show_checkout command renders cart + QR inline in the panel.
 * Nova Sonic session never breaks on checkout — no page reload needed.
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
    var disableAutoOpen = !!(window.kreplingAria && window.kreplingAria.disableAutoOpen);
    var isCartPage     = window.location.pathname.indexOf('/cart') !== -1;

    // Scope gate — hide on pages the merchant excluded
    var scope = cfg.scope || 'store';
    if (scope === 'checkout' && !isCheckoutPage) return;
    if (scope === 'shopping' && !isCartPage && !isCheckoutPage) return;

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
    var typeVisible    = false;
    var pendingUserText   = '';
    var pendingUserTimer  = null;
    var rafHandle      = 0;
    var frame          = 0;
    var cartCount      = 0;
    var pendingTexts   = [];
    var isSessionResume = false;  // true when reconnecting to existing session
    var isNavigating   = false;   // true after sending 'navigating', until close
    var nextPlayAt     = 0;       // AudioContext-time cursor for gap-free scheduled playback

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

    var panel = document.createElement('div');
    panel.id = 'kora-panel';
    panel.innerHTML =
        '<div class="kora-aura a1"></div>' +
        '<div class="kora-aura a2"></div>' +
        '<div class="kora-top">' +
            '<button class="kora-top__close" aria-label="Close"><svg width="14" height="14" viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="1" y1="1" x2="11" y2="11"/><line x1="11" y1="1" x2="1" y2="11"/></svg></button>' +
            '<span class="kora-top__title">Kora &middot; ' + storeName + '</span>' +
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
        '<div class="kora-type-wrap">' +
            '<textarea class="kora-input" placeholder="Type a message…" rows="1"></textarea>' +
        '</div>' +
        '<div class="kora-foot">' +
            '<button class="kora-mic" aria-label="Start voice">' + micIconSvg(false) + '</button>' +
            '<button class="kora-type-btn" aria-label="Type message" style="margin-left:auto">' +
                '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' +
                    '<polyline points="4 7 4 4 20 4 20 7"/>' +
                    '<line x1="9" y1="20" x2="15" y2="20"/>' +
                    '<line x1="12" y1="4" x2="12" y2="20"/>' +
                '</svg>' +
            '</button>' +
        '</div>';
    document.body.appendChild(panel);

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
    function flushUserTranscript() {
        if (pendingUserTimer) { clearTimeout(pendingUserTimer); pendingUserTimer = null; }
        if (pendingUserText) { addMsg(pendingUserText, 'user'); pendingUserText = ''; }
    }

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

    function addMsg(text, role) {
        var clean = String(text || '').trim();
        if (!clean) return;
        var last = transcripts.length > 0 ? transcripts[transcripts.length - 1] : null;
        if (last && last.role === role) {
            if (role === 'user') {
                last.text = mergeUserTranscript(last.text, clean);
            } else {
                // Aria output transcription arrives as separate word-chunks — append them.
                last.text += ' ' + clean;
            }
        } else {
            transcripts.push({ role: role, text: clean });
        }
        renderTranscripts();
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
        else if (dest === 'home')                url = storeBase + '/';
        else if (args.url)                       url = args.url;

        // Checkout never navigates — show in-panel overlay instead
        if (dest === 'checkout') {
            showCheckoutOverlay();
            return;
        }

        if (url) {
            addMsg('Taking you to ' + dest + '…', 'aria');
            doNavigate(url);
        }
    }

    // ── In-panel checkout overlay ──────────────────────────────────────────────
    var checkoutOverlay = null;

    function showCheckoutOverlay() {
        if (checkoutOverlay) { checkoutOverlay.classList.add('show'); return; }

        // Build overlay element
        checkoutOverlay = document.createElement('div');
        checkoutOverlay.className = 'kora-checkout-overlay';
        checkoutOverlay.innerHTML =
            '<div class="kora-checkout-inner">' +
              '<div class="kora-checkout-header">' +
                '<span>Your Order</span>' +
                '<button class="kora-checkout-close" aria-label="Close">' +
                  '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>' +
                '</button>' +
              '</div>' +
              '<div class="kora-checkout-items"><div class="kora-checkout-loading">Loading cart…</div></div>' +
              '<div class="kora-checkout-total" style="display:none"></div>' +
              '<button class="kora-checkout-pay-btn" style="display:none">Pay with QR Code</button>' +
            '</div>';
        panel.appendChild(checkoutOverlay);

        checkoutOverlay.querySelector('.kora-checkout-close').addEventListener('click', function () {
            checkoutOverlay.classList.remove('show');
        });
        checkoutOverlay.querySelector('.kora-checkout-pay-btn').addEventListener('click', function () {
            if (ws && ws.readyState === WebSocket.OPEN) {
                ws.send(JSON.stringify({ type: 'text', data: '[SYSTEM: express checkout]' }));
            }
        });

        checkoutOverlay.classList.add('show');
        fetchAndRenderCart();
    }

    function fetchAndRenderCart() {
        var itemsEl = checkoutOverlay.querySelector('.kora-checkout-items');
        var totalEl = checkoutOverlay.querySelector('.kora-checkout-total');
        var payBtn  = checkoutOverlay.querySelector('.kora-checkout-pay-btn');

        fetch('/wp-json/wc/store/v1/cart', { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (cart) {
                if (!cart.items || cart.items.length === 0) {
                    itemsEl.innerHTML = '<div class="kora-checkout-empty">Your cart is empty.</div>';
                    return;
                }

                var html = '';
                var lineItems = [];
                cart.items.forEach(function (item) {
                    var price = item.totals && item.totals.line_total
                        ? (parseInt(item.totals.line_total, 10) / 100).toFixed(2)
                        : '—';
                    var name = item.name || 'Item';
                    html += '<div class="kora-checkout-item">' +
                        '<span class="kora-checkout-item-name">' + name +
                        (item.quantity > 1 ? ' ×' + item.quantity : '') + '</span>' +
                        '<span class="kora-checkout-item-price">$' + price + '</span>' +
                        '</div>';
                    lineItems.push(name + ' $' + price);
                });
                itemsEl.innerHTML = html;

                var total = cart.totals && cart.totals.total_price
                    ? (parseInt(cart.totals.total_price, 10) / 100).toFixed(2)
                    : null;
                if (total) {
                    totalEl.textContent = 'Total: $' + total;
                    totalEl.style.display = '';
                }
                payBtn.style.display = '';

                // Send cart summary to Kora — do NOT read the SYSTEM line aloud
                var cartLines = lineItems.map(function(i) { return '• ' + i; }).join('\n');
                var totalLine = total ? 'Total: $' + total : '';
                var msg = '[SYSTEM: The checkout panel is now open. Cart contents:\n' + cartLines + (totalLine ? '\n' + totalLine : '') + '\nDo NOT read this message aloud. Instead, naturally summarize what is in the cart and ask if the shopper is ready to pay.]';
                if (ws && ws.readyState === WebSocket.OPEN) {
                    ws.send(JSON.stringify({ type: 'text', data: msg }));
                }
            })
            .catch(function () {
                itemsEl.innerHTML = '<div class="kora-checkout-loading">Could not load cart.</div>';
            });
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
        closeOtpModal();
        var qrSrc = 'https://api.qrserver.com/v1/create-qr-code/?size=220x220&margin=10&data=' +
                    encodeURIComponent(paymentUrl);
        qrImg.src = qrSrc;
        qrOverlay.classList.add('show');
    }

    function handlePaymentConfirmed(args) {
        qrOverlay.classList.remove('show');
        var redirectUrl = args && args.redirectUrl;
        var orderId = (args && args.orderId) ? String(args.orderId) : '';
        if (redirectUrl) {
            // Store order ID — order-received page uses it to fetch a personalized greeting
            if (orderId) { try { sessionStorage.setItem('kora_order_id', orderId); } catch(e) {} }
            try { sessionStorage.setItem('kora_payment_confirmed', '1'); } catch(e) {}
            saveTranscript();
            // End current session cleanly; order-received opens a fresh Kora session
            closingSession = true;
            clearSessionCookie();
            if (ws && ws.readyState === WebSocket.OPEN) {
                try { ws.send(JSON.stringify({ type: 'end' })); } catch(e) {}
            }
            setTimeout(function () { window.location.href = redirectUrl; }, 300);
        } else {
            addMsg('Payment confirmed! Your order has been placed.', 'aria');
        }
    }

    // ── OTP Modal ─────────────────────────────────────────────────────────────
    var otpModal = null;

    function buildOtpModal() {
        if (otpModal) return;
        otpModal = document.createElement('div');
        otpModal.id = 'kora-otp-modal';
        otpModal.innerHTML =
            '<div class="kora-otp-card">' +
              '<div class="kora-otp-header">' +
                '<div class="kora-otp-icon">🔒</div>' +
                '<h3 class="kora-otp-title">Verify Your Identity</h3>' +
                '<p class="kora-otp-sub">For orders over $300 we need to verify your identity.</p>' +
              '</div>' +
              '<div class="kora-otp-step" id="kora-otp-step1">' +
                '<label class="kora-otp-label">Phone number or email address</label>' +
                '<input class="kora-otp-input" id="kora-otp-contact" type="text" placeholder="e.g. +1 416 555 0100 or you@email.com" autocomplete="email" />' +
                '<button class="kora-otp-btn" id="kora-otp-send-btn">Send Code</button>' +
                '<p class="kora-otp-error" id="kora-otp-error1" style="display:none"></p>' +
              '</div>' +
              '<div class="kora-otp-step" id="kora-otp-step2" style="display:none">' +
                '<label class="kora-otp-label">Enter the 6-digit code</label>' +
                '<p class="kora-otp-hint" id="kora-otp-hint2">A code was sent to your phone/email.</p>' +
                '<input class="kora-otp-input kora-otp-code" id="kora-otp-code" type="text" inputmode="numeric" maxlength="6" placeholder="000000" autocomplete="one-time-code" />' +
                '<button class="kora-otp-btn" id="kora-otp-verify-btn">Verify</button>' +
                '<p class="kora-otp-error" id="kora-otp-error2" style="display:none"></p>' +
                '<button class="kora-otp-link" id="kora-otp-resend-btn">Resend code</button>' +
              '</div>' +
            '</div>';
        document.body.appendChild(otpModal);

        otpModal.querySelector('#kora-otp-send-btn').addEventListener('click', function () {
            var contact = otpModal.querySelector('#kora-otp-contact').value.trim();
            if (!contact) return;
            otpModal.querySelector('#kora-otp-send-btn').textContent = 'Sending…';
            otpModal.querySelector('#kora-otp-send-btn').disabled = true;
            otpModal.querySelector('#kora-otp-error1').style.display = 'none';
            sendTextViaWS(contact);
        });

        otpModal.querySelector('#kora-otp-verify-btn').addEventListener('click', function () {
            var code = otpModal.querySelector('#kora-otp-code').value.trim();
            if (!code) return;
            otpModal.querySelector('#kora-otp-verify-btn').textContent = 'Verifying…';
            otpModal.querySelector('#kora-otp-verify-btn').disabled = true;
            otpModal.querySelector('#kora-otp-error2').style.display = 'none';
            sendTextViaWS(code);
        });

        otpModal.querySelector('#kora-otp-resend-btn').addEventListener('click', function () {
            // Go back to step 1
            otpModal.querySelector('#kora-otp-step1').style.display = '';
            otpModal.querySelector('#kora-otp-step2').style.display = 'none';
            otpModal.querySelector('#kora-otp-send-btn').textContent = 'Send Code';
            otpModal.querySelector('#kora-otp-send-btn').disabled = false;
            otpModal.querySelector('#kora-otp-contact').value = '';
            otpModal.querySelector('#kora-otp-contact').focus();
        });

        // Enter key support
        otpModal.querySelector('#kora-otp-contact').addEventListener('keydown', function (e) {
            if (e.key === 'Enter') otpModal.querySelector('#kora-otp-send-btn').click();
        });
        otpModal.querySelector('#kora-otp-code').addEventListener('keydown', function (e) {
            if (e.key === 'Enter') otpModal.querySelector('#kora-otp-verify-btn').click();
        });
    }

    function showOtpModal() {
        buildOtpModal();
        otpModal.classList.add('show');
        // Reset to step 1
        otpModal.querySelector('#kora-otp-step1').style.display = '';
        otpModal.querySelector('#kora-otp-step2').style.display = 'none';
        otpModal.querySelector('#kora-otp-send-btn').textContent = 'Send Code';
        otpModal.querySelector('#kora-otp-send-btn').disabled = false;
        otpModal.querySelector('#kora-otp-contact').value = '';
        otpModal.querySelector('#kora-otp-error1').style.display = 'none';
        setTimeout(function () { otpModal.querySelector('#kora-otp-contact').focus(); }, 100);
    }

    function otpSentTransition(channel) {
        if (!otpModal) return;
        var hint = channel === 'email' ? 'A code was sent to your email.' : 'A code was sent via SMS.';
        otpModal.querySelector('#kora-otp-hint2').textContent = hint;
        otpModal.querySelector('#kora-otp-step1').style.display = 'none';
        otpModal.querySelector('#kora-otp-step2').style.display = 'flex';
        otpModal.querySelector('#kora-otp-verify-btn').textContent = 'Verify';
        otpModal.querySelector('#kora-otp-verify-btn').disabled = false;
        otpModal.querySelector('#kora-otp-code').value = '';
        otpModal.querySelector('#kora-otp-error2').style.display = 'none';
        setTimeout(function () { otpModal.querySelector('#kora-otp-code').focus(); }, 100);
    }

    function otpVerifyFailed() {
        if (!otpModal) return;
        var errEl = otpModal.querySelector('#kora-otp-error2');
        errEl.textContent = 'Incorrect code. Please try again.';
        errEl.style.display = '';
        otpModal.querySelector('#kora-otp-verify-btn').textContent = 'Verify';
        otpModal.querySelector('#kora-otp-verify-btn').disabled = false;
        otpModal.querySelector('#kora-otp-code').value = '';
        otpModal.querySelector('#kora-otp-code').focus();
    }

    function closeOtpModal() {
        if (otpModal) otpModal.classList.remove('show');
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

        var startAt = Math.max(playbackCtx.currentTime + 0.002, nextPlayAt);
        src.start(startAt);
        nextPlayAt = startAt + audioBuf.duration;

        isPlayingAudio   = true;
        suppressMicUntil = Date.now() + 200;
        setVoiceState('speaking');
        currentSource = src;

        src.onended = function () {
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
                    // Filter hidden system cues and Gemini noise annotations
                    if (msg.text && msg.text.substring(0, 8) === '[SYSTEM:') break;
                    var userText = (msg.text || '').replace(/<[^>]+>/g, '').trim();
                    if (!userText) break;
                    // Buffer rolling partials — only render the final clean text.
                    // Timer fires 500ms after last update (catches the final transcript).
                    // Aria's first response immediately flushes the buffer first.
                    pendingUserText = mergeUserTranscript(pendingUserText, userText);
                    if (pendingUserTimer) clearTimeout(pendingUserTimer);
                    pendingUserTimer = setTimeout(function () {
                        pendingUserTimer = null;
                        flushUserTranscript();
                    }, 500);
                    if (voiceState === 'live') setVoiceState('thinking');
                } else {
                    flushUserTranscript();  // show user line before aria responds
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
                } else if (msg.name === 'navigate_to_page') {
                    handleNavigatePage(msg.args || {});
                } else if (msg.name === 'show_checkout') {
                    showCheckoutOverlay();
                } else if (msg.name === 'otp_required') {
                    if (checkoutOverlay) checkoutOverlay.classList.remove('show');
                    showOtpModal();
                } else if (msg.name === 'otp_sent') {
                    otpSentTransition((msg.args || {}).channel || 'sms');
                } else if (msg.name === 'otp_verify_failed') {
                    otpVerifyFailed();
                } else if (msg.name === 'close_checkout') {
                    if (checkoutOverlay) checkoutOverlay.classList.remove('show');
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
                // Shop2: no checkout page SYSTEM cue needed — checkout is in-panel overlay,
                // never a WP page. The show_checkout command / fetchAndRenderCart() sends
                // its own SYSTEM message with cart contents when the overlay opens.
                break;

            case 'ready_for_input':
                // Kora finished her post-purchase greeting — now activate the microphone
                startMic().then(function () {
                    setVoiceState('live');
                }).catch(function () {
                    addMsg('Tap the mic button to speak.', 'system');
                });
                break;
        }
    }

    // page_type / page_product: where the shopper is (set per page load by PHP), so the relay
    // can record where questions Kora couldn't answer were asked. Sent on every connect,
    // including the sessionId reconnect after a navigation.
    function pageContextQuery() {
        var query = cfg.pageType ? '&page_type=' + encodeURIComponent(cfg.pageType) : '';
        if (cfg.pageType === 'product' && cfg.pageProduct) {
            query += '&page_product=' + encodeURIComponent(cfg.pageProduct);
        }
        return query;
    }

    // ── WebSocket connect/disconnect ───────────────────────────────────────────
    function connect(withMic) {
        if (ws && (ws.readyState === WebSocket.OPEN || ws.readyState === WebSocket.CONNECTING)) return;
        setVoiceState('connecting');

        var micPromise = withMic ? startMic() : Promise.resolve();

        micPromise.then(function () {
            var url = (cfg.relayUrl || '').replace(/\/$/, '') + '?token=' + encodeURIComponent(cfg.token);
            url += pageContextQuery();

            var paymentConfirmedEvent = sessionStorage.getItem('kora_payment_confirmed_event');
            if (paymentConfirmedEvent) {
                url += '&event=payment_confirmed';
                sessionStorage.removeItem('kora_payment_confirmed_event');
            } else {
                // Check for existing session to reattach (v2 hold state)
                var existingSessionId = getSessionCookie();
                if (existingSessionId) {
                    url += '&sessionId=' + encodeURIComponent(existingSessionId);
                    isSessionResume = true;
                }
            }

            // Append order ID if present (order-received personalized greeting flow)
            var savedOrderId = '';
            try { savedOrderId = sessionStorage.getItem('kora_order_id') || ''; } catch(e) {}
            if (savedOrderId) {
                url += '&orderId=' + encodeURIComponent(savedOrderId);
                try { sessionStorage.removeItem('kora_order_id'); } catch(e) {}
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
        if (typeVisible) {
            setTimeout(function () {
                typeInput.focus();
                chatEl.scrollTop = chatEl.scrollHeight;
            }, 50);
        }
    });

    typeInput.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            var text = typeInput.value.trim();
            if (text) sendTextMessage(text);
            typeInput.value = '';
        }
    });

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
        // Connect without mic — Kora speaks personalized greeting first, then ready_for_input starts mic
        setTimeout(function () { connect(false); }, 200);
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
        setTimeout(function () { connect(false); }, 200);
    } else if (isCheckoutPage && !disableAutoOpen) {
        // On checkout with no prior session — auto-open and connect so Kora offers QR
        openPanel();
        renderTranscripts();
        setTimeout(function () { connect(false); }, 200);
    } else {
        renderTranscripts();
    }

    setVoiceState('idle');

    // ── Express Checkout button intercept ──────────────────────────────────────
    // Intercept WooCommerce express checkout buttons → open Kora + trigger QR
    if (isCheckoutPage) {
        (function pollExpressBtn() {
            var selectors = [
                '.wc-block-components-express-payment__event-buttons button',
                '.wp-block-woocommerce-checkout-express-payment-block button',
                '.woocommerce-checkout .krepling-express',
                '[class*="express-payment"] button',
                '[id*="express-checkout"] button'
            ];
            var found = false;
            for (var si = 0; si < selectors.length; si++) {
                var btns = document.querySelectorAll(selectors[si]);
                for (var bi = 0; bi < btns.length; bi++) {
                    var btn = btns[bi];
                    if (!btn.dataset.koraHooked) {
                        btn.dataset.koraHooked = '1';
                        btn.addEventListener('click', function (e) {
                            e.preventDefault();
                            e.stopImmediatePropagation();
                            openPanel();
                            if (ws && ws.readyState === WebSocket.OPEN) {
                                ws.send(JSON.stringify({ type: 'text', data: '[SYSTEM: express checkout]' }));
                            } else {
                                try { sessionStorage.setItem('kora_express_checkout', '1'); } catch (ex) {}
                                if (!ws) connect(false);
                            }
                        }, true);
                        found = true;
                    }
                }
            }
            if (!found) setTimeout(pollExpressBtn, 800);
        })();
    }
})();

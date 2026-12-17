/**
 * Kora Voice Widget v2 — part 10 of 12: microphone capture (16 kHz PCM frames to the relay),
 * playback of Kora's audio, whether she answers aloud, and the greeting recording. See
 * aria-v2/core.js for the layout.
 */
(function () {
    'use strict';

    window.KreplingKora = window.KreplingKora || {};

    KreplingKora.TARGET_RATE       = 16000;   // the sample rate the relay expects from the microphone
    KreplingKora.MIC_FRAME_SECONDS = 0.256;   // about this much audio per frame sent
    KreplingKora.PLAYBACK_RATE     = 24000;   // the sample rate of Kora's audio
    KreplingKora.PLAYBACK_GAIN     = 0.82;
    // The mic opens again this long after the greeting recording ends (playGreetingClip).
    KreplingKora.GREETING_MIC_MARGIN_MS = 200;

    // The live microphone and the audio contexts stay in this part, as they were in the single file's closure: on
    // KreplingKora.state any script on the page could take the shopper's microphone (Benny's review of #56, M1). The
    // other parts only ask whether the mic is on: KreplingKora.micOn().
    var audioCtx = null, micStream = null, processor = null;   // microphone capture
    var playbackCtx = null, currentSource = null;             // Kora's audio

    /** Whether the microphone is on (the shopper is in a voice chat). */
    KreplingKora.micOn = function () {
        return !!micStream;
    };

    // ── Audio: capture ─────────────────────────────────────────────────────────
    KreplingKora.downsampleTo16k = function (float32, fromRate) {
        var K = KreplingKora;
        if (fromRate === K.TARGET_RATE) return float32;
        var ratio  = fromRate / K.TARGET_RATE;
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
    };

    KreplingKora.startMic = function () {
        var K = KreplingKora;
        return navigator.mediaDevices.getUserMedia({
            audio: { channelCount: 1, echoCancellation: true, noiseSuppression: true, autoGainControl: true },
            video: false,
        }).then(function (stream) {
            micStream = stream;
            audioCtx  = new (window.AudioContext || window.webkitAudioContext)();
            var resume = audioCtx.state === 'suspended' ? audioCtx.resume() : Promise.resolve();
            return resume.then(function () { K.wireMic(); });
        });
    };

    /** Microphone → frame processor → a silent output (a processor only runs while connected). */
    KreplingKora.wireMic = function () {
        var K = KreplingKora;
        var nativeRate  = audioCtx.sampleRate;
        var source      = audioCtx.createMediaStreamSource(micStream);
        var bufferSize  = Math.pow(2, Math.round(Math.log2(nativeRate * K.MIC_FRAME_SECONDS)));
        processor       = audioCtx.createScriptProcessor(bufferSize, 1, 1);
        processor.onaudioprocess = function (e) { K.sendMicFrame(e, nativeRate); };

        var silentGain = audioCtx.createGain();
        silentGain.gain.value = 0;
        source.connect(processor);
        processor.connect(silentGain);
        silentGain.connect(audioCtx.destination);
    };

    /**
     * Sends one captured frame while the relay is open. The shopper is heard while Kora talks too, and
     * can interrupt her (user decision, 5 Dec; the Shopify widget's since October): echo cancellation
     * keeps her own voice out, and the gate this replaced dropped what a shopper said while her voice
     * was still finishing ("I want … about personal data"). Shut only while the greeting recording
     * plays: nothing the shopper says then is waited for.
     */
    KreplingKora.sendMicFrame = function (e, nativeRate) {
        var K = KreplingKora, S = K.state;
        if (!K.relayOpen()) return;
        if (Date.now() < S.greetingClipUntil) return;
        var resampled = K.downsampleTo16k(e.inputBuffer.getChannelData(0), nativeRate);
        var int16     = K.float32ToInt16(resampled);
        K.sendJSON({ type: 'audio', data: K.arrayBufferToBase64(int16.buffer) });
    };

    KreplingKora.stopMic = function () {
        if (processor)  { processor.disconnect(); processor = null; }
        if (micStream)  { micStream.getTracks().forEach(function (t) { t.stop(); }); micStream = null; }
        // Closing an already-closed context rejects; there is nothing left to release then.
        if (audioCtx)   { audioCtx.close().catch(function () {}); audioCtx = null; }
    };

    // ── Audio: playback ────────────────────────────────────────────────────────
    // Buffers are scheduled ahead-of-time using precise AudioContext timestamps
    // so consecutive chunks play back-to-back without gaps (no crackling).
    KreplingKora.enqueueAudio = function (pcmBuf) {
        var K = KreplingKora, S = K.state;
        if (!playbackCtx) {
            playbackCtx = new (window.AudioContext || window.webkitAudioContext)({ sampleRate: K.PLAYBACK_RATE });
            S.nextPlayAt = playbackCtx.currentTime;
        }
        var float32  = K.int16ToFloat32(new Int16Array(pcmBuf));
        var audioBuf = playbackCtx.createBuffer(1, float32.length, K.PLAYBACK_RATE);
        audioBuf.copyToChannel(float32, 0);

        var src  = playbackCtx.createBufferSource();
        var gain = playbackCtx.createGain();
        src.buffer = audioBuf;
        gain.gain.value = K.PLAYBACK_GAIN;
        src.connect(gain);
        gain.connect(playbackCtx.destination);

        // Schedule at nextPlayAt or now+2ms, whichever is later
        var startAt = Math.max(playbackCtx.currentTime + 0.002, S.nextPlayAt);
        src.start(startAt);
        S.nextPlayAt = startAt + audioBuf.duration;

        S.isPlayingAudio   = true;
        K.setVoiceState('speaking');
        currentSource = src;
        src.onended = K.onChunkEnded;
    };

    KreplingKora.onChunkEnded = function () {
        var K = KreplingKora, S = K.state;
        // Only clear speaking state when no future audio is scheduled
        if (playbackCtx && S.nextPlayAt <= playbackCtx.currentTime + 0.05) {
            currentSource      = null;
            S.isPlayingAudio   = false;
            if (S.voiceState === 'speaking' || S.voiceState === 'thinking') K.setVoiceState('live');
        }
    };

    KreplingKora.stopAudioPlayback = function () {
        var K = KreplingKora, S = K.state;
        if (currentSource) {
            // stop() can throw (InvalidStateError, e.g. in older browsers once the chunk has ended);
            // the chunk is being dropped either way.
            try { currentSource.stop(); } catch (e) {}
            currentSource = null;
        }
        S.heldAudio        = [];   // a reply cut off is not played later either
        S.isPlayingAudio   = false;
        S.nextPlayAt       = 0;
        if (playbackCtx) {
            playbackCtx.close().catch(function () {});
            playbackCtx = null;
        }
        if (S.voiceState === 'speaking') K.setVoiceState('live');
    };

    // ── Aloud or in words: Kora answers the way the shopper last spoke to her ────
    // A spoken message gets her voice and her words; a typed one, her words only. Tapping a suggestion
    // or a card's button keeps the way she was answering. A conversation started with the mic button
    // starts aloud, any other in words, and without the mic on she is never heard. The relay sends her
    // audio either way; it is simply not played. The choice carries over to the next page.
    KreplingKora.SK_REPLY_BY_VOICE = 'kora_reply_by_voice';

    /** How this tab's conversation was being answered; in words when storage is blocked. */
    KreplingKora.storedReplyByVoice = function () {
        try { return sessionStorage.getItem(KreplingKora.SK_REPLY_BY_VOICE) === '1'; } catch (e) { return false; }
    };

    KreplingKora.setReplyByVoice = function (on) {
        KreplingKora.state.replyByVoice = on;
        // With storage blocked this page still follows it; the next page starts in words.
        try { sessionStorage.setItem(KreplingKora.SK_REPLY_BY_VOICE, on ? '1' : '0'); } catch (e) {}
    };

    KreplingKora.repliesAloud = function () {
        return KreplingKora.micOn() && !!KreplingKora.state.replyByVoice;
    };

    /**
     * A piece of Kora's audio. Answering in words, it is held until her reply ends: the shopper's spoken
     * words can arrive after her reply has started (chat.js), and the reply then plays from its start.
     */
    KreplingKora.onKoraAudio = function (pcmBuf) {
        var K = KreplingKora;
        if (K.repliesAloud()) { K.enqueueAudio(pcmBuf); return; }
        K.state.heldAudio.push(pcmBuf);
    };

    /** The shopper spoke: Kora answers aloud, starting with any of this reply she has already sent. */
    KreplingKora.replyAloud = function () {
        var K = KreplingKora, held = K.state.heldAudio;
        K.state.heldAudio = [];
        if (!K.state.replyByVoice) K.setReplyByVoice(true);
        if (K.repliesAloud()) held.forEach(function (pcm) { K.enqueueAudio(pcm); });
    };

    /** The shopper typed: Kora answers in words only, and stops talking if she still is. */
    KreplingKora.replyInWords = function () {
        var K = KreplingKora;
        K.setReplyByVoice(false);
        if (K.state.isPlayingAudio) K.stopAudioPlayback();
        K.state.heldAudio = [];
    };

    /** Her reply is over: what was held for it goes. Answering in words, that ends her thinking, as her audio would have. */
    KreplingKora.endHeldReply = function () {
        var K = KreplingKora, answered = K.state.heldAudio.length > 0;
        K.state.heldAudio = [];
        if (answered) K.endThinkingInWords();
    };

    /** Her words have come: answering in words, she is no longer thinking (aloud, her audio says so). */
    KreplingKora.endThinkingInWords = function () {
        var K = KreplingKora;
        if (!K.repliesAloud() && K.state.voiceState === 'thinking') K.setVoiceState('live');
    };

    // ── Greeting recording ─────────────────────────────────────────────────────
    // The relay keeps the store's opening greeting as a recording (krepling-kora-gateway,
    // greeting-clip.mjs). Gemini delivers the voice a little differently every session and the
    // greeting is the line that varies most, so playing the recording makes Kora sound the same from
    // her first word. It is fetched while the microphone permission is asked for; when it isn't there
    // in time (none yet, a slow network, a Nova Sonic store) Kora greets live as before. The same as
    // the Shopify widget's (kora-audio.js).
    KreplingKora.GREETING_CLIP_WAIT_MS = 2500;
    KreplingKora.CLIP_BYTES_PER_SECOND = KreplingKora.PLAYBACK_RATE * 2;   // 16-bit mono

    // Fetched for every new conversation, never kept in the page: the merchant may have changed the
    // voice or the greeting since. The browser still reuses an unchanged clip (the relay answers its
    // revalidation with a bodyless 304, routes/greeting.mjs).
    KreplingKora.fetchGreetingClip = function () {
        var K = KreplingKora, cfg = K.cfg;
        var base = K.relayHttpBase(cfg.relayUrl);
        if (!base || !window.fetch) return Promise.resolve(null);
        var request = fetch(base + '/api/v2/greeting?token=' + encodeURIComponent(cfg.token))
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (j) {
                var pcm = j && j.audio ? K.wavToPcm(K.base64ToArrayBuffer(j.audio)) : null;
                return pcm ? { pcm: pcm, text: j.text || '', seconds: pcm.byteLength / K.CLIP_BYTES_PER_SECOND } : null;
            })
            .catch(function (err) {
                console.warn('[Kora] greeting recording not loaded, Kora greets live: ' + err);
                return null;
            });
        var late = new Promise(function (resolve) { setTimeout(function () { resolve(null); }, K.GREETING_CLIP_WAIT_MS); });
        return Promise.race([request, late]);
    };

    /** The PCM inside a 16-bit mono WAV at Kora's playback rate, or null for anything else. */
    KreplingKora.wavToPcm = function (buf) {
        try {
            var v = new DataView(buf), formatOk = false;
            if (buf.byteLength < 44 || v.getUint32(0, false) !== 0x52494646 || v.getUint32(8, false) !== 0x57415645) return null;   // 'RIFF' … 'WAVE'
            for (var off = 12; off + 8 <= buf.byteLength;) {
                var id = v.getUint32(off, false), size = v.getUint32(off + 4, true);
                if (id === 0x666d7420) {   // 'fmt ': PCM, mono, the playback rate, 16-bit
                    formatOk = v.getUint16(off + 8, true) === 1 && v.getUint16(off + 10, true) === 1 &&
                        v.getUint32(off + 12, true) === KreplingKora.PLAYBACK_RATE && v.getUint16(off + 22, true) === 16;
                }
                if (id === 0x64617461) return formatOk ? buf.slice(off + 8, Math.min(off + 8 + size, buf.byteLength)) : null;   // 'data'
                off += 8 + size + (size & 1);
            }
        } catch (e) {}   // a truncated or odd file: no recording, Kora greets live
        return null;
    };

    /**
     * Plays the recording, and shows its words as Kora's first message: a finished turn of its own, so it
     * never runs on from an earlier line and the shopper's first words go after it (chat.js). The mic stays
     * closed while it plays (sendMicFrame): the relay isn't speaking, so nothing the shopper says is waited for.
     */
    KreplingKora.playGreetingClip = function (clip) {
        var K = KreplingKora;
        K.state.greetingClipUntil = Date.now() + clip.seconds * 1000 + K.GREETING_MIC_MARGIN_MS;
        if (clip.text) {
            K.startNewTurn();
            K.addMsg(clip.text, 'aria');
            K.startNewTurn();
        }
        K.enqueueAudio(clip.pcm.slice(0));
    };

    KreplingKora.partsLoaded = (KreplingKora.partsLoaded || []).concat('audio');
})();

// Batch scan (batch.php): location label once, then product barcodes in a row: lookup → quantity → save → next.
// Decoding like assets/scan.js: the browser's BarcodeDetector, otherwise jsQR (QR codes) + ZXing (barcodes, e.g. on iPhone).
(function () {
    'use strict';
    var box = document.getElementById('batch');
    if (!box) return;
    var M = JSON.parse(box.dataset.msg || '{}');
    var fill = function (t, v) { return String(t || '').replace(/\{(\w+)\}/g, function (m, k) { return v && k in v ? v[k] : m; }); };
    var $ = function (s) { return box.querySelector(s); };
    var video = $('video'), status = $('.batch-status'), result = $('.batch-result'), locSel = document.getElementById('batch-location');
    var nameInput = $('.batch-name'), qtyInput = $('.batch-qty'), torchBtn = $('.scan-torch'), photoInput = $('.scan-photo input');
    var canvas = document.createElement('canvas'), ctx = canvas.getContext('2d', { willReadFrequently: true });
    var stream = null, detector = null, timer = null, busy = false, paused = false, current = null, last = '', lastAt = 0, done = 0;

    function say(t) { status.textContent = t; }
    function idle() { say(locSel.value ? M.scanProduct : M.scanLocation); }

    function post(data) {
        var body = new FormData();
        body.append('_csrf', box.dataset.csrf);
        body.append('location', locSel.value);
        Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
        return fetch(box.dataset.post, { method: 'POST', body: body, credentials: 'same-origin' }).then(function (r) { return r.json(); });
    }

    /* ---------- What a code is ---------- */

    function eanValid(code) {
        var d = code.split('').reverse().map(Number), sum = 0;
        for (var i = 1; i < d.length; i++) sum += d[i] * (i % 2 ? 3 : 1);
        return (10 - sum % 10) % 10 === d[0];
    }
    function locationId(text) {
        var m = /^SL:LOC:(\d+)$/i.exec(text);
        if (m) return m[1];
        try {
            var url = new URL(text.replace(/^url:\s*/i, ''), location.origin);
            m = /\/locations\/(\d+)\/?$/.exec(url.pathname);
            if (m) return m[1];
            if (/\/locations(\.php)?$/.test(url.pathname) && /^\d+$/.test(url.searchParams.get('id') || '')) return url.searchParams.get('id');
        } catch (e) { /* not a URL */ }
        return null;
    }

    function handle(text, typed) {
        text = String(text || '').trim();
        if (!text || paused) return;
        var now = Date.now();
        if (!typed && text === last && now - lastAt < 3000) return; // the same code is still in front of the camera
        last = text; lastAt = now;
        var lid = locationId(text);
        if (lid) {
            if (locSel.querySelector('option[value="' + lid + '"]')) {
                locSel.value = lid;
                if (navigator.vibrate) navigator.vibrate(60);
                say(fill(M.locationSet, { name: locSel.options[locSel.selectedIndex].text }));
            }
            return;
        }
        if (!/^(\d{8}|\d{12,14})$/.test(text) || !eanValid(text)) { say(fill(M.notEan, { code: text })); return; }
        if (!locSel.value) { say(M.noLocation); return; }
        if (navigator.vibrate) navigator.vibrate(80);
        lookup(text);
    }

    /* ---------- Lookup → quantity → save ---------- */

    function lookup(ean) {
        paused = true;
        say(fill(M.looking, { code: ean }));
        post({ action: 'lookup', ean: ean }).then(function (j) {
            if (!j.ok) { say(j.message || M.failed); paused = false; return; }
            current = j;
            $('.batch-ean').textContent = j.ean;
            var img = $('.batch-image'), known = $('.batch-known'), src = $('.batch-source');
            img.hidden = true;
            known.hidden = !j.existing;
            src.hidden = true;
            $('.batch-name-wrap').hidden = !!j.existing;
            if (j.existing) {
                var a = document.createElement('a');
                a.href = j.existing.url; a.target = '_blank';
                a.textContent = fill(M.known, { name: j.existing.name, qty: j.existing.quantity, where: j.existing.location });
                known.replaceChildren(a);
                if (!j.existing.editable) { say(M.cantEdit); }
            } else {
                nameInput.value = j.product ? j.product.name : '';
                if (j.product && j.product.image) { img.src = j.product.image; img.hidden = false; }
                if (j.product) { src.textContent = fill(M.from, { source: j.product.source }) + (j.product.brand ? ' · ' + j.product.brand : '') + (j.product.quantity ? ' · ' + j.product.quantity : ''); src.hidden = false; }
                if (!j.canAdd) say(j.why || M.cantAdd); else say(j.product ? '' : M.notFound);
            }
            qtyInput.value = '1';
            result.hidden = false;
            (j.existing || nameInput.value ? qtyInput : nameInput).focus();
            qtyInput.select();
        }).catch(function () { say(M.failed); paused = false; });
    }

    function finish(message, url) {
        result.hidden = true;
        current = null;
        paused = false;
        if (message) {
            done++;
            var li = document.createElement('li');
            if (url) { var a = document.createElement('a'); a.href = url; a.textContent = message; a.target = '_blank'; li.append(a); } else li.textContent = message;
            $('.batch-log').prepend(li);
            $('.batch-count').textContent = done;
            $('.batch-log-card').hidden = false;
        }
        lastAt = Date.now(); // give the hand time to move away from the code just saved
        idle();
        loop();
    }

    $('.batch-save').addEventListener('submit', function (e) {
        e.preventDefault();
        if (!current) return;
        say(M.saving);
        post({ action: 'save', ean: current.ean, qty: qtyInput.value, name: nameInput.value,
               category: document.getElementById('batch-category').value, move: document.getElementById('batch-move').checked ? '1' : '' })
            .then(function (j) { j.ok ? finish(j.message, j.url) : say(j.message || M.failed); })
            .catch(function () { say(M.failed); });
    });
    $('.batch-skip').addEventListener('click', function () { finish(''); });
    $('.batch-manual').addEventListener('submit', function (e) {
        e.preventDefault();
        var input = document.getElementById('batch-code');
        handle(input.value, true);
        input.value = '';
    });
    locSel.addEventListener('change', idle);

    /* ---------- Camera and decoding (as in scan.js) ---------- */

    function upceToUpca(code) {
        if (!/^[01]\d{7}$/.test(code)) return code;
        var d = code.slice(1, 7), l = d[5], b;
        if (l <= '2') b = d.slice(0, 2) + l + '0000' + d.slice(2, 5);
        else if (l === '3') b = d.slice(0, 3) + '00000' + d.slice(3, 5);
        else if (l === '4') b = d.slice(0, 4) + '00000' + d[4];
        else b = d.slice(0, 5) + '0000' + l;
        return code[0] + b + code[7];
    }
    var zx = {};
    function zxingDecode(thorough) {
        if (!window.ZXing) return null;
        var Z = window.ZXing, key = thorough ? 'h' : 'f';
        if (!zx[key]) {
            var hints = new Map();
            hints.set(Z.DecodeHintType.POSSIBLE_FORMATS, [Z.BarcodeFormat.EAN_13, Z.BarcodeFormat.EAN_8, Z.BarcodeFormat.UPC_A, Z.BarcodeFormat.UPC_E]);
            if (thorough) hints.set(Z.DecodeHintType.TRY_HARDER, true);
            zx[key] = new Z.MultiFormatReader();
            zx[key].setHints(hints);
        }
        try {
            var res = zx[key].decodeWithState(new Z.BinaryBitmap(new Z.HybridBinarizer(new Z.HTMLCanvasElementLuminanceSource(canvas))));
            return res.getBarcodeFormat() === Z.BarcodeFormat.UPC_E ? upceToUpca(res.getText()) : res.getText();
        } catch (e) { return null; } finally { zx[key].reset(); }
    }
    function decode(source, w, h, thorough) {
        if (detector) {
            return detector.detect(source).then(function (c) { return c.length ? (c[0].format === 'upc_e' ? upceToUpca(c[0].rawValue) : c[0].rawValue) : null; });
        }
        var scale = Math.min(1, (thorough ? 1600 : 800) / Math.max(w, h));
        canvas.width = Math.round(w * scale); canvas.height = Math.round(h * scale);
        ctx.drawImage(source, 0, 0, canvas.width, canvas.height);
        var img = ctx.getImageData(0, 0, canvas.width, canvas.height);
        var qr = window.jsQR ? jsQR(img.data, img.width, img.height, { inversionAttempts: thorough ? 'attemptBoth' : 'dontInvert' }) : null;
        return Promise.resolve(qr ? qr.data : zxingDecode(thorough));
    }
    function loop() {
        clearTimeout(timer);
        timer = setTimeout(function () {
            if (!stream) return;
            if (paused || busy || video.readyState < 2 || !video.videoWidth) return loop();
            busy = true;
            decode(video, video.videoWidth, video.videoHeight, false)
                .then(function (t) { busy = false; if (t) handle(t); loop(); })
                .catch(function () { busy = false; loop(); });
        }, 150);
    }
    function stopCamera() { clearTimeout(timer); if (stream) stream.getTracks().forEach(function (t) { t.stop(); }); stream = null; }
    function startCamera() {
        if (stream) return;
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { say(M.noCamera); return; }
        navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment', width: { ideal: 1280 }, height: { ideal: 720 } }, audio: false })
            .then(function (s) { stream = s; video.srcObject = s; return video.play(); })
            .then(function () {
                var track = stream.getVideoTracks()[0], caps = track && track.getCapabilities ? track.getCapabilities() : {};
                torchBtn.hidden = !caps.torch;
                if (!paused) idle();
                loop();
            })
            .catch(function (err) { stopCamera(); say(err && err.name === 'NotAllowedError' ? M.denied : M.noCamera); });
    }
    torchBtn.addEventListener('click', function () {
        var track = stream && stream.getVideoTracks()[0], on = !torchBtn.classList.contains('btn-primary');
        if (track) track.applyConstraints({ advanced: [{ torch: on }] }).then(function () { torchBtn.classList.toggle('btn-primary', on); }).catch(function () {});
    });
    photoInput.addEventListener('change', function () {
        var file = photoInput.files[0];
        if (!file) return;
        var img = new Image();
        img.onload = function () {
            URL.revokeObjectURL(img.src);
            decode(img, img.naturalWidth, img.naturalHeight, true).then(function (t) { t ? handle(t, true) : say(M.noPhotoCode); }).catch(function () { say(M.noPhotoCode); });
        };
        img.src = URL.createObjectURL(file);
        photoInput.value = '';
    });
    document.addEventListener('visibilitychange', function () { document.hidden ? stopCamera() : startCamera(); });
    window.addEventListener('pagehide', stopCamera);

    var ready = Promise.resolve();
    if ('BarcodeDetector' in window) {
        ready = BarcodeDetector.getSupportedFormats().then(function (f) { if (f.length) detector = new BarcodeDetector({ formats: f }); }).catch(function () {});
    }
    ready.then(function () {
        if (detector) return;
        return new Promise(function (resolve) { var s = document.createElement('script'); s.src = box.dataset.zxing; s.onload = s.onerror = resolve; document.head.appendChild(s); });
    }).then(startCamera);
})();

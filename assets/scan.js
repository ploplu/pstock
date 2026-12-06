// Scanner page (scan.php): camera → code → PolStock page.
// Decoding: the browser's BarcodeDetector (QR + barcodes, Chrome/Edge on Android), otherwise jsQR (QR) + ZXing (barcodes), e.g. on iPhone.
(function () {
    'use strict';
    var box = document.getElementById('scanner');
    if (!box) return;
    var root = box.dataset.root || '';
    var video = box.querySelector('video');
    var status = box.querySelector('.scan-status');
    var result = box.querySelector('.scan-result');
    var torchBtn = box.querySelector('.scan-torch');
    var photoInput = box.querySelector('.scan-photo input');
    var canvas = document.createElement('canvas');
    var ctx = canvas.getContext('2d', { willReadFrequently: true });
    var stream = null, detector = null, timer = null, busy = false, found = false, torchOn = false;

    function say(text) { status.textContent = text; }

    /** Where a scanned text leads: PolStock label → that page on this site; other text → item search. */
    function target(text) {
        var url = null;
        // PolStock short codes: SL:LOC:<location id>, SL:ITE:<item code> (all-digit codes go as item/c/CODE, like the links)
        var sl = /^SL:LOC:(\d+)$/i.exec(text.trim());
        if (sl) return { href: root + 'locations/' + sl[1] };
        sl = /^SL:ITE:([A-Za-z0-9_-]{1,32})$/i.exec(text.trim());
        if (sl) return { href: root + 'item/' + (/^\d+$/.test(sl[1]) ? 'c/' : '') + sl[1] };
        // "url:" prefix (e.g. "URL:https://…" from some QR generators, or "url:/item/CODE"): drop it, a relative path counts as this site
        var prefixed = /^url:\s*/i.exec(text.trim());
        if (prefixed) text = text.trim().slice(prefixed[0].length);
        try { url = prefixed ? new URL(text, location.origin) : new URL(text); } catch (e) { /* not a URL */ }
        if (url && /^https?:$/.test(url.protocol)) {
            // labels: /item/CODE and /locations/ID; older ones carry item?c= or the .php URLs
            var parts = url.pathname.split('/'), file = parts.pop().replace(/\.php$/, ''), p = url.searchParams;
            var dir = parts.pop(), item = null;
            if (dir === 'c' && parts.pop() === 'item') item = 'c/' + file; // all-digit codes: /item/c/12345
            else if (dir === 'item') item = file;                         // /item/CODE (or /item/ID)
            else if (file === 'item') item = p.get('c') ? 'c/' + p.get('c') : p.get('id');
            var loc = dir === 'locations' ? file : (file === 'locations' ? p.get('id') : null);
            if (item && /^(c\/)?[A-Za-z0-9_-]{1,32}$/.test(item)) return { href: root + 'item/' + item };
            if (loc && /^\d+$/.test(loc)) return { href: root + 'locations/' + loc };
            return { foreign: true, href: root + 'items?q=' + encodeURIComponent(text) };
        }
        // product barcodes (EAN-8, UPC-A, EAN-13, GTIN-14): the item with this ID, or a lookup in public product databases
        if (/^(\d{8}|\d{12,14})$/.test(text.trim()) && eanValid(text.trim())) {
            // scanned from a location page: a new item goes into that location
            var loc = box.dataset.location ? '?location=' + encodeURIComponent(box.dataset.location) : '';
            return { href: root + 'ean/' + text.trim() + loc };
        }
        return { href: root + 'items?q=' + encodeURIComponent(text.trim()) };
    }

    /** GTIN check digit (same rule for EAN-8/13, UPC-A, GTIN-14). */
    function eanValid(code) {
        var d = code.split('').reverse().map(Number), sum = 0;
        for (var i = 1; i < d.length; i++) sum += d[i] * (i % 2 ? 3 : 1);
        return (10 - sum % 10) % 10 === d[0];
    }

    function handle(text) {
        if (found || !text) return;
        found = true;
        stopLoop();
        if (navigator.vibrate) navigator.vibrate(80);
        var t = target(text);
        box.querySelector('.scan-text').textContent = text;
        box.querySelector('.scan-search').href = t.href;
        if (t.foreign) {
            // never open foreign links automatically
            box.querySelector('.scan-foreign').hidden = false;
            result.hidden = false;
            say('');
            return;
        }
        say('Found: ' + text + ' – opening…');
        location.href = t.href;
    }

    /** Draw an image/video frame into the canvas (at most maxSide px) and return its pixels. */
    function frame(source, w, h, maxSide) {
        var scale = Math.min(1, maxSide / Math.max(w, h));
        canvas.width = Math.round(w * scale);
        canvas.height = Math.round(h * scale);
        ctx.drawImage(source, 0, 0, canvas.width, canvas.height);
        return ctx.getImageData(0, 0, canvas.width, canvas.height);
    }

    /** UPC-E (8 digits, as printed on small packs) → the full UPC-A code, which the product databases know. */
    function upceToUpca(code) {
        if (!/^[01]\d{7}$/.test(code)) return code;
        var d = code.slice(1, 7), last = d[5], body;
        if (last <= '2') body = d.slice(0, 2) + last + '0000' + d.slice(2, 5);
        else if (last === '3') body = d.slice(0, 3) + '00000' + d.slice(3, 5);
        else if (last === '4') body = d.slice(0, 4) + '00000' + d[4];
        else body = d.slice(0, 5) + '0000' + last;
        return code[0] + body + code[7];
    }

    /** ZXing (fallback for browsers without BarcodeDetector, e.g. all iPhone browsers): product and other 1D barcodes. */
    var zxing = null;
    function zxingReader(thorough) {
        if (!window.ZXing) return null;
        var key = thorough ? 'hard' : 'fast';
        zxing = zxing || {};
        if (!zxing[key]) {
            var Z = window.ZXing, hints = new Map();
            hints.set(Z.DecodeHintType.POSSIBLE_FORMATS, [Z.BarcodeFormat.EAN_13, Z.BarcodeFormat.EAN_8, Z.BarcodeFormat.UPC_A,
                Z.BarcodeFormat.UPC_E, Z.BarcodeFormat.CODE_128, Z.BarcodeFormat.CODE_39, Z.BarcodeFormat.ITF]);
            if (thorough) hints.set(Z.DecodeHintType.TRY_HARDER, true);
            var reader = new Z.MultiFormatReader();
            reader.setHints(hints);
            zxing[key] = reader;
        }
        return zxing[key];
    }

    function zxingDecode(thorough) {
        var reader = zxingReader(thorough);
        if (!reader) return null;
        var Z = window.ZXing;
        try {
            var bitmap = new Z.BinaryBitmap(new Z.HybridBinarizer(new Z.HTMLCanvasElementLuminanceSource(canvas)));
            var res = reader.decodeWithState(bitmap);
            var text = res.getText();
            return res.getBarcodeFormat() === Z.BarcodeFormat.UPC_E ? upceToUpca(text) : text;
        } catch (e) {
            return null; // nothing found in this frame
        } finally {
            reader.reset();
        }
    }

    /** Decode one image source; resolves to the text or null. */
    function decode(source, w, h, thorough) {
        if (detector) {
            return detector.detect(source).then(function (codes) {
                if (!codes.length) return null;
                return codes[0].format === 'upc_e' ? upceToUpca(codes[0].rawValue) : codes[0].rawValue;
            });
        }
        var img = frame(source, w, h, thorough ? 1600 : 800);
        var code = window.jsQR ? jsQR(img.data, img.width, img.height, { inversionAttempts: thorough ? 'attemptBoth' : 'dontInvert' }) : null;
        return Promise.resolve(code ? code.data : zxingDecode(thorough));
    }

    function loop() {
        timer = setTimeout(function () {
            if (found) return;
            if (busy || video.readyState < 2 || !video.videoWidth) return loop();
            busy = true;
            decode(video, video.videoWidth, video.videoHeight, false)
                .then(function (text) { busy = false; text ? handle(text) : loop(); })
                .catch(function () { busy = false; loop(); });
        }, 150);
    }

    function stopLoop() {
        clearTimeout(timer);
        timer = null;
    }

    function stopCamera() {
        stopLoop();
        if (stream) stream.getTracks().forEach(function (t) { t.stop(); });
        stream = null;
    }

    function startCamera() {
        if (stream || found) return;
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            say('The camera is not available here (it needs HTTPS). Use “Photo” instead.');
            return;
        }
        say('Starting the camera…');
        navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment', width: { ideal: 1280 }, height: { ideal: 720 } }, audio: false })
            .then(function (s) {
                stream = s;
                video.srcObject = s;
                return video.play();
            })
            .then(function () {
                say('Point the camera at a QR code or barcode.');
                var track = stream.getVideoTracks()[0];
                var caps = track && track.getCapabilities ? track.getCapabilities() : {};
                torchBtn.hidden = !caps.torch;
                loop();
            })
            .catch(function (err) {
                stopCamera();
                say(err && err.name === 'NotAllowedError'
                    ? 'Camera access was denied. Allow the camera for this site in the browser settings, or use “Photo”.'
                    : 'The camera could not be started' + (err && err.message ? ' (' + err.message + ')' : '') + '. Use “Photo” instead.');
            });
    }

    torchBtn.addEventListener('click', function () {
        var track = stream && stream.getVideoTracks()[0];
        if (!track) return;
        torchOn = !torchOn;
        track.applyConstraints({ advanced: [{ torch: torchOn }] }).catch(function () { torchOn = false; });
        torchBtn.classList.toggle('btn-primary', torchOn);
    });

    // Photo fallback: decode a picture taken with (or chosen from) the phone
    photoInput.addEventListener('change', function () {
        var file = photoInput.files[0];
        if (!file) return;
        say('Reading the photo…');
        var img = new Image();
        img.onload = function () {
            URL.revokeObjectURL(img.src);
            decode(img, img.naturalWidth, img.naturalHeight, true)
                .then(function (text) { text ? handle(text) : say('No code found in the photo. Try again closer and sharper.'); })
                .catch(function () { say('The photo could not be read.'); });
        };
        img.onerror = function () { say('The photo could not be read.'); };
        img.src = URL.createObjectURL(file);
        photoInput.value = '';
    });

    box.querySelector('.scan-again').addEventListener('click', function () {
        found = false;
        result.hidden = true;
        box.querySelector('.scan-foreign').hidden = true;
        stream ? (say('Point the camera at a QR code or barcode.'), loop()) : startCamera();
    });

    box.querySelector('.scan-close').addEventListener('click', function (e) {
        if (document.referrer && new URL(document.referrer).origin === location.origin && history.length > 1) {
            e.preventDefault();
            history.back();
        }
    });

    // Don't keep the camera on in the background
    document.addEventListener('visibilitychange', function () { document.hidden ? stopCamera() : startCamera(); });
    window.addEventListener('pagehide', stopCamera);
    window.addEventListener('pageshow', function (e) { if (e.persisted) { found = false; startCamera(); } });

    // BarcodeDetector where available (with all formats it supports), otherwise jsQR + ZXing (loaded only then, e.g. on iPhone)
    function loadZxing() {
        return new Promise(function (resolve) {
            var s = document.createElement('script');
            s.src = box.dataset.zxing;
            s.onload = s.onerror = function () { resolve(); };
            document.head.appendChild(s);
        });
    }
    var ready = Promise.resolve();
    if ('BarcodeDetector' in window) {
        ready = BarcodeDetector.getSupportedFormats().then(function (formats) {
            if (formats.length) detector = new BarcodeDetector({ formats: formats });
        }).catch(function () { /* use jsQR + ZXing */ });
    }
    ready.then(function () { return detector ? null : loadZxing(); }).then(function () {
        if (!detector && !window.ZXing) box.querySelector('.scan-qr-only').hidden = false;
        startCamera();
    });
})();

// Camera dialog for scanning on a page (without leaving it), used by:
//  - <button data-scan-location="<select id>"> on the item form: scan a location label → sets the location select;
//  - <button data-scan-move="<location page URL>" data-csrf="…"> on a location page: scan item labels one after another,
//    each is moved into that location (POST action=scan_move, JSON answer); the page reloads when the dialog closes.
// Both need data-jsqr (URL of jsQR, the QR fallback when the browser has no BarcodeDetector).
(function () {
    'use strict';
    var pickButtons = document.querySelectorAll('[data-scan-location]');
    var moveButtons = document.querySelectorAll('[data-scan-move]');
    if (!pickButtons.length && !moveButtons.length) return;
    var jsqrUrl = (pickButtons[0] || moveButtons[0]).dataset.jsqr;

    /* ---------- What a scanned text points to ---------- */

    function parseUrl(text) {
        text = String(text || '').trim().replace(/^url:\s*/i, '');
        try {
            var url = new URL(text, location.origin);
            return /^https?:$/.test(url.protocol) ? url : null;
        } catch (e) { return null; }
    }

    /** Location id in a scanned text (SL:LOC:<id>, …/locations/<id>, locations.php?id=<id>), or null. */
    function locationId(text) {
        var m = /^SL:LOC:(\d+)$/i.exec(String(text || '').trim());
        if (m) return m[1];
        var url = parseUrl(text);
        if (!url) return null;
        m = /\/locations\/(\d+)\/?$/.exec(url.pathname);
        if (m) return m[1];
        var id = url.searchParams.get('id') || '';
        return /\/locations(\.php)?$/.test(url.pathname) && /^\d+$/.test(id) ? id : null;
    }

    /** Item in a scanned text: {code} (SL:ITE:<code>, /item/CODE, /item/c/CODE, ?c=, a product barcode) or {item: id} (/item/<id>), or null. */
    function itemRef(text) {
        text = String(text || '').trim();
        var m = /^SL:ITE:([A-Za-z0-9_-]{1,32})$/i.exec(text);
        if (m) return { code: m[1] };
        if (/^(\d{8}|\d{12,14})$/.test(text)) return { code: text }; // product barcode used as item ID
        var url = parseUrl(text);
        if (!url || !/^SL:|^url:|^https?:/i.test(text)) return null;
        if ((m = /\/item\/c\/([A-Za-z0-9_-]{1,32})\/?$/.exec(url.pathname))) return { code: m[1] };
        if ((m = /\/item\/(\d+)\/?$/.exec(url.pathname))) return { item: m[1] };
        if ((m = /\/item\/([A-Za-z0-9_-]{1,32})\/?$/.exec(url.pathname))) return { code: m[1] };
        if (/\/item(\.php)?$/.test(url.pathname)) {
            if (url.searchParams.get('c')) return { code: url.searchParams.get('c') };
            if (/^\d+$/.test(url.searchParams.get('id') || '')) return { item: url.searchParams.get('id') };
        }
        return null;
    }

    /* ---------- The dialog: camera, photo fallback, decoding ---------- */

    var dlg, video, status, list, photo, torchBtn;
    var stream = null, detector = null, timer = null, busy = false, session = null;
    var canvas = document.createElement('canvas'), ctx = canvas.getContext('2d', { willReadFrequently: true });
    var jsqrLoading = null;

    function say(t) { status.textContent = t; }

    function build() {
        dlg = document.createElement('dialog');
        dlg.className = 'scan-pick';
        dlg.innerHTML =
            '<h2></h2>' +
            '<div class="scan-view"><video playsinline muted autoplay></video><div class="scan-frame" aria-hidden="true"></div></div>' +
            '<p class="scan-status" aria-live="polite"></p>' +
            '<ul class="scan-pick-list" hidden></ul>' +
            '<div class="scan-actions">' +
            '<button type="button" class="btn scan-torch" hidden>🔦 Light</button>' +
            '<label class="btn scan-photo">🖼️ Photo<input type="file" accept="image/*" capture="environment" hidden></label>' +
            '<button type="button" class="btn btn-ghost scan-cancel">Close</button>' +
            '</div>';
        document.body.appendChild(dlg);
        video = dlg.querySelector('video');
        status = dlg.querySelector('.scan-status');
        list = dlg.querySelector('.scan-pick-list');
        photo = dlg.querySelector('input[type=file]');
        torchBtn = dlg.querySelector('.scan-torch');
        dlg.querySelector('.scan-cancel').addEventListener('click', close);
        dlg.addEventListener('close', function () { stop(); if (session && session.onClose) session.onClose(); session = null; });
        dlg.addEventListener('click', function (e) { if (e.target === dlg) close(); }); // click on the backdrop
        torchBtn.addEventListener('click', function () {
            var track = stream && stream.getVideoTracks()[0];
            if (!track) return;
            var on = !torchBtn.classList.contains('btn-primary');
            track.applyConstraints({ advanced: [{ torch: on }] }).then(function () { torchBtn.classList.toggle('btn-primary', on); }).catch(function () {});
        });
        photo.addEventListener('change', function () {
            var file = photo.files[0];
            if (!file) return;
            say('Reading the photo…');
            var img = new Image();
            img.onload = function () {
                URL.revokeObjectURL(img.src);
                decode(img, img.naturalWidth, img.naturalHeight, true)
                    .then(function (t) { t ? handle(t, true) : say('No code found in the photo. Try again closer and sharper.'); })
                    .catch(function () { say('The photo could not be read.'); });
            };
            img.onerror = function () { say('The photo could not be read.'); };
            img.src = URL.createObjectURL(file);
            photo.value = '';
        });
    }

    function ensureDecoder() {
        if (detector || window.jsQR) return Promise.resolve();
        var ready = Promise.resolve();
        if ('BarcodeDetector' in window) {
            // all supported formats, so product barcodes used as item IDs are read too
            ready = BarcodeDetector.getSupportedFormats()
                .then(function (formats) { if (formats.length) detector = new BarcodeDetector({ formats: formats }); })
                .catch(function () { detector = null; });
        }
        return ready.then(function () {
            if (detector) return;
            jsqrLoading = jsqrLoading || new Promise(function (resolve) {
                var s = document.createElement('script');
                s.src = jsqrUrl;
                s.onload = s.onerror = function () { resolve(); };
                document.head.appendChild(s);
            });
            return jsqrLoading;
        });
    }

    function decode(source, w, h, thorough) {
        if (detector) {
            return detector.detect(source).then(function (codes) { return codes.length ? codes[0].rawValue : null; });
        }
        if (!window.jsQR) return Promise.resolve(null);
        var scale = Math.min(1, (thorough ? 1600 : 800) / Math.max(w, h));
        canvas.width = Math.round(w * scale);
        canvas.height = Math.round(h * scale);
        ctx.drawImage(source, 0, 0, canvas.width, canvas.height);
        var img = ctx.getImageData(0, 0, canvas.width, canvas.height);
        var code = jsQR(img.data, img.width, img.height, { inversionAttempts: thorough ? 'attemptBoth' : 'dontInvert' });
        return Promise.resolve(code ? code.data : null);
    }

    // The same code stays in view for a while: ignore repeats for 3 s (a photo always counts)
    var last = '', lastAt = 0;
    function handle(text, fromPhoto) {
        if (!session) return;
        var now = Date.now();
        if (!fromPhoto && text === last && now - lastAt < 3000) return loop();
        last = text;
        lastAt = now;
        busy = true;
        Promise.resolve(session.onCode(text)).then(function (keepGoing) {
            busy = false;
            if (keepGoing === false) close(); else loop();
        });
    }

    function loop() {
        clearTimeout(timer);
        timer = setTimeout(function () {
            if (!session || !stream) return;
            if (busy || video.readyState < 2 || !video.videoWidth) return loop();
            busy = true;
            decode(video, video.videoWidth, video.videoHeight, false)
                .then(function (t) { busy = false; t ? handle(t) : loop(); })
                .catch(function () { busy = false; loop(); });
        }, 150);
    }

    function stop() {
        clearTimeout(timer);
        if (stream) stream.getTracks().forEach(function (t) { t.stop(); });
        stream = null;
        busy = false;
        torchBtn.hidden = true;
        torchBtn.classList.remove('btn-primary');
    }

    function close() {
        stop();
        if (dlg.open) dlg.close();
    }

    /** Open the dialog: opts = {title, hint, onCode(text) → false to close / anything else to go on (or a Promise of it), onClose}. */
    function open(opts) {
        if (!dlg) build();
        session = opts;
        last = '';
        dlg.querySelector('h2').textContent = opts.title;
        list.innerHTML = '';
        list.hidden = true;
        dlg.showModal();
        say('Starting the camera…');
        ensureDecoder().then(function () {
            if (!dlg.open) return;
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                say('The camera is not available here (it needs HTTPS). Use “Photo” instead.');
                return;
            }
            return navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment', width: { ideal: 1280 }, height: { ideal: 720 } }, audio: false })
                .then(function (s) {
                    if (!dlg.open) { s.getTracks().forEach(function (t) { t.stop(); }); return; }
                    stream = s;
                    video.srcObject = s;
                    return video.play().then(function () {
                        say(opts.hint);
                        var track = s.getVideoTracks()[0];
                        var caps = track && track.getCapabilities ? track.getCapabilities() : {};
                        torchBtn.hidden = !caps.torch;
                        loop();
                    });
                })
                .catch(function (err) {
                    stop();
                    say(err && err.name === 'NotAllowedError'
                        ? 'Camera access was denied. Allow the camera for this site, or use “Photo”.'
                        : 'The camera could not be started. Use “Photo” instead.');
                });
        });
    }

    function addLine(text, ok) {
        var li = document.createElement('li');
        li.className = ok ? 'ok' : 'err';
        li.textContent = (ok ? '✓ ' : '✕ ') + text;
        list.insertBefore(li, list.firstChild);
        list.hidden = false;
    }

    document.addEventListener('visibilitychange', function () { if (document.hidden && dlg && dlg.open) close(); });

    /* ---------- Item form: pick the location ---------- */

    pickButtons.forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            var select = document.getElementById(btn.dataset.scanLocation);
            var note = document.getElementById(btn.id + '-note');
            if (!select || select.disabled) return;
            open({
                title: 'Scan a location label',
                hint: 'Point the camera at the location’s label.',
                onCode: function (text) {
                    var id = locationId(text);
                    var opt = id && select.querySelector('option[value="' + id + '"]');
                    if (!opt) {
                        say(id ? 'This location does not exist (anymore).' : 'That is no location label: ' + text);
                        return true;
                    }
                    if (navigator.vibrate) navigator.vibrate(80);
                    select.value = id;
                    select.dispatchEvent(new Event('change', { bubbles: true }));
                    if (note) {
                        note.textContent = 'Location set to ' + opt.textContent.trim().replace(/^└\s*/, '') + ' — save to apply.';
                        note.hidden = false;
                    }
                    return false;
                }
            });
        });
    });

    /* ---------- Location page: move scanned items here ---------- */

    moveButtons.forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            var moved = 0;
            open({
                title: btn.dataset.title || 'Scan items to move here',
                hint: 'Scan item labels one after another; each item moves here.',
                onCode: function (text) {
                    var ref = itemRef(text);
                    if (!ref) {
                        say('That is no item label: ' + text);
                        return true;
                    }
                    say('Moving…');
                    var body = new FormData();
                    body.append('_csrf', btn.dataset.csrf);
                    body.append('action', 'scan_move');
                    if (ref.code) body.append('code', ref.code); else body.append('item', ref.item);
                    return fetch(btn.dataset.scanMove, { method: 'POST', body: body, credentials: 'same-origin' })
                        .then(function (r) { return r.json(); })
                        .then(function (res) {
                            if (navigator.vibrate) navigator.vibrate(res.ok ? 80 : [60, 60, 60]);
                            addLine(res.message, res.ok);
                            if (res.moved) moved++;
                            say(moved + ' item(s) moved. Scan the next label, or Close.');
                            return true;
                        })
                        .catch(function () {
                            addLine('Could not move (no connection?).', false);
                            say('Scan again, or Close.');
                            return true;
                        });
                },
                onClose: function () { if (moved) location.reload(); }
            });
        });
    });
})();

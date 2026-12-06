// Draws QR labels on <canvas> from window.LABELS, shows them as images (for printing) and offers PNG / ZIP downloads.
// Runs after DOMContentLoaded because the QR library is loaded at the end of the page.
document.addEventListener("DOMContentLoaded", function () {
    var cfg = window.LABELS;
    var form = document.getElementById('label-form');
    var box = document.getElementById('labels');
    if (!cfg || !form) return;

    // Line styles per field: size relative to the base font size
    var STYLES = {
        name:        { size: 1.35, weight: 'bold' },
        icon:        { size: 1.35 },
        type:        { size: 0.8, upper: true, color: '#444' },
        category:    { size: 0.8, upper: true, color: '#444' },
        path:        { size: 0.8, color: '#555' },
        code:        { size: 0.9, mono: true },
        description: { size: 0.75, color: '#555' },
        brand:       { size: 0.9, color: '#333' },
        collection:  { size: 0.8, color: '#555' },
        tags:        { size: 0.75, color: '#555' }
    };

    function readDesign() {
        var fd = new FormData(form), num = function (k, min, max, def) {
            var v = parseInt(fd.get(k), 10);
            return isNaN(v) ? def : Math.max(min, Math.min(max, v));
        };
        return {
            fields: fd.getAll('fields[]'),
            layout: fd.get('layout') || 'left',
            width: num('width', 100, 4000, 600),
            height: num('height', 50, 4000, 300),
            font: num('font', 30, 300, 100),
            border: fd.getAll('border').indexOf('1') !== -1,
            print_mm: num('print_mm', 10, 300, 60)
        };
    }

    function fontFor(st, px) {
        return (st.weight || 'normal') + ' ' + Math.round(px) + 'px ' +
            (st.mono ? 'Consolas, "Courier New", monospace' : '"Segoe UI", Arial, "Segoe UI Emoji", "Apple Color Emoji", sans-serif');
    }

    // Split text into lines that fit maxW (breaking long words if needed; state.broke tells if that happened)
    function wrap(g, text, maxW, state) {
        var words = String(text).split(/\s+/), lines = [], cur = '';
        words.forEach(function (w) {
            var test = cur ? cur + ' ' + w : w;
            if (g.measureText(test).width <= maxW || !cur) {
                cur = test;
            } else {
                lines.push(cur);
                cur = w;
            }
            while (g.measureText(cur).width > maxW && cur.length > 1) { // single word too long
                if (state) state.broke = true;
                var cut = cur.length - 1;
                while (cut > 1 && g.measureText(cur.slice(0, cut)).width > maxW) cut--;
                lines.push(cur.slice(0, cut));
                cur = cur.slice(cut);
            }
        });
        if (cur) lines.push(cur);
        return lines;
    }

    function draw(label, d) {
        var W = d.width, H = d.height;
        var c = document.createElement('canvas');
        c.width = W;
        c.height = H;
        var g = c.getContext('2d');
        g.fillStyle = '#fff';
        g.fillRect(0, 0, W, H);
        var pad = Math.round(Math.min(W, H) * 0.07);

        if (d.border) {
            var lw = Math.max(1, Math.round(Math.min(W, H) * 0.012));
            g.strokeStyle = '#000';
            g.lineWidth = lw;
            g.strokeRect(lw / 2, lw / 2, W - lw, H - lw);
        }

        // Text lines (icon is drawn in front of the name)
        var data = label.data, lines = [];
        d.fields.forEach(function (f) {
            if (f === 'icon') return;
            var t = data[f];
            if (!t) return;
            var st = STYLES[f] || { size: 1 };
            if (f === 'name' && d.fields.indexOf('icon') !== -1 && data.icon) t = data.icon + ' ' + t;
            if (st.upper) t = t.toUpperCase();
            lines.push({ text: t, st: st });
        });
        if (d.fields.indexOf('icon') !== -1 && d.fields.indexOf('name') === -1 && data.icon) {
            lines.unshift({ text: data.icon, st: STYLES.icon });
        }
        var hasText = d.layout !== 'qr' && lines.length > 0;

        // QR placement
        var qr = qrcode(0, 'M');
        qr.addData(label.url);
        qr.make();
        var n = qr.getModuleCount(), area, qx, qy, tx, ty, tw, th, align;
        if (!hasText) {
            area = Math.min(W, H) - 2 * pad;
            qx = (W - area) / 2;
            qy = (H - area) / 2;
        } else if (d.layout === 'left') {
            area = Math.min(H - 2 * pad, W * 0.5);
            qx = pad;
            qy = (H - area) / 2;
            tx = qx + area + pad;
            ty = pad;
            tw = W - tx - pad;
            th = H - 2 * pad;
            align = 'left';
        } else {
            area = Math.min(W - 2 * pad, H * 0.6);
            qx = (W - area) / 2;
            qy = pad;
            tx = pad;
            ty = qy + area + pad * 0.6;
            tw = W - 2 * pad;
            th = H - ty - pad;
            align = 'center';
        }
        var cell = Math.max(1, Math.floor(area / n)), size = cell * n;
        var ox = Math.round(qx + (area - size) / 2), oy = Math.round(qy + (area - size) / 2);
        g.fillStyle = '#000';
        for (var r = 0; r < n; r++) {
            for (var col = 0; col < n; col++) {
                if (qr.isDark(r, col)) g.fillRect(ox + col * cell, oy + r * cell, cell, cell);
            }
        }

        if (hasText && tw > 10 && th > 5) {
            var base = (d.layout === 'left' ? H * 0.11 : H * 0.075) * d.font / 100;
            // Lay out all lines, then shrink until they fit the text area
            // (prefer shrinking over breaking words in the middle)
            var laid, total, state;
            for (var scale = 1; scale > 0.3; scale -= 0.05) {
                laid = [];
                total = 0;
                state = { broke: false };
                lines.forEach(function (ln) {
                    var px = base * ln.st.size * scale;
                    g.font = fontFor(ln.st, px);
                    wrap(g, ln.text, tw, state).forEach(function (t) {
                        laid.push({ t: t, st: ln.st, px: px });
                        total += px * 1.22;
                    });
                });
                if (total <= th && (!state.broke || scale <= 0.55)) break;
            }
            var y = ty + Math.max(0, (th - total) / 2);
            g.textBaseline = 'top';
            g.textAlign = align;
            laid.forEach(function (l) {
                if (y + l.px > ty + th + l.px * 0.3) return; // doesn't fit anymore
                g.font = fontFor(l.st, l.px);
                g.fillStyle = l.st.color || '#000';
                g.fillText(l.t, align === 'center' ? tx + tw / 2 : tx, y);
                y += l.px * 1.22;
            });
        }
        return c;
    }

    function download(blob, name) {
        var a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = name;
        document.body.appendChild(a);
        a.click();
        setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
    }

    var canvases = [];
    function render() {
        if (!box) return;
        var d = readDesign();
        box.style.setProperty('--print-w', d.print_mm + 'mm');
        box.innerHTML = '';
        canvases = cfg.labels.map(function (label) {
            var c = draw(label, d);
            var wrapEl = document.createElement('figure');
            wrapEl.className = 'label-png';
            var img = new Image();
            img.src = c.toDataURL('image/png');
            img.alt = label.data.name || label.data.code || '';
            img.title = label.url;
            img.style.aspectRatio = d.width + ' / ' + d.height;
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn-sm no-print';
            btn.textContent = 'PNG';
            btn.title = 'Download ' + label.file;
            btn.addEventListener('click', function () { c.toBlob(function (b) { download(b, label.file); }, 'image/png'); });
            wrapEl.appendChild(img);
            wrapEl.appendChild(btn);
            box.appendChild(wrapEl);
            return { canvas: c, file: label.file };
        });
    }

    // Live preview while editing the design; changing what is listed reloads the page
    var timer;
    form.addEventListener('input', function (e) {
        if (e.target.hasAttribute('data-reload')) return;
        clearTimeout(timer);
        timer = setTimeout(render, 150);
    });
    form.addEventListener('change', function (e) {
        if (e.target.hasAttribute('data-reload')) form.submit();
        else render();
    });
    form.querySelectorAll('[data-size]').forEach(function (a) {
        a.addEventListener('click', function (e) {
            e.preventDefault();
            var p = a.dataset.size.split('x');
            form.elements.width.value = p[0];
            form.elements.height.value = p[1];
            render();
        });
    });

    var zipBtn = document.getElementById('dl-zip');
    if (zipBtn) zipBtn.addEventListener('click', function () {
        var zip = new JSZip(), used = {};
        zipBtn.disabled = true;
        Promise.all(canvases.map(function (c) {
            return new Promise(function (res) {
                c.canvas.toBlob(function (b) {
                    var name = c.file, i = 2;
                    while (used[name]) name = c.file.replace(/\.png$/, '-' + (i++) + '.png');
                    used[name] = true;
                    zip.file(name, b);
                    res();
                }, 'image/png');
            });
        })).then(function () {
            return zip.generateAsync({ type: 'blob' });
        }).then(function (blob) {
            download(blob, 'qr-labels-' + cfg.kind + '.zip');
            zipBtn.disabled = false;
        });
    });

    render();
});

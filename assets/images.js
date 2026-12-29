// Item / location form: preview chosen photos and shrink large ones in the browser before uploading
// (the server has no image library, and phone photos are often 5–10 MB).
// Each choice adds to the photos chosen before (a phone camera gives one photo at a time, always named "image.jpg"):
// the photos get unique names, and ✕ takes one out again.
(function () {
    var input = document.getElementById('images');
    var preview = document.getElementById('image-preview');
    if (!input || !window.DataTransfer) return;
    var MAX = 1600, QUALITY = 0.85;
    var form = input.form, submits = form.querySelectorAll('[type=submit]');
    var pending = []; // [{file, label, url}] in upload order (new_label[n] / default "new:n" follow it)
    var defaultNew = null; // the pending photo chosen as default photo

    function shrink(file) {
        // GIFs may be animated and small files don't need it
        if (!/^image\/(jpeg|png|webp)$/.test(file.type)) return Promise.resolve(file);
        return new Promise(function (resolve) {
            var img = new Image(), url = URL.createObjectURL(file);
            img.onload = function () {
                URL.revokeObjectURL(url);
                var scale = Math.min(1, MAX / Math.max(img.naturalWidth, img.naturalHeight));
                // WebP is always converted to JPEG so the photo can also be used in PDF exports
                if (scale === 1 && file.size < 1.5 * 1024 * 1024 && file.type !== 'image/webp') return resolve(file);
                var c = document.createElement('canvas');
                c.width = Math.round(img.naturalWidth * scale);
                c.height = Math.round(img.naturalHeight * scale);
                c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
                var type = file.type === 'image/png' ? 'image/png' : 'image/jpeg';
                c.toBlob(function (blob) {
                    if (!blob || (blob.size >= file.size && file.type !== 'image/webp')) return resolve(file);
                    var name = file.name.replace(/\.[^.]+$/, '') + (type === 'image/png' ? '.png' : '.jpg');
                    resolve(new File([blob], name, { type: type, lastModified: Date.now() }));
                }, type, QUALITY);
            };
            img.onerror = function () { URL.revokeObjectURL(url); resolve(file); };
            img.src = url;
        });
    }

    // "image.jpg" chosen twice becomes image.jpg and image-2.jpg
    function uniqueName(file) {
        var taken = pending.map(function (p) { return p.file.name.toLowerCase(); });
        if (taken.indexOf(file.name.toLowerCase()) < 0) return file;
        var m = file.name.match(/^(.*?)(\.[^.]*)?$/), base = m[1] || 'photo', ext = m[2] || '', n = 2;
        while (taken.indexOf((base + '-' + n + ext).toLowerCase()) >= 0) n++;
        return new File([file], base + '-' + n + ext, { type: file.type, lastModified: file.lastModified });
    }

    // the typed labels and the default choice are kept while photos are added or removed
    function keepInputs() {
        pending.forEach(function (p, n) {
            var l = preview.querySelector('input[name="new_label[' + n + ']"]');
            if (l) p.label = l.value;
        });
        var d = form.querySelector('input[name="default_image"]:checked');
        defaultNew = d && /^new:\d+$/.test(d.value) ? pending[+d.value.slice(4)] || null : (d ? null : defaultNew);
    }

    function render() {
        var dt = new DataTransfer();
        pending.forEach(function (p) { dt.items.add(p.file); });
        input.files = dt.files;
        preview.innerHTML = '';
        var hasDefault = !!form.querySelector('input[name="default_image"]:not([value^="new:"])');
        var checkedOld = form.querySelector('input[name="default_image"]:not([value^="new:"]):checked');
        pending.forEach(function (p, n) {
            var fig = document.createElement('div');
            fig.className = 'image-edit';
            var img = document.createElement('img');
            img.className = 'item-thumb item-thumb-lg';
            img.src = p.url;
            var cap = document.createElement('span');
            cap.className = 'muted small';
            cap.textContent = 'new · ' + Math.round(p.file.size / 1024) + ' KB ';
            var del = document.createElement('button');
            del.type = 'button';
            del.className = 'btn btn-sm btn-icon';
            del.textContent = '✕';
            del.title = 'Remove';
            del.setAttribute('aria-label', 'Remove');
            del.addEventListener('click', function () {
                keepInputs();
                var gone = pending.splice(n, 1)[0];
                URL.revokeObjectURL(gone.url);
                if (defaultNew === gone) defaultNew = null;
                render();
            });
            cap.appendChild(del);
            var label = document.createElement('input');
            label.type = 'text';
            label.name = 'new_label[' + n + ']';
            label.maxLength = 100;
            label.placeholder = 'Label (optional)';
            label.className = 'image-label';
            label.value = p.label || '';
            var def = document.createElement('label');
            def.className = 'check';
            var checked = defaultNew ? defaultNew === p : (!hasDefault && !checkedOld && n === 0);
            def.innerHTML = '<input type="radio" name="default_image" value="new:' + n + '"' + (checked ? ' checked' : '') + '> Default photo';
            fig.appendChild(img);
            fig.appendChild(cap);
            fig.appendChild(label);
            fig.appendChild(def);
            preview.appendChild(fig);
        });
    }

    var busy = false;
    input.addEventListener('change', function () {
        if (busy) return;
        var files = Array.prototype.slice.call(input.files);
        // the browser has replaced the list with the new choice: the photos chosen before come back in render()
        if (!files.length) { render(); return; }
        keepInputs();
        busy = true;
        submits.forEach(function (b) { b.disabled = true; });
        var note = document.createElement('span');
        note.className = 'muted small';
        note.textContent = 'Preparing ' + files.length + ' photo(s)…';
        preview.appendChild(note);
        Promise.all(files.map(shrink)).then(function (out) {
            out.forEach(function (f) {
                f = uniqueName(f);
                pending.push({ file: f, label: '', url: URL.createObjectURL(f) });
            });
        }).finally(function () {
            render();
            busy = false;
            submits.forEach(function (b) { b.disabled = false; });
        });
    });
})();

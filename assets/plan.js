// Floor plan pin editor (location page, administrators). "Edit pins" shows the editor above the plan:
// pick a location (buttons), click on the plan to place its pin (the next unplaced location is picked then),
// drag pins to move them, "Save pins" sends all positions (in % of the image) as JSON. See lib/plans.php.
(function () {
    'use strict';
    var btn = document.getElementById('plan-edit-btn');
    var editor = document.getElementById('plan-editor');
    var plan = document.querySelector('#plan .plan');
    if (!btn || !editor || !plan) return;
    var chips = Array.prototype.slice.call(editor.querySelectorAll('.plan-chip'));
    var status = document.getElementById('plan-status');
    var removeBtn = document.getElementById('plan-remove');
    var editing = false, drag = null, moved = false, current = null, dirty = false;

    /** Reload the page with the (collapsible) plan card open again. */
    function reopen() { location.hash = 'plan'; location.reload(); }
    function pins() { return plan.querySelectorAll('.plan-pin'); }
    function pinOf(id) { return plan.querySelector('.plan-pin[data-location="' + id + '"]'); }
    function chipOf(id) { return editor.querySelector('.plan-chip[data-location="' + id + '"]'); }

    /** Pointer position on the plan in %, clamped to it. */
    function pos(e) {
        var r = plan.getBoundingClientRect();
        return {
            x: Math.max(0, Math.min(100, (e.clientX - r.left) / r.width * 100)),
            y: Math.max(0, Math.min(100, (e.clientY - r.top) / r.height * 100))
        };
    }

    function setPos(pin, p) {
        pin.style.left = p.x.toFixed(2) + '%';
        pin.style.top = p.y.toFixed(2) + '%';
    }

    function makePin(id) {
        var chip = chipOf(id);
        var a = document.createElement('a');
        a.className = 'plan-pin';
        a.dataset.location = id;
        a.href = '#';
        a.innerHTML = '<span class="plan-pin-dot"></span><span class="plan-pin-label"></span>';
        a.firstChild.textContent = chip ? chip.dataset.icon : '📍';
        a.lastChild.textContent = chip ? chip.dataset.name : id;
        plan.appendChild(a);
        return a;
    }

    function changed(text) {
        dirty = true;
        status.textContent = text + ' — not saved yet.';
    }

    function refresh() {
        chips.forEach(function (c) {
            c.classList.toggle('placed', !!pinOf(c.dataset.location));
            c.classList.toggle('active', c.dataset.location === current);
            c.setAttribute('aria-selected', c.dataset.location === current ? 'true' : 'false');
        });
        pins().forEach(function (p) { p.classList.toggle('plan-pin-here', p.dataset.location === current); });
        removeBtn.disabled = !current || !pinOf(current);
        if (!dirty) {
            var c = current && chipOf(current);
            status.textContent = c ? 'Now click on the plan where “' + c.dataset.name + '” is.' : (chips.length ? 'Pick a location above.' : '');
        }
    }

    function select(id) {
        current = id ? String(id) : null;
        refresh();
    }

    /** The next location without a pin (after the current one), or null. */
    function nextUnplaced() {
        var start = Math.max(0, chips.findIndex(function (c) { return c.dataset.location === current; }));
        for (var i = 1; i <= chips.length; i++) {
            var c = chips[(start + i) % chips.length];
            if (!pinOf(c.dataset.location)) return c.dataset.location;
        }
        return null;
    }

    btn.addEventListener('click', function () {
        editing = !editing;
        editor.hidden = !editing;
        plan.classList.toggle('plan-editing', editing);
        btn.textContent = editing ? 'Stop editing' : 'Edit pins';
        if (editing) {
            var first = chips.find(function (c) { return !pinOf(c.dataset.location); }) || chips[0];
            select(first ? first.dataset.location : null);
            editor.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        } else if (dirty) {
            if (confirm('Discard the pins you have not saved?')) { dirty = false; reopen(); }
            else { editing = true; editor.hidden = false; plan.classList.add('plan-editing'); btn.textContent = 'Stop editing'; }
        } else {
            select(null);
        }
    });
    document.getElementById('plan-cancel').addEventListener('click', function () { dirty = false; reopen(); });
    chips.forEach(function (c) { c.addEventListener('click', function () { select(c.dataset.location); }); });

    removeBtn.addEventListener('click', function () {
        var p = current && pinOf(current);
        if (!p) return;
        p.remove();
        changed('Pin of “' + chipOf(current).dataset.name + '” removed');
        refresh();
    });

    // In edit mode, pins are not links: a click selects, a drag moves; a click on the plan places the selected location
    plan.addEventListener('click', function (e) {
        if (!editing) return;
        e.preventDefault();
        if (moved) { moved = false; return; }
        var pin = e.target.closest('.plan-pin');
        if (pin) { select(pin.dataset.location); return; }
        if (!current) { status.textContent = 'Pick a location above first.'; return; }
        var placedName = chipOf(current) ? chipOf(current).dataset.name : '';
        var p = pinOf(current) || makePin(current);
        setPos(p, pos(e));
        changed('“' + placedName + '” placed');
        select(nextUnplaced() || current);
    });

    plan.addEventListener('pointerdown', function (e) {
        var pin = editing && e.target.closest('.plan-pin');
        if (!pin) return;
        e.preventDefault();
        drag = pin;
        moved = false;
        try { pin.setPointerCapture(e.pointerId); } catch (err) { /* old browsers */ }
        select(pin.dataset.location);
    });
    plan.addEventListener('pointermove', function (e) {
        if (!drag) return;
        moved = true;
        setPos(drag, pos(e));
    });
    function endDrag() {
        if (drag && moved) changed('“' + (chipOf(drag.dataset.location) ? chipOf(drag.dataset.location).dataset.name : '') + '” moved');
        drag = null;
    }
    plan.addEventListener('pointerup', endDrag);
    plan.addEventListener('pointercancel', endDrag);

    window.addEventListener('beforeunload', function (e) {
        if (dirty && !document.getElementById('plan-save-form').dataset.sending) { e.preventDefault(); e.returnValue = ''; }
    });

    document.getElementById('plan-save-form').addEventListener('submit', function () {
        var list = [];
        pins().forEach(function (p) {
            list.push({ location_id: +p.dataset.location, x: parseFloat(p.style.left), y: parseFloat(p.style.top) });
        });
        document.getElementById('plan-pins-json').value = JSON.stringify(list);
        this.dataset.sending = '1';
    });
})();

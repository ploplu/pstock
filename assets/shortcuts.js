// Keyboard shortcuts (not while typing in a field): / search, n new item, e edit this page, s scanner, ? the list.
// The targets are links marked with data-shortcut="n|e|s" on the page; "/" focuses the search box or opens the item list.
(function () {
    'use strict';
    const help = document.getElementById('shortcuts-help');
    document.addEventListener('keydown', function (e) {
        if (e.ctrlKey || e.metaKey || e.altKey || e.defaultPrevented) return;
        const el = e.target;
        if (el.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName)) return;
        if (document.querySelector('dialog[open]:not(#shortcuts-help)')) return; // a scanner or photo dialog is open
        const key = e.key;
        if (key === '/') {
            const box = document.querySelector('input[name="q"]');
            e.preventDefault();
            if (box) { box.focus(); box.select(); } else if (help) { location.href = help.dataset.items; }
        } else if (key === '?') {
            if (help && help.showModal) { e.preventDefault(); help.open ? help.close() : help.showModal(); }
        } else if (/^[nes]$/.test(key)) {
            const link = document.querySelector('[data-shortcut="' + key + '"]');
            if (link) { e.preventDefault(); link.click(); }
        }
    });
    if (help) help.addEventListener('click', e => { if (e.target === help || e.target.closest('.shortcuts-close')) help.close(); });
})();

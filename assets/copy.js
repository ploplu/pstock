// Copy buttons: <button class="copy-btn" data-copy="text"> copies the text and shows ✓ for a moment.
// navigator.clipboard needs HTTPS (or localhost); otherwise a hidden textarea + execCommand('copy') is used.
document.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-copy]');
    if (!btn) return;
    e.preventDefault();
    var text = btn.dataset.copy;
    function fallback() {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        var ok = false;
        try { ok = document.execCommand('copy'); } catch (err) { /* not allowed */ }
        ta.remove();
        return ok ? Promise.resolve() : Promise.reject();
    }
    var done = navigator.clipboard && window.isSecureContext ? navigator.clipboard.writeText(text).catch(fallback) : fallback();
    done.then(function () {
        var old = btn.textContent;
        btn.textContent = '✓';
        btn.classList.add('copied');
        setTimeout(function () { btn.textContent = old; btn.classList.remove('copied'); }, 1200);
    }).catch(function () {
        window.prompt('Copy:', text);
    });
});

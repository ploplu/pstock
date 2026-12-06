// Picture library dialog (library_picker() in lib/helpers.php): tick pictures in the dialog, then they are shown
// next to the photos with a "Default photo" choice. Pictures of the item's category (the #category_id select, or the
// dialog's data-category) and for all categories are shown; the others on request.
(function () {
    const dlg = document.getElementById('library-dialog'), open = document.getElementById('library-open'), chosen = document.getElementById('library-chosen');
    if (!dlg || !open || !chosen) return;
    const boxes = [...dlg.querySelectorAll('input[name="library[]"]')];
    const items = [...dlg.querySelectorAll('.library-pick-item')];
    const all = document.getElementById('library-all'), allWrap = document.getElementById('library-all-wrap');
    const search = document.getElementById('library-search'), none = document.getElementById('library-none');
    const catSel = document.getElementById('category_id');

    function filter() {
        const category = catSel ? catSel.value : (dlg.dataset.category || '');
        const term = search.value.trim().toLowerCase();
        let others = 0, shown = 0;
        items.forEach(p => {
            const mine = p.dataset.category === '' || p.dataset.category === category;
            if (!mine) others++;
            p.hidden = (!mine && !all.checked && !p.querySelector('input').checked) || (term !== '' && !p.dataset.name.includes(term));
            if (!p.hidden) shown++;
        });
        none.hidden = shown > 0;
        allWrap.hidden = others === 0;
    }

    function render() {
        const current = document.querySelector('input[name=default_image]:checked');
        const def = current ? current.value : chosen.dataset.default;
        chosen.replaceChildren(...boxes.filter(b => b.checked).map(b => {
            const div = document.createElement('div');
            div.className = 'image-edit';
            const img = b.parentElement.querySelector('img').cloneNode();
            img.className = 'item-thumb item-thumb-lg';
            const name = document.createElement('span');
            name.className = 'small';
            name.textContent = '🗃️ ' + b.dataset.name;
            const radio = Object.assign(document.createElement('input'), {type: 'radio', name: 'default_image', value: 'lib:' + b.value, checked: def === 'lib:' + b.value});
            const rl = document.createElement('label');
            rl.className = 'check';
            rl.append(radio, ' ' + dlg.dataset.tDefault);
            const rm = Object.assign(document.createElement('button'), {type: 'button', className: 'btn btn-sm btn-ghost', textContent: dlg.dataset.tRemove});
            rm.addEventListener('click', () => { b.checked = false; render(); filter(); });
            div.append(img, name, rl, rm);
            return div;
        }));
        chosen.hidden = !chosen.children.length;
    }

    open.addEventListener('click', () => { filter(); dlg.showModal ? dlg.showModal() : dlg.setAttribute('open', ''); });
    dlg.querySelectorAll('.library-close').forEach(b => b.addEventListener('click', () => dlg.close()));
    dlg.addEventListener('click', e => { if (e.target === dlg) dlg.close(); }); // click on the backdrop
    dlg.addEventListener('close', render);
    boxes.forEach(b => b.addEventListener('change', render));
    all.addEventListener('change', filter);
    search.addEventListener('input', filter);
    search.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); }); // don't submit the form
    if (catSel) catSel.addEventListener('change', filter);
    filter();
    render();
})();

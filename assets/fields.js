// Custom fields with several values (field_list_input() in lib/helpers.php): "+ Add" appends an empty row from the
// field's <template>, ✕ removes a row (the last one is only emptied, so the field stays in the form).
document.addEventListener('click', function (e) {
    const add = e.target.closest('.cf-list-add');
    if (add) {
        const list = add.closest('.cf-list'), tpl = list.querySelector('template');
        const n = parseInt(list.dataset.next || '0', 10);
        list.dataset.next = n + 1;
        const holder = document.createElement('div');
        holder.innerHTML = tpl.innerHTML.replaceAll('__N__', String(n));
        const row = holder.firstElementChild;
        list.insertBefore(row, tpl);
        const first = row.querySelector('input, select');
        if (first) first.focus();
        return;
    }
    const remove = e.target.closest('.cf-list-remove');
    if (remove) {
        const list = remove.closest('.cf-list'), row = remove.closest('.cf-list-row');
        if (list.querySelectorAll('.cf-list-row').length > 1) {
            row.remove();
        } else {
            row.querySelectorAll('input').forEach(i => { i.value = ''; });
            row.querySelectorAll('select').forEach(s => { s.selectedIndex = 0; });
        }
    }
});

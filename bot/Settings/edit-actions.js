document.addEventListener('DOMContentLoaded', () => {
    const save = document.querySelector('.action-button.save');
    const exit = document.querySelector('.action-button.exit');
    if (!save || !exit) return;
    const form = save.form || document.querySelector('form');
    const snapshot = () => JSON.stringify(Array.from(new FormData(form)));
    const baseline = snapshot();
    const initialText = exit.innerHTML;
    function changed() { return baseline !== snapshot(); }
    function sync() {
        const dirty = changed();
        save.style.setProperty('display', dirty ? 'inline-flex' : 'none', 'important');
        if (dirty) exit.textContent = 'انصراف از تغییرات';
        else if (exit.innerHTML !== initialText) exit.innerHTML = initialText;
    }
    form.addEventListener('input', sync);
    form.addEventListener('change', sync);
    form.addEventListener('click', () => setTimeout(sync, 0));
    addEventListener('pageshow', sync);
    exit.addEventListener('click', event => {
        if (changed()) {
            event.preventDefault();
            location.replace(location.pathname + location.search);
        }
    });
    sync();
});

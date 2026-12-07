/** "Available quantity" on sample forms: the bag size only matters for bags. */
export function initLotFields() {
    const sync = (select) => {
        const bag = select.closest('[data-lot]')?.querySelector('[data-lot-bag]');
        bag?.closest('.mb-0, .col-4')?.classList.toggle('d-none', select.value !== 'bag');
    };
    document.addEventListener('change', (event) => {
        const select = event.target.closest('[data-lot-unit]');
        if (select) sync(select);
    });
    document.querySelectorAll('[data-lot-unit]').forEach(sync);
}

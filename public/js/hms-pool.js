(function () {
    'use strict';
    const form = document.getElementById('pool-booking');
    if (!form) return;
    const result = document.getElementById('pool-result');
    const token = document.getElementById('quote_token');
    const save = document.getElementById('pool-save');
    const contact = document.getElementById('contact_id');
    const stay = document.getElementById('stay_id');
    const visitor = document.getElementById('visitor_type');
    let revision = 0;
    function invalidate() { revision++; token.value = ''; save.disabled = true; result.textContent = 'Check availability and pricing before saving.'; }
    function options(select, rows, label) {
        select.replaceChildren(new Option(label, ''));
        rows.forEach(row => select.add(new Option(row.name || row.ref_no || ('Stay #' + row.id), row.id)));
    }
    async function json(url, config) {
        const response = await fetch(url, Object.assign({headers: {'Accept': 'application/json'}, cache: 'no-store', credentials: 'same-origin'}, config));
        const body = await response.json();
        if (!response.ok) throw new Error(body.errors ? Object.values(body.errors).flat().join(' ') : (body.message || 'Request failed.'));
        return body;
    }
    function message(error) { result.textContent = error.message || 'Request failed. Please retry.'; }
    form.addEventListener('input', invalidate);
    form.addEventListener('change', invalidate);
    document.getElementById('pool-find').addEventListener('click', async function () {
        invalidate(); options(contact, [], 'Loading customers…'); options(stay, [], 'No stay selected');
        try {
            const body = await json(form.dataset.guests + '?q=' + encodeURIComponent(document.getElementById('guest_search').value));
            options(contact, body.contacts, 'Select existing customer (first 30; refine search)');
        } catch (e) { message(e); }
    });
    async function loadStays() {
        options(stay, [], 'No stay selected'); stay.required = visitor.value === 'in_house'; stay.disabled = visitor.value !== 'in_house';
        if (!contact.value || stay.disabled) return;
        const selected = contact.value;
        try {
            const body = await json(form.dataset.guests + '?contact_id=' + encodeURIComponent(selected));
            if (selected === contact.value && visitor.value === 'in_house') options(stay, body.stays, 'Select active checked-in stay');
        } catch (e) { message(e); }
    }
    contact.addEventListener('change', loadStays); visitor.addEventListener('change', loadStays); loadStays();
    document.getElementById('pool-quote').addEventListener('click', async function () {
        invalidate(); if (!form.reportValidity()) return;
        const version = revision;
        result.textContent = 'Checking availability and pricing…';
        try {
            const body = await json(form.dataset.quote, {method: 'POST', body: new FormData(form)});
            if (version !== revision) return;
            result.textContent = body.snapshot.currency.code + ' · Base: ' + body.snapshot.base + ' · Service: ' + body.snapshot.service + ' · Tax: ' + body.snapshot.tax_amount + ' · Total: ' + body.snapshot.total + ' · Capacity available: ' + body.available.remaining + '. Payment pending.';
            token.value = body.token; save.disabled = false;
        } catch (e) { if (version === revision) message(e); }
    });
    form.addEventListener('submit', function (event) {
        if (!token.value) { event.preventDefault(); return; }
        save.disabled = true;
    });
}());

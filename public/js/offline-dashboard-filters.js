/* Keep the normal dashboard's location/date controls usable with exact saved totals. */
(function () {
    'use strict';
    const config = window.OfflineConfig || {};
    const base = config.baseUrl || new URL('./', document.baseURI).href;
    if (config.anonymous || !offlineDashboardPolicy.isHome(location.href, base)) return;
    const dateButton = document.getElementById('dashboard_date_filter');
    if (!dateButton) return;
    const frozen = document.documentElement.dataset.offlineDashboard === 'true';
    const model = offlineDashboardData;
    let options;
    let starting;
    let selection;
    let painting = 0;
    let locationSelect = document.getElementById('dashboard_location');
    const status = document.createElement('p'); status.id = 'offline-dashboard-filter-status';
    status.className = 'offline-filter-status'; status.setAttribute('role', 'status');
    dateButton.parentElement.append(status);
    const say = message => { status.textContent = message; };

    async function get(path) {
        const owner = await offlineStore.identity();
        const controller = new AbortController(); const timer = setTimeout(() => controller.abort(), 20000);
        try {
            const response = await fetch(new URL('offline/dashboard/' + path, base), {
                credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: controller.signal,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest',
                    'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId }
            });
            if (!response.ok) throw new Error(response.status === 403 ? 'Dashboard filter access is not available to this account.' : 'Could not download dashboard filter data.');
            const data = await response.json();
            if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The signed-in account changed.');
            return { data, owner };
        } finally { clearTimeout(timer); }
    }

    function locations() {
        return [...(options.allLocations ? [{ id: '', name: 'All locations' }] : []), ...options.locations];
    }
    function allowed(location) { return locations().some(row => String(row.id) === String(location)); }
    function rangeNow() {
        const picker = window.jQuery && jQuery('#dashboard_date_filter').data('daterangepicker');
        return picker ? { start: picker.startDate.format('YYYY-MM-DD'), end: picker.endDate.format('YYYY-MM-DD') }
            : { start: options.today, end: options.today };
    }
    async function storeTotals(location, range, data, owner, label) {
        model.metrics(data);
        if (!allowed(location)) return;
        await offlineStore.put('dashboard-totals', model.key(location, range.start, range.end), {
            location: String(location || ''), start: range.start, end: range.end,
            label: label || range.start + ' to ' + range.end, data, savedAt: Date.now()
        }, 'business', owner.scope);
    }

    async function initialize() {
        if (starting) return starting;
        starting = (async () => {
            try {
                if (!frozen) {
                    // Reuse location definitions already rendered by /home. No extra API request.
                    const rendered = JSON.parse(document.getElementById('dashboard-offline-locations')?.textContent || '{}');
                    const owner = await offlineStore.identity();
                    options = {
                        locations: Object.entries(rendered).map(([id, name]) => ({ id, name })),
                        allLocations: Boolean(config.dashboardAllLocations),
                        today: window.moment ? moment().format('YYYY-MM-DD') : new Date().toISOString().slice(0, 10)
                    };
                    await offlineStore.put('dashboard', 'filter-options', options, 'business', owner.scope);
                } else options = (await offlineStore.get('dashboard', 'filter-options'))?.data;
                if (!options) { say('Open the dashboard online once to save its location options.'); return; }
                if (frozen) { await frozenControls(); return; }
                say('Only location/date results you view online are saved for offline use.');
            } catch (error) { say(error.message); }
            finally { starting = null; }
        })();
        return starting;
    }

    function format(value) {
        const read = (id, fallback) => document.getElementById(id)?.value ?? fallback;
        const precision = Math.max(0, Math.min(6, Number(read('__precision', 2))));
        const parts = Math.abs(value).toFixed(precision).split('.');
        const amount = (value < 0 ? '-' : '') + parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, read('__thousand', ',')) +
            (precision ? read('__decimal', '.') + parts[1] : '');
        const symbol = read('__symbol', '');
        return read('__symbol_placement', 'before') === 'after' ? amount + ' ' + symbol : symbol + ' ' + amount;
    }

    let panel;
    let startInput;
    let endInput;
    let periodSelect;
    async function periods() {
        const entries = await offlineStore.list('dashboard-totals');
        periodSelect.replaceChildren(new Option('Choose a downloaded period', ''));
        const currentLocation = locationSelect.value;
        const ranges = new Map(entries.filter(entry => entry.data.location === currentLocation)
            .map(entry => [JSON.stringify([entry.data.start, entry.data.end]), entry.data]));
        [...ranges].sort((a, b) => b[1].end.localeCompare(a[1].end)).forEach(([key, entry]) => {
            periodSelect.add(new Option(entry.label + ' (' + entry.start + ' → ' + entry.end + ')', key));
        });
    }

    async function apply() {
        const serial = ++painting;
        const location = locationSelect.value;
        const start = startInput.value; const end = endInput.value;
        if (!start || !end || end < start) { say('Choose a valid start and end date.'); return; }
        try {
            await offlineStore.identity();
            let saved = await offlineStore.get('dashboard-totals', model.key(location, start, end));
            if (offlineApp.connected) {
                const result = await get('totals?' + new URLSearchParams({ start, end, location_id: location }));
                await storeTotals(location, { start, end }, result.data, result.owner);
                saved = await offlineStore.get('dashboard-totals', model.key(location, start, end));
            }
            if (serial !== painting) return;
            if (!saved) {
                locationSelect.value = selection?.location ?? location;
                say('This location/date range has not been downloaded. The displayed figures are unchanged. Choose a downloaded period, or connect and use this range once.');
                panel.hidden = false;
                await periods();
                return;
            }
            const metrics = model.metrics(saved.data.data);
            for (const [name, value] of Object.entries(metrics)) document.querySelectorAll('.' + name).forEach(node => { node.textContent = format(value); });
            // Clear the old online tooltip contents rather than displaying another range's amounts.
            ['total_prp', 'total_srp'].forEach(id => document.getElementById(id)?.removeAttribute('data-content'));
            const span = dateButton.querySelector('span'); if (span) span.textContent = start + ' ~ ' + end;
            selection = { location, start, end };
            document.documentElement.dataset.offlineDashboardRange = JSON.stringify({ start, end });
            panel.hidden = true;
            say(`Summary totals: ${locationSelect.selectedOptions[0].textContent}, ${start} to ${end}. Downloaded ${new Date(saved.data.savedAt).toLocaleString()}. Charts and tables retain their saved view.`);
        } catch (error) { say(error.message); }
    }

    async function frozenControls() {
        if (panel) return;
        const liveRange = !frozen ? rangeNow() : null;
        if (window.jQuery) {
            const picker = jQuery(dateButton).data('daterangepicker');
            if (picker) picker.remove();
            if (locationSelect) {
                if (jQuery(locationSelect).data('select2')) jQuery(locationSelect).select2('destroy');
                jQuery(locationSelect).off('change');
            }
        }
        if (!locationSelect) {
            locationSelect = document.createElement('select'); locationSelect.id = 'dashboard_location';
            locationSelect.className = 'form-control'; dateButton.parentElement.insertBefore(locationSelect, dateButton);
        }
        const oldLocation = locationSelect.value;
        locationSelect.parentElement.querySelectorAll('.select2-container').forEach(node => node.remove());
        locationSelect.classList.remove('select2-hidden-accessible'); locationSelect.removeAttribute('aria-hidden'); locationSelect.removeAttribute('tabindex');
        locationSelect.replaceChildren(...locations().map(row => new Option(row.name, String(row.id))));
        if (allowed(oldLocation)) locationSelect.value = oldLocation;
        locationSelect.disabled = false; dateButton.disabled = false;
        panel = document.createElement('div'); panel.id = 'offline-dashboard-date-panel'; panel.className = 'offline-date-panel'; panel.hidden = true;
        periodSelect = document.createElement('select'); periodSelect.setAttribute('aria-label', 'Downloaded periods');
        const label = (text, input) => { const node = document.createElement('label'); node.textContent = text; node.append(input); panel.append(node); };
        label('Downloaded periods', periodSelect);
        startInput = document.createElement('input'); startInput.type = 'date'; label('From', startInput);
        endInput = document.createElement('input'); endInput.type = 'date'; label('To', endInput);
        const current = document.documentElement.dataset.offlineDashboardRange;
        let range = liveRange || { start: options.today, end: options.today };
        try { if (current) range = JSON.parse(current); } catch (error) { /* Use the downloaded business date. */ }
        startInput.value = range.start; endInput.value = range.end;
        selection = { location: locationSelect.value, ...range };
        const button = document.createElement('button'); button.type = 'button'; button.textContent = 'Apply date filter'; button.className = 'btn btn-primary';
        button.addEventListener('click', apply); panel.append(button);
        dateButton.parentElement.append(panel);
        dateButton.addEventListener('click', async () => { await periods(); panel.hidden = !panel.hidden; });
        periodSelect.addEventListener('change', () => {
            if (!periodSelect.value) return;
            const [start, end] = JSON.parse(periodSelect.value); startInput.value = start; endInput.value = end;
        });
        locationSelect.addEventListener('change', async () => { await periods(); await apply(); });
        await periods();
        say('Location and date filters use downloaded summary totals. Charts and tables retain their saved view.');
    }

    if (!frozen && window.jQuery) jQuery(document).ajaxSuccess(async (event, xhr, settings, data) => {
        const url = new URL(settings.url, base);
        if (url.pathname !== new URL('home/get-totals', base).pathname) return;
        try {
            if (!options) await initialize();
            if (!options) return;
            const params = new URLSearchParams(typeof settings.data === 'string' ? settings.data : settings.data || {});
            const range = { start: params.get('start'), end: params.get('end') };
            if (!range.start || !range.end || params.get('user_id')) return;
            const location = params.get('location_id') || '';
            await storeTotals(location, range, data, await offlineStore.identity());
            say('This location/date result is saved for offline use.');
        } catch (error) { say(error.message); }
    });
    window.addEventListener('offline:connected', initialize);
    window.addEventListener('offline', () => {
        if (options) frozenControls().catch(error => say(error.message));
        else say('Open the dashboard online once to save its location options.');
    });
    if (frozen) initialize();
    else if (offlineApp.connected) initialize();
})();

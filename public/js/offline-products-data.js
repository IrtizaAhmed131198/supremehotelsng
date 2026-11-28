(function (root) {
    'use strict';
    function quickPayload(entries, references, separators = {}, original = null) {
        const values = {};
        const locations = [];
        const extras = {};
        let skippedImages = 0;
        const extraNames = new Set(['secondary_unit_id', 'warranty_id', 'weight', 'preparation_time_in_minutes',
            'not_for_selling', 'enable_sr_no', 'expiry_period', 'referral_commission_type', 'referral_commission_amount']);
        const basic = new Set(['_token', 'name', 'sku', 'type', 'unit_id', 'brand_id', 'category_id', 'tax', 'tax_type',
            'barcode_type', 'enable_stock', 'alert_quantity', 'product_description', 'single_dpp', 'single_dpp_inc_tax',
            'single_dsp', 'single_dsp_inc_tax', 'profit_percent', 'product_locations[]', 'submit_type', 'barcode', 'sub_category_id']);
        for (const [key, value] of entries) {
            if (typeof value === 'object' && value !== null) {
                if (value.size === 0) continue;
                if (key === 'image' || key === 'variation_images[]') { skippedImages++; continue; }
                throw new Error('Attachments must be saved using the online product form.');
            }
            const text = String(value).trim();
            if (key === 'product_locations[]') { if (text) locations.push(text); continue; }
            if (key === 'sub_unit_ids[]') { if (text) (extras.sub_unit_ids ||= []).push(text); continue; }
            if (extraNames.has(key) || /^product_custom_field(?:[1-9]|1\d|20)$/.test(key)) {
                if (text) extras[key] = ['not_for_selling', 'enable_sr_no'].includes(key) ? text === '1' : text;
                continue;
            }
            const harmlessDefault = (key === 'referral_commission_type' && text === 'percentage') ||
                (key === 'referral_commission_amount' && Number(text) === 0) || key === 'expiry_period_type';
            if (!basic.has(key) && (text || original?.has(key)) && !harmlessDefault) {
                if (original && (original.get(key) || []).includes(String(value))) continue;
                throw new Error('This form contains additional fields that require an online save. Your entered values have been retained.');
            }
            values[key] = text;
        }
        if (values.type && values.type !== 'single') throw new Error('Variable and combo products must be created online.');
        if (locations.length !== 1) throw new Error('Select exactly one available location for offline creation.');
        const location = locations[0];
        if (!references.locations.some(row => String(row.id) === location)) throw new Error('This location is not available in the saved form.');
        if (!values.name) throw new Error('Product name is required.');
        if (!references.units.some(row => String(row.id) === values.unit_id)) throw new Error('Select an available base unit.');
        const tax = values.tax ? references.taxes.find(row => String(row.id) === values.tax) : null;
        if (values.tax && !tax) throw new Error('Download the selected tax definition before saving offline.');
        const factor = 1 + Number(tax?.amount || 0) / 100;
        if (extras.expiry_period) extras.expiry_period_type = values.expiry_period_type || 'months';
        function amount(value) {
            if (!value) return 0;
            let text = String(value);
            if (separators.thousand) text = text.split(separators.thousand).join('');
            if (separators.decimal && separators.decimal !== '.') text = text.replace(separators.decimal, '.');
            const number = Number(text);
            if (!Number.isFinite(number) || number < 0) throw new Error('Enter valid non-negative product amounts.');
            return number;
        }
        for (const key of ['referral_commission_amount', 'expiry_period', 'preparation_time_in_minutes']) {
            if (extras[key] !== undefined) extras[key] = amount(extras[key]);
        }
        return { location, skippedImages, payload: {
            name: values.name, sku: values.sku || null, unit_id: values.unit_id,
            barcode: values.barcode || null, sub_category_id: values.sub_category_id || null,
            brand_id: values.brand_id || null, category_id: values.category_id || null, tax_id: values.tax || null,
            tax_type: values.tax_type || 'inclusive', barcode_type: values.barcode_type || 'C128',
            selling_price: Math.round((values.single_dsp_inc_tax ? amount(values.single_dsp_inc_tax) : amount(values.single_dsp) * factor) * 10000) / 10000,
            purchase_price: Math.round((values.single_dpp_inc_tax ? amount(values.single_dpp_inc_tax) : amount(values.single_dpp) * factor) * 10000) / 10000,
            enable_stock: values.enable_stock === '1', alert_quantity: amount(values.alert_quantity), description: values.product_description || null,
            ...(Object.keys(extras).length ? { extras } : {})
        } };
    }
    function editPayload(entries, originalEntries, references, separators, productId, version, type) {
        if (type !== 'single') throw new Error('Variable and combo products must be edited online.');
        if (!/^\d+$/.test(String(productId)) || !/^[a-f0-9]{64}$/.test(version || '')) throw new Error('Open this Edit Product page online once before editing offline.');
        const original = new URLSearchParams(originalEntries);
        const current = [...entries];
        const locations = current.filter(([key]) => key === 'product_locations[]').map(([, value]) => String(value));
        const before = original.getAll('product_locations[]');
        if (!locations.length || JSON.stringify([...locations].sort()) !== JSON.stringify([...before].sort())) {
            throw new Error('Changing product locations requires an online save. Other edits can be saved offline.');
        }
        const normalized = current.filter(([key]) => !['product_locations[]', '_method', 'single_variation_id'].includes(key));
        normalized.push(['product_locations[]', locations[0]], ['type', type]);
        const baseline = new Map();
        for (const [key, value] of original) { if (!baseline.has(key)) baseline.set(key, []); baseline.get(key).push(value); }
        // Unknown fields can remain untouched, but changing or removing them needs their online workflow.
        for (const key of new Set([...original.keys(), ...current.map(([name]) => name)])) {
            if (/^(?:product_racks|woocommerce|module)/.test(key) &&
                JSON.stringify(original.getAll(key)) !== JSON.stringify(current.filter(([name]) => name === key).map(([, value]) => String(value)))) {
                throw new Error('Changes to racks or module-specific fields require an online save.');
            }
        }
        const result = quickPayload(normalized, references, separators, baseline);
        if (!result.payload.sku) throw new Error('Product SKU is required when editing offline.');
        result.payload.product_id = Number(productId);
        result.payload.version = version;
        result.payload.extras ||= {};
        for (const [key, value] of current) {
            if (['secondary_unit_id', 'warranty_id', 'weight', 'preparation_time_in_minutes', 'expiry_period'].includes(key) || /^product_custom_field(?:[1-9]|1\d|20)$/.test(key)) {
                if (!String(value).trim()) result.payload.extras[key] = null;
            }
        }
        return result;
    }
    function parameters(settings, base) {
        const url = new URL(settings.url, base);
        const params = new URLSearchParams(url.search);
        const extra = new URLSearchParams(typeof settings.data === 'string' ? settings.data : settings.data || {});
        for (const [key, value] of extra) params.set(key, value);
        return params;
    }
    function text(value) {
        const entities = { '&nbsp;': ' ', '&amp;': '&', '&lt;': '<', '&gt;': '>', '&quot;': '"', '&#039;': "'" };
        return String(value ?? '').replace(/<[^>]*>/g, ' ').replace(/&(?:nbsp|amp|lt|gt|quot|#039);/g, match => entities[match]).trim();
    }
    function table(entries, params) {
        const all = entries.filter(entry => ['repair_model_id', 'woocommerce_enabled'].every(key =>
            !params.get(key) || entry.context?.[key] === params.get(key))).map(entry => entry.row || entry);
        const term = (params.get('search[value]') || '').toLocaleLowerCase();
        let rows = all.filter(row => {
            const meta = row.offline_meta || {};
            for (const key of ['location_id', 'category_id', 'brand_id', 'unit_id', 'tax_id', 'type']) {
                const filter = params.get(key);
                if (filter && String(meta[key] ?? '') !== filter) return false;
            }
            if (params.get('active_state') === 'active' && meta.inactive) return false;
            if (params.get('active_state') === 'inactive' && !meta.inactive) return false;
            if (params.get('not_for_selling') === 'true' && !meta.not_for_selling) return false;
            if (term && ![row.product, row.sku, row.brand, row.category, ...(meta.barcodes || [])]
                .some(value => text(value).toLocaleLowerCase().includes(term))) return false;
            return true;
        });
        const order = params.get('order[0][column]');
        const column = order === null ? 'product' : params.get('columns[' + order + '][data]') || 'product';
        const direction = params.get('order[0][dir]') === 'desc' ? -1 : 1;
        rows.sort((a, b) => text(a[column]).localeCompare(text(b[column]), undefined, { numeric: true, sensitivity: 'base' }) * direction);
        const count = rows.length;
        const start = Math.max(0, Number(params.get('start')) || 0);
        const length = Number(params.get('length') ?? 25);
        rows = length === -1 ? rows.slice(start) : rows.slice(start, start + Math.max(0, length));
        return { draw: Number(params.get('draw')) || 0, recordsTotal: all.length, recordsFiltered: count, data: rows };
    }
    root.offlineProductsData = { quickPayload, editPayload, parameters, table };
})(globalThis);

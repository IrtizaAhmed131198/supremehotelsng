/* Shared by the worker and browser; record values never become executable HTML. */
(function (root) {
    'use strict';
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
    const attr = (tag, name) => tag.match(new RegExp('\\b' + name + '\\s*=\\s*["\']([^"\']*)["\']', 'i'))?.[1];
    const set = (tag, name, value) => {
        const pattern = new RegExp('\\s' + name + '(?:\\s*=\\s*(?:"[^"]*"|\'[^\']*\'|[^\\s>]+))?', 'gi');
        tag = tag.replace(pattern, ''); return tag.replace(/\s*\/?>$/, end => ' ' + name + '="' + escape(value) + '"' + end);
    };
    function options(html, maps) {
        return html.replace(/<select\b[^>]*>[\s\S]*?<\/select>/gi, select => {
            const map = maps[attr(select, 'name')]; if (!map) return select;
            const selected = [...select.matchAll(/<option\b[^>]*>/gi)].filter(item => /\sselected(?:\s|=|>)/i.test(item[0])).map(item => attr(item[0], 'value'));
            const placeholder = select.match(/<option\b[^>]*value=["']["'][^>]*>[\s\S]*?<\/option>/i)?.[0] || '';
            const body = Object.entries(map).map(([id, label]) => '<option value="' + escape(id) + '"' + (selected.includes(id) ? ' selected="selected"' : '') + '>' + escape(label) + '</option>').join('');
            return select.replace(/(>)[\s\S]*(<\/select>)$/i, (match, open, close) => open + placeholder + body + close);
        });
    }
    function fill(html, values, ids = {}) {
        const value = name => {
            const parts = name.replace(/\[\]$/, '').match(/[^\[\]]+/g) || [];
            let current = values;
            for (const part of parts) {
                if (['__proto__', 'constructor', 'prototype'].includes(part) || current == null || !Object.hasOwn(Object(current), part)) return undefined;
                current = current[part];
            }
            return parts.length ? current : undefined;
        };
        html = html.replace(/<select\b[^>]*>[\s\S]*?<\/select>/gi, select => {
            const name = attr(select, 'name'), selected = value(name || ''); if (selected === undefined) return select;
            const list = (Array.isArray(selected) ? selected : [selected ?? '']).map(String);
            return select.replace(/<option\b[^>]*>/gi, option => { const choice = attr(option, 'value') || ''; option = option.replace(/\sselected(?:=["'][^"']*["'])?/gi, ''); return list.includes(choice) ? set(option, 'selected', 'selected') : option; });
        });
        html = html.replace(/<textarea\b([^>]*)>[\s\S]*?<\/textarea>/gi, (tag, attributes) => { const data = value(attr('<textarea ' + attributes + '>', 'name') || ''); return data === undefined ? tag : '<textarea' + attributes + '>' + escape(data) + '</textarea>'; });
        html = html.replace(/<input\b[^>]*>/gi, tag => {
            const name = attr(tag, 'name'), id = attr(tag, 'id'), type = attr(tag, 'type') || 'text';
            if (id && Object.hasOwn(ids, id)) return set(tag, 'value', ids[id]);
            if (type === 'password') return set(tag, 'value', '');
            const data = value(name || ''); if (data === undefined || type === 'file') return tag;
            if (['checkbox', 'radio'].includes(type)) {
                tag = tag.replace(/\schecked(?:=["'][^"']*["'])?/gi, '');
                const checked = Array.isArray(data) ? data.map(String).includes(attr(tag, 'value')) : type === 'radio' ? String(data) === attr(tag, 'value') : [true, 1, '1', 'active'].includes(data);
                return checked ? set(tag, 'checked', 'checked') : tag;
            }
            return set(tag, 'value', data ?? '');
        });
        return html;
    }
    function edit(html, module, record, settings = {}) {
        if (!Number.isInteger(Number(record.id)) || Number(record.id) < 1 || !/^[a-f0-9]{64}$/.test(record.version || '')) throw new Error('This record is not ready for offline editing.');
        const values = { ...record.form }; const id = Number(record.id);
        const money = value => String(value ?? '').replace('.', settings.decimal || '.');
        if (module === 'products') {
            if (values.type !== 'single' || values.variations?.length !== 1) throw new Error('This product requires the online variation editor.');
            const v = values.variations[0];
            if (settings.options) {
                const maps = { ...settings.options };
                maps.sub_category_id = Object.fromEntries(Object.entries(maps.sub_category_id || {}).filter(([id]) => String(maps._categoryParents?.[id]) === String(values.category_id)));
                maps['sub_unit_ids[]'] = Object.fromEntries(Object.entries(maps['sub_unit_ids[]'] || {}).filter(([id]) => String(maps._unitParents?.[id]) === String(values.unit_id) || String(id) === String(values.unit_id)));
                html = options(html, maps);
            }
            Object.assign(values, { single_variation_id: v.id, barcode: v.sub_sku, single_dpp: money(v.default_purchase_price), single_dpp_inc_tax: money(v.dpp_inc_tax),
                single_dsp: money(v.default_sell_price), single_dsp_inc_tax: money(v.sell_price_inc_tax), profit_percent: money(v.profit_percent), alert_quantity: money(values.alert_quantity) });
            html = fill(html, values, { product_id: id, offline_product_version: record.version });
        } else {
            values.is_active = values.status === 'active';
            if (values.role) html = html.replace(/<select\b[^>]*>[\s\S]*?<\/select>/gi, select => {
                if (attr(select, 'name') !== 'role' || [...select.matchAll(/<option\b[^>]*>/gi)].some(option => attr(option[0], 'value') === String(values.role))) return select;
                return select.replace(/<\/select>$/i, () => '<option value="' + escape(values.role) + '">' + escape(values.role_name || values.role) + '</option></select>');
            });
            if (typeof values.bank_details === 'string') { try { values.bank_details = JSON.parse(values.bank_details); } catch (_) { values.bank_details = {}; } }
            for (const name of ['dob', 'married_date']) if (/^\d{4}-\d{2}-\d{2}/.test(values[name] || '')) {
                const [year, month, day] = values[name].slice(0, 10).split('-'); values[name] = (settings.dateFormat || 'd/m/Y').replace(/[Ymd]/g, token => ({ Y: year, m: month, d: day })[token]);
            }
            html = options(html, { 'selected_contact_ids[]': values.contact_options || {} });
            html = fill(html, values, { offline_user_version: record.version });
            for (const [name, visible] of [['selected_contacts_div', values.selected_contacts], ['service_staff_pin_div', values.is_enable_service_staff_pin], ['user_auth_fields', values.allow_login]]) {
                html = html.replace(new RegExp('class=(["\'])([^"\']*\\b' + name + '\\b[^"\']*)\\1', 'g'), (match, quote, classes) => {
                    classes = classes.replace(/\bhide\b/g, '').trim(); return 'class=' + quote + classes + (Number(visible) ? '' : ' hide') + quote;
                });
            }
        }
        html = html.replace(/(<form\b[^>]*\baction=["'])[^"']*(["'])/i, (match, open, close) => open + escape(new URL(module + '/' + id, settings.base).href) + close);
        html = html.replace(/\buser_id:\s*0\b/g, 'user_id: ' + id).replace(/data-product_id=["']0["']/g, 'data-product_id="' + id + '"');
        return html;
    }
    root.offlineWorkspaceRender = { fill, edit, escape, options };
})(globalThis);

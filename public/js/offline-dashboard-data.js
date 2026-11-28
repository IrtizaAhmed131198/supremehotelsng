/* Exact saved server totals for dashboard date/location filters. */
(function (root) {
    'use strict';
    const key = (location, start, end) => JSON.stringify([String(location || ''), start, end]);
    function metrics(data) {
        if (!data || ['total_sell', 'total_purchase', 'invoice_due', 'total_expense', 'net'].some(name => !Object.prototype.hasOwnProperty.call(data, name))) {
            throw new Error('The downloaded totals are incomplete.');
        }
        const amount = name => {
            const value = Number(data[name] ?? 0);
            if (!Number.isFinite(value)) throw new Error('The downloaded totals are invalid.');
            return value;
        };
        return {
            total_purchase: amount('total_purchase'), purchase_due: amount('purchase_due'),
            total_sell: amount('total_sell'), invoice_due: amount('invoice_due'), total_expense: amount('total_expense'),
            total_purchase_return: amount('total_purchase_return') - amount('total_purchase_return_paid'),
            total_sell_return: amount('total_sell_return') - amount('total_sell_return_paid'),
            total_sr: amount('total_sell_return'), total_srp: amount('total_sell_return_paid'),
            total_pr: amount('total_purchase_return'), total_prp: amount('total_purchase_return_paid'), net: amount('net')
        };
    }
    root.offlineDashboardData = { key, metrics };
})(globalThis);

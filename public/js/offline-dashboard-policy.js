(function (root) {
    'use strict';
    root.offlineDashboardPolicy = {
        accountingRoute(value,base){const url=new URL(value,base),app=new URL(base);if(url.origin!==app.origin)return null;const path=url.pathname.slice(app.pathname.length).replace(/\/$/,'');return path==='accounting/dashboard'?{kind:'dashboard'}:null;},
        reportRoute(value,base){const url=new URL(value,base),app=new URL(base);if(url.origin!==app.origin)return null;const path=url.pathname.slice(app.pathname.length).replace(/\/$/,'');const allowed=['profit-loss','purchase-sell','tax-report','customer-supplier','customer-group','stock-report','stock-expiry','stock-adjustment-report','trending-products','items-report','product-purchase-report','product-sell-report','purchase-payment-report','sell-payment-report','expense-report','register-report','sales-representative-report','staff-referral-bonus','activity-log'];return path.startsWith('reports/')&&allowed.includes(path.slice(8))?{kind:path.slice(8)}:null;},
        accountRoute(value,base){const url=new URL(value,base),app=new URL(base);if(url.origin!==app.origin)return null;const path=url.pathname.slice(app.pathname.length).replace(/\/$/,'');if(path==='account/account')return{kind:'list'};if(['balance-sheet','trial-balance','cash-flow','payment-account-report'].includes(path.slice(8)))return{kind:path.slice(8)};if(path==='account/create')return{kind:'create'};const m=path.match(/^account\/(\d+)(\/edit)?$/);return m?{kind:m[2]?'edit':'book',id:m[1]}:null;},
        expensePaymentRoute(value,base){
            const url=new URL(value,base),app=new URL(base);if(url.origin!==app.origin||!url.pathname.startsWith(app.pathname))return null;
            const match=url.pathname.slice(app.pathname.length).replace(/\/$/,'').match(/^payments\/(add_payment\/)?(\d+|local-[a-f0-9-]+)$/);return match?{kind:match[1]?'addPayment':'payments',id:match[2]}:null;
        },
        expenseRoute(value, base) {
            const url=new URL(value,base),app=new URL(base);if(url.origin!==app.origin||!url.pathname.startsWith(app.pathname))return null;
            const path=url.pathname.slice(app.pathname.length).replace(/\/$/,'');if(path==='expenses')return{kind:'list'};if(path==='expenses/create')return{kind:'create'};
            const match=path.match(/^expenses\/(\d+|local-[a-f0-9-]+)(\/edit)?$/);return match?{kind:match[2]?'edit':'view',id:match[1]}:null;
        },
        adjustmentRoute(value, base) {
            const url=new URL(value,base),app=new URL(base);if(url.origin!==app.origin||!url.pathname.startsWith(app.pathname))return null;
            const path=url.pathname.slice(app.pathname.length).replace(/\/$/,'');
            if(path==='stock-adjustments')return{kind:'list'};if(path==='stock-adjustments/create')return{kind:'create'};
            const match=path.match(/^stock-adjustments\/(\d+|local-[a-f0-9-]+)$/);return match?{kind:'view',id:match[1]}:null;
        },
        transferRoute(value, base) {
            const url = new URL(value, base), app = new URL(base);
            if (url.origin !== app.origin || !url.pathname.startsWith(app.pathname)) return null;
            const path = url.pathname.slice(app.pathname.length).replace(/\/$/, '');
            if (path === 'stock-transfers') return { kind: 'list' };
            if (path === 'stock-transfers/create') return { kind: 'create' };
            const match = path.match(/^stock-transfers\/(\d+|local-[a-f0-9-]+)$/);
            return match ? { kind: 'view', id: match[1] } : null;
        },
        purchaseRoute(value, base) {
            const url = new URL(value, base), app = new URL(base);
            if (url.origin !== app.origin || !url.pathname.startsWith(app.pathname)) return null;
            const match = url.pathname.slice(app.pathname.length).replace(/\/$/, '').match(/^(purchases|purchase-order|purchase-requisition)(\/create)?$/);
            return match ? { module: match[1], kind: match[2] ? 'create' : 'list' } : null;
        },
        posRoute(value, base) {
            const url = new URL(value, base), app = new URL(base); if (url.origin !== app.origin || !url.pathname.startsWith(app.pathname)) return null;
            const path = url.pathname.slice(app.pathname.length).replace(/\/$/, '');
            if (path === 'pos') return { kind: 'list' }; if (path === 'pos/create') return { kind: 'create' };
            const returned = path.match(/^sell-return\/add\/(\d+)$/); if (returned) return { kind: 'return', id: returned[1] };
            const match = path.match(/^pos\/((?:\d+|local-[a-f0-9-]+))(\/edit)?$/); return match ? { kind: match[2] ? 'edit' : 'record', id: match[1] } : null;
        },
        inventoryRoute(value, base) {
            const url = new URL(value, base), app = new URL(base); if (url.origin !== app.origin || !url.pathname.startsWith(app.pathname)) return null;
            const path = url.pathname.slice(app.pathname.length).replace(/\/$/, '');
            if (path === 'inventory-requests') return { kind: 'list' }; if (path === 'inventory-requests/create') return { kind: 'create' };
            const match = path.match(/^inventory-requests\/((?:\d+|local-[a-f0-9-]+))(\/edit)?$/); return match ? { kind: match[2] ? 'edit' : 'detail', id: match[1] } : null;
        },
        salesOrderRoute(value, base) {
            const url = new URL(value, base), app = new URL(base); if (url.origin !== app.origin || !url.pathname.startsWith(app.pathname)) return null;
            const path = url.pathname.slice(app.pathname.length).replace(/\/$/, '');
            if (path === 'sales-order') return { kind: 'list' };
            if (path === 'sells/create' && url.searchParams.get('sale_type') === 'sales_order') return { kind: 'create' };
            const match = path.match(/^sells\/(\d+|local-[a-f0-9-]+)(\/edit)?$/);
            return match ? { kind: match[2] ? 'edit' : 'detail', id: match[1] } : null;
        },
        draftRoute(value, base) {
            const url = new URL(value, base), app = new URL(base);
            return url.origin === app.origin && url.pathname === new URL('sells/create', base).pathname && url.searchParams.get('status') === 'draft' && !url.searchParams.get('sale_type');
        },
        quotationRoute(value, base) {
            const url = new URL(value, base), app = new URL(base);
            return url.origin === app.origin && url.pathname === new URL('sells/create', base).pathname && url.searchParams.get('status') === 'quotation' && !url.searchParams.get('sale_type');
        },
        quotationListRoute(value, base) {
            const url = new URL(value, base), app = new URL(base);
            return url.origin === app.origin && url.pathname.replace(/\/$/, '') === new URL('sells/quotations', base).pathname;
        },
        draftListRoute(value, base) {
            const url = new URL(value, base), app = new URL(base);
            return url.origin === app.origin && url.pathname.replace(/\/$/, '') === new URL('sells/drafts', base).pathname;
        },
        businessLocationRoute(value,base){const url=new URL(value,base),app=new URL(base);if(url.origin!==app.origin)return null;const path=url.pathname.slice(app.pathname.length).replace(/\/$/,'');if(path==='business-location')return{kind:'list'};if(path==='business-location/create')return{kind:'create'};const m=path.match(/^business-location\/(\d+)\/edit$/);return m?{kind:'edit',id:m[1]}:null;},
        invoiceSchemeRoute(value,base){const url=new URL(value,base),app=new URL(base);if(url.origin!==app.origin)return null;const path=url.pathname.slice(app.pathname.length).replace(/\/$/,'');if(path==='invoice-schemes')return{kind:'list'};if(path==='invoice-schemes/create')return{kind:'create'};const m=path.match(/^invoice-schemes\/(\d+)\/edit$/);return m?{kind:'edit',id:m[1]}:null;},
        businessSettingsRoute(value,base){const url=new URL(value,base),app=new URL(base);if(url.origin!==app.origin)return null;return url.pathname.slice(app.pathname.length).replace(/\/$/,'')==='business/settings'?{kind:'settings'}:null;},
        leaveRoute(value,base){const url=new URL(value,base),app=new URL(base);if(url.origin!==app.origin)return null;const path=url.pathname.slice(app.pathname.length).replace(/\/$/,'');if(path==='hrm/leave')return{kind:'list'};if(path==='hrm/leave/create')return{kind:'create'};const m=path.match(/^hrm\/leave\/(\d+)(\/edit)?$/);return m?{kind:m[2]?'edit':'view',id:m[1]}:null;},
        hrmResourceRoute(value,base){const url=new URL(value,base),app=new URL(base);if(url.origin!==app.origin)return null;const path=url.pathname.slice(app.pathname.length).replace(/\/$/,'');const allowed=['dashboard','settings','attendance','payroll','holiday','shift','sales-target'];return path.startsWith('hrm/')&&allowed.includes(path.slice(4))?{key:'hrm/'+path.slice(4)}:null;},
        essentialsRoute(value,base){const url=new URL(value,base),app=new URL(base);if(url.origin!==app.origin)return null;const path=url.pathname.slice(app.pathname.length).replace(/\/$/,'');const allowed=['dashboard','document','todo','reminder','messages','allowance-deduction','knowledge-base'];return path.startsWith('essentials/')&&allowed.includes(path.slice(10))?{key:'essentials/'+path.slice(10)}:null;},
        bookingRoute(value,base){const url=new URL(value,base),app=new URL(base);if(url.origin!==app.origin)return null;let path=url.pathname.slice(app.pathname.length).replace(/\/$/,'');if(path.startsWith('hms/'))path=path.slice(4);if(path==='bookings')return{kind:'list'};if(path==='bookings/create')return{kind:'create'};const m=path.match(/^bookings\/(\d+)(\/edit)?$/);return m?{kind:m[2]?'edit':'view',id:m[1]}:null;},
        hmsRoute(value,base){const url=new URL(value,base),app=new URL(base);if(url.origin!==app.origin)return null;const path=url.pathname.slice(app.pathname.length).replace(/\/$/,'');const allowed=['dashboard','floors','rooms','room_status','room/pricing'];return path.startsWith('hms/')&&allowed.includes(path.slice(4))?{key:'hms/'+path.slice(4)}:null;},
        resourceRoute(value,base){const url=new URL(value,base),app=new URL(base);if(url.origin!==app.origin)return null;const path=url.pathname.slice(app.pathname.length).replace(/\/$/,'');for(const r of ['barcodes','printers','tax-rates']){if(path===r)return{resource:r,kind:'list'};if(path===r+'/create')return{resource:r,kind:'create'};const m=path.match(new RegExp('^'+r+'/(\\d+)/edit$'));if(m)return{resource:r,kind:'edit',id:m[1]};}return null;},
        moduleRoute(value, base) {
            if(this.expensePaymentRoute(value,base))return true;
            if (this.draftRoute(value, base) || this.quotationRoute(value, base) || this.quotationListRoute(value, base) || this.draftListRoute(value, base)) return true;
            return ['accountRoute', 'expenseRoute', 'adjustmentRoute', 'transferRoute', 'purchaseRoute', 'discountRoute', 'salesOrderRoute', 'posRoute', 'inventoryRoute', 'productRoute', 'userRoute', 'directoryRoute', 'variationRoute', 'priceGroupRoute', 'unitRoute', 'categoryRoute', 'departmentRoute', 'designationRoute', 'brandRoute', 'warrantyRoute', 'businessLocationRoute', 'invoiceSchemeRoute', 'resourceRoute', 'businessSettingsRoute', 'leaveRoute', 'hrmResourceRoute', 'essentialsRoute', 'bookingRoute', 'hmsRoute'].some(name => Boolean(this[name](value, base)));
        },
        directoryRoute(value, base) {
            const url = new URL(value, base), app = new URL(base);
            if (url.origin !== app.origin) return false;
            if (url.pathname.replace(/\/$/, '') === new URL('customer-group', base).pathname) return true;
            return url.pathname.replace(/\/$/, '') === new URL('contacts', base).pathname && ['supplier', 'customer'].includes(url.searchParams.get('type'));
        },
        warrantyRoute(value, base) {
            const url = new URL(value, base), app = new URL(base);
            return url.origin === app.origin && url.pathname.replace(/\/$/, '') === new URL('warranties', base).pathname;
        },
        brandRoute(value, base) {
            const url = new URL(value, base), app = new URL(base);
            return url.origin === app.origin && url.pathname.replace(/\/$/, '') === new URL('brands', base).pathname;
        },
        departmentRoute(value, base) {
            const url = new URL(value, base), app = new URL(base);
            if (url.origin !== app.origin || !url.pathname.startsWith(app.pathname) || url.searchParams.get('type') !== 'hrm_department') return null;
            const path = url.pathname.slice(app.pathname.length).replace(/\/$/, '');
            if (path === 'taxonomies') return { kind: 'list' };
            if (path === 'taxonomies/create') return { kind: 'create' };
            const match = path.match(/^taxonomies\/(\d+|local-[a-f0-9-]+)\/edit$/);
            return match ? { kind: 'edit', id: match[1] } : null;
        },
        designationRoute(value, base) {
            const url = new URL(value, base), app = new URL(base);
            if (url.origin !== app.origin || !url.pathname.startsWith(app.pathname) || url.searchParams.get('type') !== 'hrm_designation') return null;
            const path = url.pathname.slice(app.pathname.length).replace(/\/$/, '');
            if (path === 'taxonomies') return { kind: 'list' };
            if (path === 'taxonomies/create') return { kind: 'create' };
            const match = path.match(/^taxonomies\/(\d+|local-[a-f0-9-]+)\/edit$/);
            return match ? { kind: 'edit', id: match[1] } : null;
        },
        hrmSalesTargetRoute(value, base) {
            const url = new URL(value, base);
            return url.origin === new URL(base).origin && url.pathname.replace(/\/$/, '') === new URL('hrm/sales-target', base).pathname;
        },
        categoryRoute(value, base) {
            const url = new URL(value, base), app = new URL(base);
            const type = url.searchParams.get('type') || url.searchParams.get('category_type') || 'product';
            return url.origin === app.origin && url.pathname.replace(/\/$/, '') === new URL('taxonomies', base).pathname && type === 'product';
        },
        unitRoute(value, base) {
            const url = new URL(value, base), app = new URL(base);
            return url.origin === app.origin && url.pathname.replace(/\/$/, '') === new URL('units', base).pathname;
        },
        discountRoute(value, base) {
            const url = new URL(value, base), app = new URL(base);
            return url.origin === app.origin && url.pathname.replace(/\/$/, '') === new URL('discount', base).pathname;
        },
        priceGroupRoute(value, base) {
            const url = new URL(value, base), app = new URL(base);
            return url.origin === app.origin && url.pathname.replace(/\/$/, '') === new URL('selling-price-group', base).pathname;
        },
        variationRoute(value, base) {
            const url = new URL(value, base), app = new URL(base);
            return url.origin === app.origin && url.pathname.replace(/\/$/, '') === new URL('variation-templates', base).pathname;
        },
        userRoute(value, base) {
            const url = new URL(value, base), app = new URL(base);
            if (url.origin !== app.origin || !url.pathname.startsWith(app.pathname)) return null;
            const path = url.pathname.slice(app.pathname.length).replace(/\/$/, '');
            if (path === 'users') return { kind: 'list' };
            if (path === 'users/create') return { kind: 'create' };
            const match = path.match(/^users\/(\d+)(\/edit)?$/);
            return match ? { kind: match[2] ? 'edit' : 'detail', id: match[1] } : null;
        },
        productRoute(value, base) {
            const url = new URL(value, base);
            const app = new URL(base);
            if (url.origin !== app.origin || !url.pathname.startsWith(app.pathname)) return null;
            const path = url.pathname.slice(app.pathname.length).replace(/\/$/, '');
            if (path === 'products') return { kind: 'list' };
            if (path === 'products/create') return { kind: 'create' };
            const history = path.match(/^products\/stock-history\/(\d+)$/);
            if (history) return { kind: 'stock-history', id: history[1] };
            const edit = path.match(/^products\/(\d+)\/edit$/);
            if (edit) return { kind: 'edit', id: edit[1] };
            const match = path.match(/^products\/(?:view\/)?(\d+)$/);
            return match ? { kind: 'detail', id: match[1] } : null;
        },
        isHome(value, base) {
            const url = new URL(value, base);
            const home = new URL('home', base);
            return url.origin === home.origin && url.pathname.replace(/\/$/, '') === home.pathname;
        },
        isAsset(value, base) {
            const url = new URL(value, base);
            const app = new URL(base);
            if (url.protocol !== 'http:' && url.protocol !== 'https:') return false;
            if (url.origin !== app.origin) {
                return (url.hostname === 'fonts.googleapis.com' && /^\/css/.test(url.pathname)) ||
                    (['fonts.gstatic.com', 'cdnjs.cloudflare.com', 'cdn.jsdelivr.net'].includes(url.hostname) && /\.(css|woff2?|ttf|otf)$/i.test(url.pathname));
            }
            if (!url.pathname.startsWith(app.pathname)) return false;
            const path = url.pathname.slice(app.pathname.length);
            return /^(js|css|fonts|img|images|AdminLTE|plugins|modules|uploads\/(?:business_logos|img|category_icons))\//.test(path) &&
                /\.(js|css|woff2?|ttf|eot|otf|png|jpe?g|gif|svg|webp|ico)$/i.test(path);
        }
    };
})(globalThis);

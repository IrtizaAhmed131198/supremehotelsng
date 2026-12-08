<link rel="stylesheet" href="{{ asset('css/offline.css') }}">
@php
    $offlineConfig = [
        'userId' => auth()->id() ? (string) auth()->id() : null,
        'businessId' => auth()->user() ? (string) auth()->user()->business_id : null,
        'anonymous' => !auth()->check(),
        'sessionUrl' => route('offline.session'),
        'offlineUrl' => asset('offline.html'),
        'logoutUrl' => url('logout'),
        'baseUrl' => rtrim(url('/'), '/') . '/',
        'dashboardAllLocations' => auth()->check() && auth()->user()->can('access_all_locations'),
    ];
@endphp
<script>
    window.OfflineConfig = @json($offlineConfig);
</script>
<script src="{{ asset('js/offline-store.js') }}"></script>
<script src="{{ asset('js/sync-manager.js') }}"></script>
<script src="{{ asset('js/offline-handler.js') }}"></script>
<script src="{{ asset('js/offline-catalogue.js') }}"></script>
<script src="{{ asset('js/offline-products-data.js') }}"></script>
<script src="{{ asset('js/offline-dashboard-policy.js') }}"></script>
<script src="{{ asset('js/offline-dashboard.js') }}"></script>
<script src="{{ asset('js/offline-dashboard-data.js') }}"></script>
<script src="{{ asset('js/offline-dashboard-filters.js') }}"></script>
<script src="{{ asset('js/offline-products.js') }}"></script>
<script src="{{ asset('js/offline-users.js') }}"></script>
<script src="{{ asset('js/offline-variations.js') }}"></script>
<script src="{{ asset('js/offline-price-groups.js') }}"></script>
<script src="{{ asset('js/offline-units.js') }}"></script>
<script src="{{ asset('js/offline-categories.js') }}"></script>
<script src="{{ asset('js/offline-departments.js') }}"></script>
<script src="{{ asset('js/offline-designations.js') }}"></script>
<script src="{{ asset('js/offline-hrm-sales-targets.js') }}"></script>
<script src="{{ asset('js/offline-brands.js') }}"></script>
<script src="{{ asset('js/offline-warranties.js') }}"></script>
<script src="{{ asset('js/offline-directory.js') }}"></script>
<script src="{{ asset('js/offline-workspace-render.js') }}"></script>
<script src="{{ asset('js/offline-workspace.js') }}"></script>
<script src="{{ asset('js/offline-inventory-data.js') }}"></script>
<script src="{{ asset('js/offline-inventory.js') }}"></script>
<script src="{{ asset('js/offline-pos-data.js') }}"></script>
<script src="{{ asset('js/offline-pos.js') }}"></script>
<script src="{{ asset('js/offline-pos-actions.js') }}"></script>
<script src="{{ asset('js/offline-sales-orders-data.js') }}"></script>
<script src="{{ asset('js/offline-sales-orders.js') }}"></script>
<script src="{{ asset('js/offline-quotations-data.js') }}"></script>
<script src="{{ asset('js/offline-drafts.js') }}"></script>
<script src="{{ asset('js/offline-discounts.js') }}"></script>

<script src="{{ asset('js/offline-purchases.js') }}"></script>

<script src="{{ asset('js/offline-stock-transfers-data.js') }}"></script>
<script src="{{ asset('js/offline-stock-transfers.js') }}"></script>

<script src="{{ asset('js/offline-stock-adjustments-data.js') }}"></script>
<script src="{{ asset('js/offline-stock-adjustments.js') }}"></script>

<script src="{{ asset('js/offline-expenses-data.js') }}"></script>
<script src="{{ asset('js/offline-expenses.js') }}"></script>
<script src="{{ asset('js/offline-accounts-data.js') }}"></script>
<script src="{{ asset('js/offline-accounts.js') }}"></script>
<script src="{{ asset('js/offline-accounts-list.js') }}"></script>
<script src="{{ asset('js/offline-account-types.js') }}"></script>
<script src="{{ asset('js/offline-balance-sheet.js') }}"></script>
<script src="{{ asset('js/offline-account-reports.js') }}"></script>
<script src="{{ asset('js/offline-profit-loss.js') }}"></script>

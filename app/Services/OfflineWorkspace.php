<?php

namespace App\Services;
use App\Services\OfflineAccounts;

use App\Http\Controllers\{BrandController, ContactController, CustomerGroupController, ManageUserController, ProductController, SellingPriceGroupController, TaxonomyController, UnitController, VariationTemplateController, WarrantyController};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Facade, URL};

class OfflineWorkspace
{
    const VERSION = 78;

    public static function productForm(\App\Product $product): array
    {
        $product->loadMissing(['variations', 'product_locations']);
        return array_merge($product->getAttributes(), ['sub_unit_ids' => $product->sub_unit_ids ?? [], 'product_locations' => $product->product_locations->pluck('id')->all(),
            'variations' => $product->variations->map->getAttributes()->all()]);
    }
    public static function userForm(\App\User $person): array
    {
        $person->loadMissing(['roles', 'permissions', 'contactAccess']);
        // Explicit edit-form fields only: future authentication columns must not enter browser storage.
        $fields = explode(',', 'id,business_id,status,surname,first_name,last_name,email,username,allow_login,is_enable_service_staff_pin,selected_contacts,referral_code,cmmsn_percent,max_sales_discount_percent,dob,gender,marital_status,blood_group,contact_number,alt_number,family_number,fb_link,twitter_link,social_media_1,social_media_2,custom_field_1,custom_field_2,custom_field_3,custom_field_4,guardian_name,id_proof_name,id_proof_number,permanent_address,current_address,bank_details');
        return $person->only($fields) +
            ['role' => $person->roles->first()?->id, 'location_permissions' => $person->permissions->pluck('name')->filter(fn ($p) => str_starts_with($p, 'location.'))->values()->all(),
            'access_all_locations' => $person->can('access_all_locations'), 'role_name' => str_replace('#'.$person->business_id, '', $person->roles->first()?->name ?? ''),
            'selected_contact_ids' => $person->contactAccess->pluck('id')->all(), 'contact_options' => $person->contactAccess->pluck('name', 'id')->all()];
    }

    public function modules($user): array
    {
        $out = [];
        $add = function ($allow, $path, $controller, $collection, $meta = 'offline_meta', $params = []) use (&$out) {
            if ($allow) $out[$path] = compact('path', 'controller', 'collection', 'meta', 'params');
        };
        foreach (['supplier', 'customer'] as $type) $add($user->can($type.'.view') || $user->can($type.'.view_own'), 'contacts?type='.$type, ContactController::class, 'party-records', 'offline_meta', ['type' => $type]);
        $add($user->can('customer.view'), 'customer-group', CustomerGroupController::class, 'customerGroup-records', 4);
        $add($user->can('unit.view') || $user->can('unit.create'), 'units', UnitController::class, 'unit-records');
        $add($user->can('brand.view') || $user->can('brand.create'), 'brands', BrandController::class, 'brand-records', 3);
        $add($user->can('category.view') || $user->can('category.create'), 'taxonomies?type=product', TaxonomyController::class, 'category-records', 'offline_meta', ['type' => 'product']);
        $add($user->can('product.create'), 'variation-templates', VariationTemplateController::class, 'variation-records', 3);
        $add($user->can('product.create'), 'selling-price-group', SellingPriceGroupController::class, 'price-group-records', 3);
        $add($user->can('product.view') || $user->can('product.create'), 'warranties', WarrantyController::class, 'warranty-records');
        $add($user->can('product.view') || $user->can('product.create'), 'products', ProductController::class, 'product-table');
        $add($user->can('user.view') || $user->can('user.create'), 'users', ManageUserController::class, 'user-table');
        $add($user->can('inventory_request.view'), 'inventory-requests', \App\Http\Controllers\InventoryRequestController::class, 'inventory-records');
        if ($user->can('inventory_request.create') || $user->can('inventory_request.approve')) $out['inventory-requests/products'] = ['path' => 'inventory-requests/products', 'controller' => null, 'collection' => 'inventory-products', 'meta' => 'offline_meta', 'params' => [], 'dataOnly' => true];
        if (OfflinePos::permissions($user)['view']) {
            $out['pos'] = ['path' => 'pos', 'controller' => \App\Http\Controllers\SellPosController::class, 'collection' => 'pos-records', 'meta' => 'offline_meta', 'params' => [], 'posData' => true];
            foreach (['products', 'customers'] as $kind) $out['pos/'.$kind] = ['path' => 'pos/'.$kind, 'controller' => null, 'collection' => 'pos-'.$kind, 'meta' => 'offline_meta', 'params' => [], 'dataOnly' => true, 'posData' => true];
        }
        $so = OfflineSalesOrders::permissions($user);
        if ($so['view'] || $so['create']) {
            $out['sales-order'] = ['path' => 'sales-order', 'controller' => \App\Http\Controllers\SalesOrderController::class, 'collection' => 'sales-order-records', 'meta' => 'offline_meta', 'params' => [], 'salesOrderData' => true];
            foreach (['products', 'customers'] as $kind) $out['sales-order/'.$kind] = ['path' => 'sales-order/'.$kind, 'controller' => null, 'collection' => $kind === 'customers' ? 'pos-customers' : 'sales-order-products', 'meta' => 'offline_meta', 'params' => [], 'dataOnly' => true, 'salesOrderData' => true];
        }
        if ($user->can('direct_sell.access') || (OfflineQuotations::permissions($user)['view'] && OfflineQuotations::permissions($user)['update'])) {
            foreach (['products', 'customers'] as $kind) $out['drafts/'.$kind] = ['path' => 'drafts/'.$kind, 'controller' => null, 'collection' => $kind === 'products' ? 'draft-products' : 'pos-customers', 'meta' => 'offline_meta', 'params' => [], 'dataOnly' => true, 'draftData' => true];
        }
        if (OfflineDrafts::permissions($user)['view']) $out['sells/drafts'] = ['path' => 'sells/drafts', 'controller' => \App\Http\Controllers\SellController::class, 'method' => 'getDrafts', 'collection' => 'draft-records', 'meta' => 'offline_meta', 'params' => [], 'draftList' => true];
        if (OfflineQuotations::permissions($user)['view']) $out['sells/quotations'] = ['path' => 'sells/quotations', 'controller' => \App\Http\Controllers\SellController::class, 'method' => 'getQuotations', 'collection' => 'quotation-records', 'meta' => 'offline_meta', 'params' => [], 'quotationList' => true];
        if ($user->can('discount.access')) {
            $out['discount'] = ['path' => 'discount', 'controller' => \App\Http\Controllers\DiscountController::class, 'collection' => 'discount-records', 'meta' => 'offline_meta', 'params' => [], 'discountData' => true];
            $out['discount/products'] = ['path' => 'discount/products', 'controller' => null, 'collection' => 'discount-products', 'meta' => 'offline_meta', 'params' => [], 'dataOnly' => true, 'discountData' => true];
        }
        return $out + OfflinePurchases::modules($user) + OfflineStockTransfers::modules($user) + OfflineStockAdjustments::modules($user) + OfflineExpenses::modules($user) + OfflineAccounts::modules($user);
    }

    public function revision($user): string
    {
        $permissions = $user->getAllPermissions()->pluck('name')->sort()->values()->all();
        $locations = \App\BusinessLocation::where('business_id', $user->business_id)->selectRaw('COUNT(*) AS count, MAX(updated_at) AS latest')->first()->getAttributes();
        $roles = \Spatie\Permission\Models\Role::where('business_id', $user->business_id)->selectRaw('COUNT(*) AS count, MAX(updated_at) AS latest')->first()->getAttributes();
        $register = OfflinePos::permissions($user)['view'] ? \App\CashRegister::where('business_id', $user->business_id)->where('user_id', $user->id)->where('status', 'open')->latest('id')->value('id') : null;
        return hash('sha256', json_encode([self::VERSION, $register, $user->business_id, $user->id, $user->updated_at, $permissions,
            $user->permitted_locations(), $locations, $roles, $user->business?->updated_at, request()->root(), session('user.language'), session('currency'), session('business.date_format'), session('business.common_settings'), session('business.custom_labels')], JSON_THROW_ON_ERROR));
    }

    /** Render existing controllers in-process: no loopback HTTP, no record-specific page requests. */
    public function read(Request $original, array $module, string $method = 'index', array $args = [], array $params = [], bool $ajax = false)
    {
        $request = Request::create($original->root().'/'.explode('?', $module['path'])[0], 'GET', $params + $module['params'], $original->cookies->all(), [], $original->server->all());
        $request->setLaravelSession($original->session()); $request->setUserResolver($original->getUserResolver());
        $request->attributes->set('offline_template', true);
        $request->headers->remove('Content-Type');
        $request->headers->remove('X-Requested-With');
        if ($ajax) $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        app()->instance('request', $request); Facade::clearResolvedInstance('request'); URL::setRequest($request);
        try {
            $result = app($module['controller'])->{$method}(...$args);
            return $ajax ? $result->getData(true) : $result->render();
        } finally { app()->instance('request', $original); Facade::clearResolvedInstance('request'); URL::setRequest($original); }
    }

    public function templates(Request $request, string $revision): array
    {
        $bundle = Cache::remember('offline-workspace:'.$revision, now()->addDays(7), function () use ($request, $revision) {
            $pages = []; $errors = []; $user = $request->user();
            foreach ($this->modules($user) as $module) {
                if (!empty($module['dataOnly'])) continue;
                try { $pages[$module['path']] = $this->sanitize($this->read($request, $module, $module['method'] ?? 'index')); }
                catch (\Throwable $e) { report($e); $errors[$module['path']] = 'This module template could not be prepared.'; }
            }
            foreach ([['products/create', ProductController::class, 'create', [], 'product.create'], ['products/quick_add', ProductController::class, 'quickAdd', [], 'product.create'], ['products/__record__/edit', ProductController::class, 'edit', [0], 'product.update'],
                ['users/create', ManageUserController::class, 'create', [], 'user.create'], ['users/__record__/edit', ManageUserController::class, 'edit', [0], 'user.update'],
                ['inventory-requests/create', \App\Http\Controllers\InventoryRequestController::class, 'create', [], 'inventory_request.create'],
                ['inventory-requests/__record__/edit', \App\Http\Controllers\InventoryRequestController::class, 'edit', [0], 'inventory_request.approve'],
                ['inventory-requests/__record__', \App\Http\Controllers\InventoryRequestController::class, 'show', [0], 'inventory_request.view'],
                ['pos/create', \App\Http\Controllers\SellPosController::class, 'create', [], 'sell.create']] as [$path, $controller, $method, $args, $permission]) {
                if (!$user->can($permission)) continue;
                try { $pages[$path] = $this->sanitize($this->read($request, ['path' => $path, 'params' => [], 'controller' => $controller], $method, $args)); }
                catch (\Throwable $e) { report($e); $errors[$path] = 'This form template could not be prepared.'; }
            }
            $purchases = []; $purchaseQuickRows = [];
            foreach (OfflinePurchases::MODULES as $path => [$controller]) if (OfflinePurchases::allowed($user, $path)) {
                try {
                    $pages[$path.'/create'] = $this->sanitize($this->read($request, ['path' => $path.'/create', 'controller' => $controller, 'params' => []], 'create'));
                    $purchases[$path] = true;
                } catch (\Throwable $e) { report($e); $errors[$path.'/create'] = 'Purchase form could not be prepared.'; }
            }
            $expenses = [];
            if (OfflineExpenses::permissions($user)['view']) {
                try {
                    $expenses = OfflineExpenses::templates($request);
                    if ($expenses['permissions']['create']) $pages['expenses/create'] = $this->sanitize($this->read($request, ['path'=>'expenses/create','controller'=>\App\Http\Controllers\ExpenseController::class,'params'=>[]], 'create'));
                } catch (\Throwable $e) { report($e); $errors['expenses'] = 'Expense forms could not be prepared.'; }
            }
            $accounts = [];
            if (OfflineAccounts::permissions($user)['view']) {
                try { $accounts = OfflineAccounts::templates($request); $accounts['types']=OfflineAccountTypes::state($user)->values()->all(); $accounts['typeCreate']=$this->sanitize($this->read($request,['path'=>'account-types/create','controller'=>\App\Http\Controllers\AccountTypeController::class,'params'=>[]],'create')); $accounts['typeEdit']=$this->sanitize($this->read($request,['path'=>'account-types/987654321/edit','controller'=>\App\Http\Controllers\AccountTypeController::class,'params'=>[]],'edit',[987654321])); $pages['account/account'] = $this->sanitize($this->read($request, ['path'=>'account/account','controller'=>\App\Http\Controllers\AccountController::class,'params'=>[]], 'index')); $pages['account/balance-sheet']=$this->sanitize($this->read($request,['path'=>'account/balance-sheet','controller'=>\App\Http\Controllers\AccountReportsController::class,'params'=>[]],'balanceSheet')); $pages['account/trial-balance']=$this->sanitize($this->read($request,['path'=>'account/trial-balance','controller'=>\App\Http\Controllers\AccountReportsController::class,'params'=>[]],'trialBalance')); $pages['account/payment-account-report']=$this->sanitize($this->read($request,['path'=>'account/payment-account-report','controller'=>\App\Http\Controllers\AccountReportsController::class,'params'=>[]],'paymentAccountReport')); $pages['account/cash-flow']=$this->sanitize($this->read($request,['path'=>'account/cash-flow','controller'=>\App\Http\Controllers\AccountController::class,'params'=>[]],'cashFlow')); }
                catch (\Throwable $e) { report($e); $errors['account/account'] = 'Account forms could not be prepared.'; }
            }
            if ($user->can('accounting.access_accounting_module')) {
                try {
                    $pages['accounting/dashboard'] = $this->sanitize($this->read($request, ['path'=>'accounting/dashboard','controller'=>\Modules\Accounting\Http\Controllers\AccountingController::class,'params'=>[]], 'dashboard'));
                } catch (\Throwable $e) { report($e); $errors['accounting/dashboard'] = 'Accounting dashboard could not be prepared.'; }
            }
            if ($user->can('profit_loss_report.view')) {
                try {
                    $pages['reports/profit-loss'] = $this->sanitize($this->read($request, ['path'=>'reports/profit-loss','controller'=>\App\Http\Controllers\ReportController::class,'params'=>[]], 'getProfitLoss'));
                } catch (\Throwable $e) { report($e); $errors['reports/profit-loss'] = 'Profit and loss report could not be prepared.'; }
            }
            $reportPages = [
                'reports/purchase-sell' => ['purchase_n_sell_report.view', 'getPurchaseSell'],
                'reports/tax-report' => ['tax_report.view', 'getTaxReport'],
                'reports/customer-supplier' => ['contacts_report.view', 'getCustomerSuppliers'],
                'reports/customer-group' => ['contacts_report.view', 'getCustomerGroup'],
                'reports/stock-expiry' => ['stock_report.view', 'getStockExpiryReport'],
                'reports/stock-adjustment-report' => ['stock_report.view', 'getStockAdjustmentReport'],
                'reports/trending-products' => ['trending_product_report.view', 'getTrendingProducts'],
                'reports/product-purchase-report' => ['purchase_n_sell_report.view', 'getproductPurchaseReport'],
                'reports/product-sell-report' => ['purchase_n_sell_report.view', 'getproductSellReport'],
                'reports/purchase-payment-report' => ['purchase_n_sell_report.view', 'purchasePaymentReport'],
                'reports/sell-payment-report' => ['purchase_n_sell_report.view', 'sellPaymentReport'],
                'reports/expense-report' => ['expense_report.view', 'getExpenseReport'],
                'reports/register-report' => ['register_report.view', 'getRegisterReport'],
                'reports/sales-representative-report' => ['sales_representative.view', 'getSalesRepresentativeReport'],
                'reports/staff-referral-bonus' => ['user.view', 'getStaffReferralBonusReport'],
                'reports/activity-log' => ['user.view', 'activityLog'],
                'reports/items-report' => ['product.view', 'itemsReport'],
            ];
            foreach ($reportPages as $reportPath => [$permission, $method]) {
                if ($user->can($permission)) {
                    try { $pages[$reportPath] = $this->sanitize($this->read($request, ['path'=>$reportPath,'controller'=>\App\Http\Controllers\ReportController::class,'params'=>[]], $method)); }
                    catch (\Throwable $e) { report($e); $errors[$reportPath] = 'Report could not be prepared.'; }
                }
            }
            if ($user->can('stock_report.view')) {
                try { $pages['reports/stock-report'] = $this->sanitize($this->read($request, ['path'=>'reports/stock-report','controller'=>\App\Http\Controllers\ReportController::class,'params'=>[]], 'getStockReport')); }
                catch (\Throwable $e) { report($e); $errors['reports/stock-report'] = 'Stock report could not be prepared.'; }
            }
            if ($user->can('business_location.view')) {
                try {
                    $pages['business-location'] = $this->sanitize($this->read($request, ['path'=>'business-location','controller'=>\App\Http\Controllers\BusinessLocationController::class,'params'=>[]], 'index'));
                    if ($user->can('business_location.create')) $pages['business-location/create'] = $this->sanitize($this->read($request, ['path'=>'business-location/create','controller'=>\App\Http\Controllers\BusinessLocationController::class,'params'=>[]], 'create'));
                } catch (\Throwable $e) { report($e); $errors['business-location'] = 'Business locations could not be prepared.'; }
            }
            if ($user->can('invoice_settings.access')) {
                try {
                    $pages['invoice-schemes'] = $this->sanitize($this->read($request, ['path'=>'invoice-schemes','controller'=>\App\Http\Controllers\InvoiceSchemeController::class,'params'=>[]], 'index'));
                    $pages['invoice-schemes/create'] = $this->sanitize($this->read($request, ['path'=>'invoice-schemes/create','controller'=>\App\Http\Controllers\InvoiceSchemeController::class,'params'=>[]], 'create'));
                } catch (\Throwable $e) { report($e); $errors['invoice-schemes'] = 'Invoice schemes could not be prepared.'; }
            }
            if ($user->can('business_settings.access')) {
                try { $pages['business/settings'] = $this->sanitize($this->read($request, ['path'=>'business/settings','controller'=>\App\Http\Controllers\BusinessController::class,'params'=>[]], 'getBusinessSettings')); }
                catch (\Throwable $e) { report($e); $errors['business/settings'] = 'Business settings could not be prepared.'; }
            }
            if ($user->can('essentials.crud_leave_type')) {
                try {
                    $controller = \Modules\Essentials\Http\Controllers\EssentialsLeaveTypeController::class;
                    $pages['hrm/leave-type'] = $this->sanitize($this->read($request, ['path'=>'hrm/leave-type','controller'=>$controller,'params'=>[]], 'index'));
                    $pages['hrm/leave-type/create'] = $this->sanitize($this->read($request, ['path'=>'hrm/leave-type/create','controller'=>$controller,'params'=>[]], 'create'));
                } catch (\Throwable $e) { report($e); $errors['hrm/leave-type'] = 'Leave types could not be prepared.'; }
            }
            if ($user->can('essentials.crud_all_leave') || $user->can('essentials.crud_own_leave')) {
                try {
                    $controller = \Modules\Essentials\Http\Controllers\EssentialsLeaveController::class;
                    $pages['hrm/leave'] = $this->sanitize($this->read($request, ['path'=>'hrm/leave','controller'=>$controller,'params'=>[]], 'index'));
                    $pages['hrm/leave/create'] = $this->sanitize($this->read($request, ['path'=>'hrm/leave/create','controller'=>$controller,'params'=>[]], 'create'));
                } catch (\Throwable $e) { report($e); $errors['hrm/leave'] = 'Leaves could not be prepared.'; }
            }
            if ($user->can('essentials.crud_all_leave') || $user->can('essentials.crud_own_leave')) {
                $hrmPages = [
                    'hrm/dashboard' => [\Modules\Essentials\Http\Controllers\DashboardController::class, 'hrmDashboard'],
                    'hrm/settings' => [\Modules\Essentials\Http\Controllers\EssentialsSettingsController::class, 'edit'],
                    'hrm/attendance' => [\Modules\Essentials\Http\Controllers\AttendanceController::class, 'index'],
                    'hrm/payroll' => [\Modules\Essentials\Http\Controllers\PayrollController::class, 'index'],
                    'hrm/holiday' => [\Modules\Essentials\Http\Controllers\EssentialsHolidayController::class, 'index'],
                    'hrm/shift' => [\Modules\Essentials\Http\Controllers\ShiftController::class, 'index'],
                    'hrm/sales-target' => [\Modules\Essentials\Http\Controllers\SalesTargetController::class, 'index'],
                ];
                foreach ($hrmPages as $path => [$controller, $method]) try { $pages[$path] = $this->sanitize($this->read($request, ['path'=>$path,'controller'=>$controller,'params'=>[]], $method)); } catch (\Throwable $e) { report($e); $errors[$path] = 'HRM page could not be prepared.'; }
            }
            if ($user->can('essentials.crud_all_leave') || $user->can('essentials.crud_own_leave')) {
                $essentialPages = [
                    'essentials/dashboard' => [\Modules\Essentials\Http\Controllers\DashboardController::class, 'essentialsDashboard'],
                    'essentials/document' => [\Modules\Essentials\Http\Controllers\DocumentController::class, 'index'],
                    'essentials/todo' => [\Modules\Essentials\Http\Controllers\ToDoController::class, 'index'],
                    'essentials/reminder' => [\Modules\Essentials\Http\Controllers\ReminderController::class, 'index'],
                    'essentials/messages' => [\Modules\Essentials\Http\Controllers\EssentialsMessageController::class, 'index'],
                    'essentials/allowance-deduction' => [\Modules\Essentials\Http\Controllers\EssentialsAllowanceAndDeductionController::class, 'index'],
                    'essentials/knowledge-base' => [\Modules\Essentials\Http\Controllers\KnowledgeBaseController::class, 'index'],
                ];
                foreach ($essentialPages as $path => [$controller, $method]) try { $pages[$path] = $this->sanitize($this->read($request, ['path'=>$path,'controller'=>$controller,'params'=>[]], $method)); } catch (\Throwable $e) { report($e); $errors[$path] = 'Essentials page could not be prepared.'; }
            }
            if ($user->can('hms.add_booking') || $user->can('superadmin')) {
                try {
                    $controller = \Modules\Hms\Http\Controllers\HmsBookingController::class;
                    $pages['bookings'] = $this->sanitize($this->read($request, ['path'=>'bookings','controller'=>$controller,'params'=>[]], 'index'));
                    $pages['bookings/create'] = $this->sanitize($this->read($request, ['path'=>'bookings/create','controller'=>$controller,'params'=>[]], 'create'));
                } catch (\Throwable $e) { report($e); $errors['bookings'] = 'Room reservations could not be prepared.'; }
            }
            if ($user->can('hms.add_booking') || $user->can('superadmin')) {
                $hmsPages = [
                    'hms/dashboard' => [\Modules\Hms\Http\Controllers\HmsController::class, 'index'],
                    'hms/floors' => [\Modules\Hms\Http\Controllers\HmsFloorController::class, 'index'],
                    'hms/rooms' => [\Modules\Hms\Http\Controllers\RoomController::class, 'index'],
                    'hms/room_status' => [\Modules\Hms\Http\Controllers\RoomController::class, 'room_status'],
                    'hms/room/pricing' => [\Modules\Hms\Http\Controllers\RoomController::class, 'pricing'],
                ];
                foreach ($hmsPages as $path => [$controller, $method]) try { $pages[$path] = $this->sanitize($this->read($request, ['path'=>$path,'controller'=>$controller,'params'=>[]], $method)); } catch (\Throwable $e) { report($e); $errors[$path] = 'HMS page could not be prepared.'; }
            }
            $simpleResources = [
                'barcodes' => [\App\Http\Controllers\BarcodeController::class, 'barcode.view'],
                'printers' => [\App\Http\Controllers\PrinterController::class, 'printer.view'],
                'tax-rates' => [\App\Http\Controllers\TaxRateController::class, 'tax_rate.view'],
            ];
            foreach ($simpleResources as $resource => [$controller, $permission]) if ($user->can($permission)) {
                try {
                    $pages[$resource] = $this->sanitize($this->read($request, ['path'=>$resource,'controller'=>$controller,'params'=>[]], 'index'));
                    if ($user->can(str_replace(['barcodes','printers','tax-rates'], ['barcode','printer','tax_rate'], $resource).'.create')) $pages[$resource.'/create'] = $this->sanitize($this->read($request, ['path'=>$resource.'/create','controller'=>$controller,'params'=>[]], 'create'));
                } catch (\Throwable $e) { report($e); $errors[$resource] = 'Resource could not be prepared.'; }
            }
            $stockAdjustments = [];
            if (OfflineStockAdjustments::permissions($user)['view']) {
                try {
                    $stockAdjustments = OfflineStockAdjustments::templates($user);
                    if ($stockAdjustments['permissions']['create']) $pages['stock-adjustments/create'] = $this->sanitize($this->read($request, ['path'=>'stock-adjustments/create','controller'=>\App\Http\Controllers\StockAdjustmentController::class,'params'=>[]], 'create'));
                } catch (\Throwable $e) { report($e); $errors['stock-adjustments'] = 'Stock adjustment forms could not be prepared.'; }
            }
            $stockTransfers = [];
            if (OfflineStockTransfers::permissions($user)['view']) {
                try {
                    $stockTransfers = OfflineStockTransfers::templates($user);
                    if ($stockTransfers['permissions']['create']) $pages['stock-transfers/create'] = $this->sanitize($this->read($request, ['path' => 'stock-transfers/create', 'controller' => \App\Http\Controllers\StockTransferController::class, 'params' => []], 'create'));
                } catch (\Throwable $e) { report($e); $errors['stock-transfers'] = 'Stock transfer forms could not be prepared.'; }
            }
            $salesOrders = [];
            if ($purchases && $user->can('product.create')) {
                try { $purchaseQuickRows = OfflinePurchases::quickProductRows($user); }
                catch (\Throwable $e) { report($e); $errors['purchase-quick-products'] = 'Purchase inventory forms could not be prepared.'; }
            }
            if (OfflineSalesOrders::permissions($user)['view'] || $user->can('so.create')) {
                try {
                    $salesOrders = OfflineSalesOrders::templates($request);
                    if ($user->can('so.create')) $pages['sells/create?sale_type=sales_order'] = $this->sanitize($this->read($request, ['path' => 'sells/create', 'controller' => \App\Http\Controllers\SellController::class, 'params' => ['sale_type' => 'sales_order']], 'create'));
                } catch (\Throwable $e) { report($e); $errors['sales-order'] = 'Sales order templates could not be prepared.'; }
            }
            $drafts = [];
            if ($user->can('direct_sell.access')) {
                try {
                    $pages['sells/create?status=draft'] = $this->sanitize($this->read($request, ['path' => 'sells/create', 'controller' => \App\Http\Controllers\SellController::class, 'params' => ['status' => 'draft']], 'create'));
                    $pages['sells/create?status=quotation'] = $this->sanitize($this->read($request, ['path' => 'sells/create', 'controller' => \App\Http\Controllers\SellController::class, 'params' => ['status' => 'quotation']], 'create'));
                    $drafts = OfflinePosData::templates($request) + ['allowed' => true];
                } catch (\Throwable $e) { report($e); $errors['drafts'] = 'Draft form could not be prepared.'; }
            }
            if (OfflineDrafts::permissions($user)['view']) {
                try { $drafts = array_merge($drafts, OfflineDrafts::templates($user)); }
                catch (\Throwable $e) { report($e); $errors['sells/drafts'] = 'Draft list views could not be prepared.'; }
            }
            $quotations = [];
            if (OfflineQuotations::permissions($user)['view']) {
                try { $quotations = OfflineQuotations::templates($user); }
                catch (\Throwable $e) { report($e); $errors['sells/quotations'] = 'Quotation views could not be prepared.'; }
            }
            $discounts = [];
            if ($user->can('discount.access')) {
                try { $discounts = OfflineDiscounts::templates($request); }
                catch (\Throwable $e) { report($e); $errors['discount'] = 'Discount forms could not be prepared.'; }
            }
            $permissions = []; foreach (['product', 'user'] as $type) foreach (['view', 'create', 'update'] as $action) $permissions[$type.'.'.$action] = $user->can($type.'.'.$action);
            foreach (['view', 'create', 'approve', 'accept', 'update', 'delete'] as $action) $permissions['inventory_request.'.$action] = $user->can('inventory_request.'.$action);
            $pos = []; if (OfflinePos::permissions($user)['view']) {
                try { $pos = OfflinePosData::templates($request); } catch (\Throwable $e) { report($e); $errors['pos'] = 'POS reference data could not be prepared.'; }
            }
            return ['revision' => $revision, 'pages' => $pages, 'errors' => $errors, 'permissions' => $permissions, 'pos' => $pos, 'salesOrders' => $salesOrders, 'drafts' => $drafts, 'quotations' => $quotations, 'discounts' => $discounts, 'purchases' => $purchases, 'stockTransfers' => $stockTransfers, 'stockAdjustments' => $stockAdjustments, 'expenses' => $expenses, 'accounts' => $accounts, 'purchaseQuickRows' => $purchaseQuickRows, 'purchasePaymentMethods' => isset($purchases['purchases']) ? OfflinePurchases::paymentMethods($user) : [], 'purchaseCurrency' => $purchases ? ['decimal' => app(\App\Utils\TransactionUtil::class)->purchaseCurrencyDetails($user->business_id)->decimal_separator, 'thousand' => app(\App\Utils\TransactionUtil::class)->purchaseCurrencyDetails($user->business_id)->thousand_separator] : [], 'settings' => ['allowedLocations' => $user->permitted_locations(), 'decimal' => session('currency.decimal_separator', '.'), 'thousand' => session('currency.thousand_separator', ','), 'quantityPrecision' => session('business.quantity_precision', 2), 'dateFormat' => session('business.date_format', 'd/m/Y')],
                'modules' => array_values(array_map(fn ($m) => array_diff_key($m, ['controller' => true]), $this->modules($user)))];
        });
        if ($bundle['errors']) Cache::forget('offline-workspace:'.$revision);
        return $bundle;
    }

    public function sanitize(string $html): string
    {
        $html = preg_replace_callback('/<(?:meta|input)\b(?=[^>]*name=["\'](?:csrf-token|_token)["\'])[^>]*>/i',
            fn ($m) => preg_replace('/(?:content|value)=["\'][^"\']*["\']/i', 'value=""', $m[0]), $html);
        return preg_replace('/<html\b/i', '<html data-offline-product-page="true"', $html, 1);
    }

    public function batch(Request $request, array $cursors, array $known): array
    {
        $result = []; $user = $request->user();
        foreach ($this->modules($user) as $path => $module) {
            if (!array_key_exists($path, $cursors)) continue;
            $start = (int) $cursors[$path];
            if (!empty($module['accountData'])) {
                $data = OfflineAccounts::batch($request, $start);
            } elseif (!empty($module['expenseData'])) {
                $data = OfflineExpenses::batch($request, $start);
            } elseif (!empty($module['adjustmentData'])) {
                $data = OfflineStockAdjustments::batch($request, $path, $start);
            } elseif (!empty($module['transferData'])) {
                $data = OfflineStockTransfers::batch($request, $path, $start);
            } elseif (!empty($module['purchaseData'])) {
                $data = OfflinePurchases::batch($request, $path, $start);
            } elseif (!empty($module['discountData'])) {
                $data = $path === 'discount' ? OfflineDiscounts::batch($request, $start) : OfflineDiscounts::products($request, $start);
            } elseif (!empty($module['quotationList'])) {
                $data = OfflineQuotations::batch($request, $start);
            } elseif (!empty($module['draftList'])) {
                $data = OfflineDrafts::batch($request, $start);
            } elseif (!empty($module['draftData'])) {
                $data = str_ends_with($path, '/products') ? OfflinePosData::products($request, $start, false, true) : OfflinePosData::batch($request, 'pos/customers', $start);
            } else {
            $data = !empty($module['salesOrderData']) ? OfflineSalesOrders::batch($request, $path, $start) : (!empty($module['posData']) ? OfflinePosData::batch($request, $path, $start) : (!empty($module['dataOnly']) ? OfflineInventoryRequests::productsBatch($user, $start) : $this->read($request, $module, 'index', [], ['draw' => 1, 'start' => $start, 'length' => 100], true)));
            }
            if (isset($data['error']) || !isset($data['data'], $data['recordsFiltered'])) throw new \RuntimeException('Offline records could not be read for '.$path);
            $changed = []; $ids = []; $versions = $known[$path] ?? [];
            foreach ($data['data'] as $row) {
                $raw = $row[$module['meta']] ?? null; $record = is_string($raw) ? json_decode(base64_decode($raw), true, 512, JSON_THROW_ON_ERROR) : $raw;
                if (!isset($record['id'])) $record['id'] = $row['id'] ?? null;
                if (empty($record['id']) || empty($record['version'])) throw new \RuntimeException('Missing offline identity for '.$path);
                $id = (string) $record['id']; $key = $path === 'products' ? $id.':'.($record['location_id'] ?? '') : $id; $ids[] = $key;
                $stamp = hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
                // Only changed rows travel back to the browser, including after reconnect.
                if (($versions[$key] ?? null) === $stamp) continue;
                $entry = ['id' => $id, 'key' => $key, 'stamp' => $stamp, 'version' => $record['version'], 'row' => $row, 'record' => $record];
                if ($path === 'products' && $user->can('product.update')) {
                    $product = \App\Product::with(['variations', 'product_locations'])->where('business_id', $user->business_id)->findOrFail($id);
                    $entry['form'] = self::productForm($product);
                }
                if ($path === 'users' && $user->can('user.update')) {
                    $person = \App\User::with(['roles', 'permissions', 'contactAccess'])->where('business_id', $user->business_id)->findOrFail($id);
                    $entry['form'] = self::userForm($person);
                }
                $changed[] = $entry;
            }
            $next = $start + count($data['data']); $complete = $next >= (int) $data['recordsFiltered'];
            if (!$complete && !$data['data']) throw new \RuntimeException('Offline pagination did not advance.');
            $result[$path] = ['entries' => $changed, 'ids' => $ids, 'next' => $next, 'complete' => $complete, 'collection' => $module['collection']];
            if ($path === 'products' && $start === 0) {
                $units = \App\Unit::where('business_id', $user->business_id)->get(['id', 'actual_name', 'base_unit_id']);
                $categories = \App\Category::where('business_id', $user->business_id)->where('category_type', 'product')->get(['id', 'name', 'parent_id']);
                $result[$path]['options'] = ['unit_id' => $units->whereNull('base_unit_id')->pluck('actual_name', 'id'), 'sub_unit_ids[]' => $units->pluck('actual_name', 'id'),
                    'brand_id' => \App\Brands::where('business_id', $user->business_id)->pluck('name', 'id'), 'category_id' => $categories->where('parent_id', 0)->pluck('name', 'id'),
                    'sub_category_id' => $categories->where('parent_id', '!=', 0)->pluck('name', 'id'),
                    '_categoryParents' => $categories->pluck('parent_id', 'id'), '_unitParents' => $units->pluck('base_unit_id', 'id')];
            }
        }
        return $result;
    }
}

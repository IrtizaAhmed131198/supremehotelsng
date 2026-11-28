<?php

namespace App\Services;

use App\Brands;
use App\Business;
use App\BusinessLocation;
use App\Category;
use App\Contact;
use App\CustomerGroup;
use App\Events\ContactCreatedOrModified;
use App\Events\ProductsCreatedOrModified;
use App\OfflineOperation;
use App\Product;
use App\TaxRate;
use App\Unit;
use App\Utils\ContactUtil;
use App\Utils\ModuleUtil;
use App\Utils\ProductUtil;
use App\Variation;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OfflineCatalogue
{
    public function __construct(private ModuleUtil $modules, private ContactUtil $contacts, private ProductUtil $products)
    {
    }

    public function permissions($user): array
    {
        return [
            'products' => $user->can('product.view'),
            'createProduct' => $user->can('product.create'),
            'customers' => $user->can('customer.view') || $user->can('customer.view_own'),
            'suppliers' => $user->can('supplier.view') || $user->can('supplier.view_own'),
            'createCustomer' => $user->can('customer.create'),
            'createSupplier' => $user->can('supplier.create'),
        ];
    }

    public function locations($user)
    {
        $query = BusinessLocation::where('business_id', $user->business_id)->where('is_active', 1);
        $permitted = $user->permitted_locations($user->business_id);
        if ($permitted !== 'all') $query->whereIn('id', $permitted);
        return $query;
    }

    public function assertLocation($user, $id): void
    {
        abort_unless($this->locations($user)->where('id', $id)->exists(), 403, 'This branch is not available to your account.');
    }

    public function references($user): array
    {
        $permissions = $this->permissions($user);
        $business = $user->business_id;
        $hasProducts = $permissions['products'] || $permissions['createProduct'];
        $hasContacts = $permissions['customers'] || $permissions['suppliers'] || $permissions['createCustomer'] || $permissions['createSupplier'];
        return [
            'permissions' => $permissions,
            'locations' => $this->locations($user)->orderBy('name')->get(['id', 'name']),
            'units' => $hasProducts ? Unit::where('business_id', $business)->whereNull('base_unit_id')->get(['id', 'actual_name', 'short_name']) : [],
            'brands' => $hasProducts ? Brands::where('business_id', $business)->get(['id', 'name']) : [],
            'categories' => $hasProducts ? Category::where('business_id', $business)->where('category_type', 'product')->where('parent_id', 0)->get(['id', 'name', 'business_location']) : [],
            'taxes' => $hasProducts ? TaxRate::where('business_id', $business)->get(['id', 'name', 'amount']) : [],
            'groups' => $hasContacts ? CustomerGroup::where('business_id', $business)->get(['id', 'name']) : [],
            'downloadedAt' => now()->getTimestampMs(),
        ];
    }

    public function productQuery($user, int $location)
    {
        abort_unless($user->can('product.view'), 403);
        $this->assertLocation($user, $location);
        return Product::where('business_id', $user->business_id)->active()->where('type', '!=', 'modifier')
            ->whereHas('product_locations', fn ($query) => $query->where('business_locations.id', $location));
    }

    public function contactQuery($user, int $location, string $type)
    {
        abort_unless(in_array($type, ['customer', 'supplier']) &&
            ($user->can($type.'.view') || $user->can($type.'.view_own')), 403);
        $this->assertLocation($user, $location);
        $query = Contact::where('business_id', $user->business_id)->active()->whereIn('type', [$type, 'both'])
            ->where(fn ($query) => $query->whereNull('business_location_id')->orWhere('business_location_id', $location));
        if (!$user->can($type.'.view') || $user->selected_contacts) {
            $query->where(function ($query) use ($user) {
                $query->where('created_by', $user->id)->orWhereExists(function ($access) use ($user) {
                    $access->selectRaw('1')->from('user_contact_access')->whereColumn('contact_id', 'contacts.id')->where('user_id', $user->id);
                });
            });
        }
        // Preserve the existing customer inactivity restrictions without downloading balances.
        if ($type === 'customer' && !$user->hasRole('Admin#'.$user->business_id)) {
            foreach (['one_month' => now()->subDays(30)->startOfDay(), 'three_month' => now()->subMonths(3)->startOfDay(),
                'six_month' => now()->subMonths(6)->startOfDay(), 'one_year' => now()->subYear()->startOfDay()] as $period => $cutoff) {
                if ($user->can('customer_with_no_sell_'.$period)) {
                    $query->whereNotExists(function ($sales) use ($cutoff, $user) {
                        $sales->selectRaw('1')->from('transactions')->whereColumn('contact_id', 'contacts.id')
                            ->where('business_id', $user->business_id)->where('transaction_date', '>=', $cutoff);
                    });
                }
            }
        }
        return $query;
    }

    public function synchronize($user, array $input): array
    {
        $type = $input['type'];
        $location = (int) $input['locationId'];
        $payload = $input['payload'];
        $permission = str_starts_with($type, 'product.') ? $type : (($payload['type'] ?? '') === 'supplier' ? 'supplier.create' : 'customer.create');
        abort_unless($user->can($permission), 403, 'You no longer have permission to save this record.');
        $this->assertLocation($user, $location);
        $hash = hash('sha256', json_encode(Arr::sortRecursive(['type' => $type, 'location' => $location, 'payload' => $payload]), JSON_THROW_ON_ERROR));

        // The ledger and business record commit together. A business lock serializes retries
        // and reference allocation on different devices, including different operation UUIDs.
        return DB::transaction(function () use ($user, $input, $type, $payload, $location, $hash) {
            Business::where('id', $user->business_id)->lockForUpdate()->firstOrFail();
            $previous = OfflineOperation::where('business_id', $user->business_id)->where('user_id', $user->id)
                ->where('operation_id', $input['operationId'])->first();
            if ($previous) {
                abort_unless(hash_equals($previous->fingerprint, $hash), 409, 'This operation ID was already used for different information.');
                return $previous->result;
            }
            abort_unless($this->modules->isSubscribed($user->business_id), 403, 'An active subscription is required.');
            $existing = null;
            if (in_array($type, ['product.update', 'product.delete'], true)) {
                $existing = Product::where('business_id', $user->business_id)->where('id', $payload['product_id'] ?? 0)->lockForUpdate()->firstOrFail();
                abort_unless($existing->product_locations()->where('business_locations.id', $location)->exists(), 403);
                if ($type === 'product.update') abort_unless($existing->type === 'single', 422, 'Only single products can be edited offline.');
                abort_unless(isset($payload['version']) && hash_equals(self::productVersion($existing), $payload['version']), 409,
                    'This product changed on the server. Your offline request remains saved. Open the current product online and review it.');
            }
            $record = $type === 'product.delete' ? $this->deleteProduct($user, $existing)
                : (str_starts_with($type, 'product.') ? $this->createProduct($user, $payload, $location, $existing) : $this->createContact($user, $payload, $location));
            $result = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => $record];
            OfflineOperation::create([
                'business_id' => $user->business_id, 'user_id' => $user->id,
                'operation_id' => $input['operationId'], 'fingerprint' => $hash, 'result' => $result,
            ]);
            return $result;
        }, 3);
    }

    public static function productVersion(Product $product, bool $fresh = true): string
    {
        if ($fresh) $product = $product->fresh(['variations', 'product_locations']);
        return hash('sha256', json_encode(Arr::sortRecursive([
            'product' => $product->getAttributes(),
            'variations' => $product->variations->sortBy('id')->values()->map(fn ($row) => $row->getAttributes())->all(),
            'locations' => $product->product_locations->sortBy('id')->values()->pluck('id')->all(),
        ]), JSON_THROW_ON_ERROR));
    }

    private function deleteProduct($user, Product $product): array
    {
        foreach ($product->product_locations as $branch) $this->assertLocation($user, $branch->id);
        $lines = DB::table('purchase_lines as P')->join('transactions as T', 'T.id', '=', 'P.transaction_id')
            ->where('T.business_id', $user->business_id)->where('P.product_id', $product->id);
        $blocked = (clone $lines)->where(function ($query) {
            $query->where('T.type', '!=', 'opening_stock')->orWhere('P.quantity_sold', '>', 0)->orWhere('P.quantity_adjusted', '>', 0);
        })->exists();
        $sold = DB::table('transaction_sell_lines as S')->join('transactions as T', 'T.id', '=', 'S.transaction_id')
            ->where('T.business_id', $user->business_id)->where('S.product_id', $product->id)->exists();
        if ($blocked || $sold) throw ValidationException::withMessages(['product_id' => 'This product has purchases, sales, transfers or adjusted stock and cannot be deleted offline.']);
        $variationIds = $product->variations->pluck('id');
        if ($this->modules->isModuleInstalled('Manufacturing') &&
            \Modules\Manufacturing\Entities\MfgRecipeIngredient::whereIn('variation_id', $variationIds)->exists()) {
            throw ValidationException::withMessages(['product_id' => 'This product is used in a recipe and cannot be deleted.']);
        }
        $record = ['id' => $product->id, 'name' => $product->name, 'deleted' => true];
        DB::table('variation_location_details')->whereIn('variation_id', $variationIds)->delete();
        $product->delete(); // Existing foreign keys cascade product variations and branch assignments.
        event(new ProductsCreatedOrModified($product, 'deleted'));
        return $record;
    }

    private function createProduct($user, array $payload, int $location, ?Product $existing = null): array
    {
        if (!$existing) abort_unless($this->modules->isQuotaAvailable('products', $user->business_id), 403, 'The product limit for this subscription has been reached.');
        $belongs = fn ($table) => Rule::exists($table, 'id')->where('business_id', $user->business_id)->whereNull('deleted_at');
        $extraFields = ['secondary_unit_id', 'warranty_id', 'weight', 'preparation_time_in_minutes', 'not_for_selling', 'enable_sr_no',
            'expiry_period', 'expiry_period_type', 'sub_unit_ids', 'referral_commission_type', 'referral_commission_amount'];
        foreach (range(1, 20) as $number) $extraFields[] = 'product_custom_field'.$number;
        $extraRules = [
            'extras' => 'sometimes|array:'.implode(',', $extraFields),
            'extras.secondary_unit_id' => ['nullable', 'integer', $belongs('units')],
            'extras.warranty_id' => ['nullable', 'integer', Rule::exists('warranties', 'id')->where('business_id', $user->business_id)],
            'extras.weight' => 'nullable|string|max:50', 'extras.preparation_time_in_minutes' => 'nullable|numeric|min:0|max:1440',
            'extras.not_for_selling' => 'sometimes|boolean', 'extras.enable_sr_no' => 'sometimes|boolean',
            'extras.expiry_period' => 'nullable|numeric|min:0|max:999999', 'extras.expiry_period_type' => ['nullable', Rule::in(['days', 'months'])],
            'extras.sub_unit_ids' => 'sometimes|array', 'extras.sub_unit_ids.*' => ['integer', $belongs('units')],
            'extras.referral_commission_type' => ['sometimes', Rule::in(['percentage', 'fixed'])],
            'extras.referral_commission_amount' => 'sometimes|numeric|min:0|max:999999999.9999',
        ];
        foreach (range(1, 20) as $number) $extraRules['extras.product_custom_field'.$number] = 'nullable|string|max:255';
        $data = Validator::make($payload, array_merge([
            'name' => 'required|string|max:255', 'sku' => [$existing ? 'required' : 'nullable', 'string', 'max:100', Rule::unique('products')->where('business_id', $user->business_id)->ignore($existing?->id)],
            'unit_id' => ['required', 'integer', $belongs('units')],
            'brand_id' => ['nullable', 'integer', $belongs('brands')],
            'category_id' => ['nullable', 'integer', $belongs('categories')],
            'tax_id' => ['nullable', 'integer', $belongs('tax_rates')],
            'selling_price' => 'required|numeric|min:0|max:999999999.9999', 'enable_stock' => 'required|boolean',
            'purchase_price' => 'sometimes|numeric|min:0|max:999999999.9999',
            'description' => 'nullable|string|max:5000', 'alert_quantity' => 'nullable|numeric|min:0|max:999999999.9999',
            'barcode_type' => ['sometimes', Rule::in(['C128', 'C39', 'EAN-13', 'EAN-8', 'UPC-A', 'UPC-E', 'ITF-14'])],
            'tax_type' => ['sometimes', Rule::in(['inclusive', 'exclusive'])],
            'barcode' => 'nullable|string|max:100',
            'sub_category_id' => ['nullable', 'integer', $belongs('categories')],
        ], $extraRules))->validate();
        if (!empty($data['extras']['expiry_period']) && (!$user->business->enable_product_expiry || !$data['enable_stock'])) {
            throw ValidationException::withMessages(['expiry_period' => 'Product expiry requires enabled expiry settings and stock tracking.']);
        }
        if (!empty($data['sku']) && Variation::where('sub_sku', $data['sku'])->when($existing, fn ($q) => $q->where('product_id', '!=', $existing->id))->whereHas('product', fn ($q) => $q->where('business_id', $user->business_id))->exists()) {
            throw ValidationException::withMessages(['sku' => 'This SKU already belongs to a product variation.']);
        }
        if (Unit::findOrFail($data['unit_id'])->base_unit_id !== null) {
            throw ValidationException::withMessages(['unit_id' => 'Select a base unit.']);
        }
        if (!empty($data['barcode']) && Variation::where('sub_sku', $data['barcode'])->when($existing, fn ($q) => $q->where('product_id', '!=', $existing->id))->whereHas('product', fn ($q) => $q->where('business_id', $user->business_id))->exists()) {
            throw ValidationException::withMessages(['barcode' => 'This barcode is already assigned to a product.']);
        }
        if (!empty($data['sub_category_id'])) {
            $sub = Category::findOrFail($data['sub_category_id']);
            if ((string) $sub->parent_id !== (string) ($data['category_id'] ?? '') || $sub->category_type !== 'product') {
                throw ValidationException::withMessages(['sub_category_id' => 'Select a subcategory of the chosen category.']);
            }
        }
        if (!empty($data['category_id'])) {
            $category = Category::findOrFail($data['category_id']);
            if ($category->category_type !== 'product' || (int) $category->parent_id !== 0 ||
                (!empty($category->business_location) && !in_array((string) $location, array_map('strval', (array) $category->business_location)))) {
                throw ValidationException::withMessages(['category_id' => 'This category is not available at the selected branch.']);
            }
        }
        $tax = empty($data['tax_id']) ? 0 : (float) TaxRate::findOrFail($data['tax_id'])->amount;
        if ($tax < 0 || $tax > 10000) throw ValidationException::withMessages(['tax_id' => 'The selected tax rate is invalid.']);
        $inclusive = round((float) $data['selling_price'], 4);
        $exclusive = round($inclusive / (1 + $tax / 100), 4);
        $purchaseInclusive = round((float) ($data['purchase_price'] ?? 0), 4);
        $purchaseExclusive = round($purchaseInclusive / (1 + $tax / 100), 4);
        $attributes = array_merge([
            'name' => $data['name'],
            'type' => 'single', 'unit_id' => $data['unit_id'], 'brand_id' => $data['brand_id'] ?? null,
            'category_id' => $data['category_id'] ?? null, 'tax' => $data['tax_id'] ?? null,
            'sub_category_id' => $data['sub_category_id'] ?? null,
            'sku' => $data['sku'] ?? ' ', 'barcode_type' => $data['barcode_type'] ?? 'C128', 'tax_type' => $data['tax_type'] ?? 'inclusive',
            'enable_stock' => $data['enable_stock'], 'alert_quantity' => $data['alert_quantity'] ?? 0,
            'product_description' => $existing ? ($data['description'] ?? '') : strip_tags($data['description'] ?? ''),
        ], $data['extras'] ?? []);
        if ($existing) {
            $product = $existing;
            $product->fill($attributes)->save();
        } else {
            $product = Product::create(array_merge($attributes, ['business_id' => $user->business_id, 'created_by' => $user->id]));
        }
        if (empty(trim($product->sku))) {
            $product->sku = $user->business->sku_prefix.str_pad((string) $product->id, 4, '0', STR_PAD_LEFT);
            if (Product::where('business_id', $user->business_id)->where('sku', $product->sku)->where('id', '!=', $product->id)->exists() ||
                Variation::where('sub_sku', $product->sku)->whereHas('product', fn ($q) => $q->where('business_id', $user->business_id))->exists()) {
                $product->sku = 'OFF-'.bin2hex(random_bytes(8));
            }
            $product->save();
        }
        if (!$existing) $product->product_locations()->sync([$location]);
        $variationAttributes = [
            'product_id' => $product->id, 'name' => 'DUMMY', 'sub_sku' => $data['barcode'] ?? $product->sku,
            'default_purchase_price' => $purchaseExclusive, 'dpp_inc_tax' => $purchaseInclusive,
            'profit_percent' => $purchaseExclusive > 0 ? round(($exclusive - $purchaseExclusive) / $purchaseExclusive * 100, 4) : 0,
            'default_sell_price' => $exclusive, 'sell_price_inc_tax' => $inclusive,
        ];
        if ($existing) {
            $createdVariation = $product->variations()->firstOrFail();
            abort_unless($product->variations()->count() === 1, 422, 'This product needs the online variation editor.');
            $createdVariation->fill($variationAttributes)->save();
        } else {
            $variation = $product->product_variations()->create(['name' => 'DUMMY', 'is_dummy' => 1]);
            $createdVariation = $variation->variations()->create($variationAttributes);
        }
        event(new ProductsCreatedOrModified($product->getAttributes(), $existing ? 'modified' : 'added'));
        $this->products->activityLog($product, $existing ? 'edited' : 'added');
        return [
            'id' => $product->id, 'name' => $product->name, 'sku' => $product->sku, 'type' => 'single',
            'unit_id' => $product->unit_id, 'brand_id' => $product->brand_id, 'category_id' => $product->category_id,
            'tax' => $product->tax, 'description' => $product->product_description, 'version' => self::productVersion($product),
            'form' => OfflineWorkspace::productForm($product->fresh(['variations', 'product_locations'])),
            'variations' => [['id' => $createdVariation->id, 'name' => 'DUMMY', 'sku' => $product->sku, 'price' => $inclusive, 'stock' => null]],
        ];
    }

    private function createContact($user, array $payload, int $location): array
    {
        $data = Validator::make($payload, [
            'type' => ['required', Rule::in(['customer', 'supplier'])], 'first_name' => 'required|string|max:100',
            'last_name' => 'nullable|string|max:100', 'mobile' => 'required|string|max:50',
            'email' => 'nullable|email|max:255', 'supplier_business_name' => 'nullable|string|max:255',
            'contact_id' => ['nullable', 'string', 'max:100', Rule::unique('contacts')->where('business_id', $user->business_id)],
            'customer_group_id' => ['nullable', 'integer', Rule::exists('customer_groups', 'id')->where('business_id', $user->business_id)],
            'address_line_1' => 'nullable|string|max:255', 'city' => 'nullable|string|max:100',
        ])->validate();
        $data['name'] = trim($data['first_name'].' '.($data['last_name'] ?? ''));
        $data['business_id'] = $user->business_id;
        $data['created_by'] = $user->id;
        $data['business_location_id'] = $location;
        $data['contact_status'] = 'active';
        $data['contact_type'] = empty($data['supplier_business_name']) ? 'individual' : 'business';
        $contact = $this->contacts->createNewContact($data)['data'];
        if (Contact::withTrashed()->where('business_id', $user->business_id)->where('contact_id', $contact->contact_id)->where('id', '!=', $contact->id)->exists()) {
            throw ValidationException::withMessages(['contact_id' => 'The generated contact ID is already in use. Enter a different contact ID.']);
        }
        event(new ContactCreatedOrModified($data, 'added'));
        $this->contacts->activityLog($contact, 'added');
        return ['id' => $contact->id, 'name' => $contact->name, 'contact_id' => $contact->contact_id];
    }
}

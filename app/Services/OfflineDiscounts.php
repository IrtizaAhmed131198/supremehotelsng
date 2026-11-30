<?php
namespace App\Services;

use App\{Business, BusinessLocation, Brands, Category, Discount, OfflineOperation, SellingPriceGroup, Variation};
use App\Http\Controllers\DiscountController;
use App\Utils\{ModuleUtil, Util};
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{Blade, DB};

/** Native discount campaigns and variation pivots, with durable scoped replay. */
class OfflineDiscounts
{
    public static function scope($query, $actor)
    {
        $query->where('discounts.business_id', $actor->business_id);
        if ($actor->permitted_locations() !== 'all') $query->where(fn ($q) => $q->whereNull('discounts.location_id')->orWhereIn('discounts.location_id', $actor->permitted_locations()));
        return $query;
    }
    public static function record(Discount $discount): array
    {
        $discount->loadMissing(['variations.product', 'variations.product_variation']);
        $fields = explode(',', 'id,business_id,name,brand_id,category_id,location_id,priority,discount_type,discount_amount,starts_at,ends_at,is_active,applicable_in_cg,spg,created_at,updated_at');
        $raw = Arr::only($discount->getAttributes(), $fields);
        $ids = $discount->variations->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $util = app(Util::class);
        $form = Arr::only($raw, explode(',', 'name,brand_id,category_id,location_id,priority,discount_type,discount_amount,spg'));
        $form['variation_ids'] = $ids;
        $form['starts_at'] = $discount->starts_at ? $util->format_date($discount->starts_at->toDateTimeString(), true) : '';
        $form['ends_at'] = $discount->ends_at ? $util->format_date($discount->ends_at->toDateTimeString(), true) : '';
        $form['discount_amount'] = $util->num_f($discount->discount_amount);
        $form['is_active'] = (bool) $discount->is_active; $form['applicable_in_cg'] = (bool) $discount->applicable_in_cg;
        return $discount->only($fields) + ['form' => $form, 'variation_ids' => $ids, 'variation_names' => $discount->variations->mapWithKeys(fn ($v) => [(string) $v->id => $v->full_name])->all(),
            'brand' => $discount->brand ?? Brands::whereKey($discount->brand_id)->value('name'),
            'category' => $discount->category ?? Category::whereKey($discount->category_id)->value('name'),
            'location' => $discount->location ?? BusinessLocation::whereKey($discount->location_id)->value('name'),
            'version' => hash('sha256', json_encode(Arr::sortRecursive(['discount' => $raw, 'variations' => $ids]), JSON_THROW_ON_ERROR))];
    }
    public static function templates(Request $request): array
    {
        abort_unless($request->user()->can('discount.access'), 403);
        $create = OfflinePosData::read($request, DiscountController::class, 'create');
        $edit = OfflinePosData::read($request, DiscountController::class, 'edit', [0]);
        $actions = [];
        foreach ([0, 1] as $active) $actions[$active] = Blade::render(DiscountController::offlineActionTemplate(), ['id' => 'OFFLINE_ID', 'is_active' => $active]);
        return ['allowed' => true, 'create' => $create, 'edit' => $edit, 'actions' => $actions, 'allowedLocations' => $request->user()->permitted_locations(),
            'decimal' => session('currency.decimal_separator', '.'), 'thousand' => session('currency.thousand_separator', ',')];
    }
    public static function batch(Request $request, int $start): array
    {
        abort_unless($request->user()->can('discount.access'), 403);
        $query = self::scope(Discount::query(), $request->user()); $count = (clone $query)->count(); $rows = [];
        foreach ($query->orderBy('id')->offset($start)->limit(100)->get() as $discount) $rows[] = ['offline_meta' => self::record($discount)];
        return ['data' => $rows, 'recordsFiltered' => $count];
    }
    public static function products(Request $request, int $start): array
    {
        abort_unless($request->user()->can('discount.access'), 403);
        $query = Variation::whereHas('product', fn ($q) => $q->where('business_id', $request->user()->business_id)->where('is_inactive', 0));
        $count = (clone $query)->count(); $rows = [];
        foreach ($query->with(['product', 'product_variation'])->orderBy('id')->offset($start)->limit(200)->get() as $v) {
            $record = ['id' => $v->id, 'variation_id' => $v->id, 'product_id' => $v->product_id, 'text' => $v->full_name, 'name' => $v->product->name, 'sub_sku' => $v->sub_sku];
            $record['version'] = hash('sha256', json_encode($record, JSON_THROW_ON_ERROR)); $rows[] = ['offline_meta' => $record];
        }
        return ['data' => $rows, 'recordsFiltered' => $count];
    }
    private function validateForm($actor, array $form): array
    {
        $form = Arr::only($form, explode(',', 'name,brand_id,category_id,location_id,priority,discount_type,discount_amount,starts_at,ends_at,is_active,applicable_in_cg,spg,variation_ids'));
        if (is_string($form['name'] ?? null)) $form['name'] = trim($form['name']);
        $form['variation_ids'] = $form['variation_ids'] ?? [];
        foreach (['brand_id', 'category_id', 'spg'] as $field) if (($form[$field] ?? '') === '') $form[$field] = null;
        foreach (['is_active', 'applicable_in_cg'] as $field) $form[$field] = $form[$field] ?? false;
        $format = session('business.date_format', 'd/m/Y').(session('business.time_format') == 12 ? ' h:i A' : ' H:i');
        validator($form, ['name' => 'required|string|max:191', 'location_id' => 'required|integer|min:1', 'brand_id' => 'nullable|integer|min:1', 'category_id' => 'nullable|integer|min:1',
            'spg' => 'nullable|integer|min:0', 'priority' => 'required|integer|min:0|max:2147483647', 'discount_type' => 'required|in:fixed,percentage', 'discount_amount' => 'required|string|max:40',
            'starts_at' => 'required|date_format:'.$format, 'ends_at' => 'required|date_format:'.$format, 'is_active' => 'boolean', 'applicable_in_cg' => 'boolean',
            'variation_ids' => 'array|max:1000', 'variation_ids.*' => 'required|integer|min:1|distinct'])->validate();
        $util = app(Util::class);
        $number = str_replace(session('currency.thousand_separator', ','), '', trim($form['discount_amount']));
        $number = str_replace(session('currency.decimal_separator', '.'), '.', $number);
        validator(['amount' => $number], ['amount' => ['required', 'regex:/^(?:\d+(?:\.\d*)?|\.\d+)$/']])->validate();
        $amount = $util->num_uf($form['discount_amount']);
        validator(['amount' => $amount], ['amount' => 'numeric|min:0|max:'.($form['discount_type'] === 'percentage' ? '100' : '999999999')])->validate();
        $form['discount_amount'] = $amount;
        $form['starts_at'] = $util->uf_date($form['starts_at'], true); $form['ends_at'] = $util->uf_date($form['ends_at'], true);
        validator($form, ['ends_at' => 'after_or_equal:starts_at'])->validate();
        abort_unless(BusinessLocation::where('business_id', $actor->business_id)->active()->whereKey($form['location_id'])->exists() && ($actor->permitted_locations() === 'all' || in_array($form['location_id'], $actor->permitted_locations())), 403, 'This discount location is not assigned to you.');
        if ($form['variation_ids']) {
            $count = Variation::whereIn('id', $form['variation_ids'])->whereHas('product', fn ($q) => $q->where('business_id', $actor->business_id))->count();
            abort_unless($count === count($form['variation_ids']), 422, 'Select available products from this business.');
            $form['brand_id'] = null; $form['category_id'] = null;
        } else {
            if ($form['brand_id'] !== null) abort_unless(Brands::where('business_id', $actor->business_id)->whereKey($form['brand_id'])->exists(), 422, 'Select a brand from this business.');
            if ($form['category_id'] !== null) abort_unless(Category::where('business_id', $actor->business_id)->where('parent_id', 0)->whereKey($form['category_id'])->exists(), 422, 'Select a category from this business.');
        }
        if ($form['spg'] !== null) {
            abort_unless((int) $form['spg'] === 0 ? $actor->can('access_default_selling_price') : (SellingPriceGroup::where('business_id', $actor->business_id)->active()->whereKey($form['spg'])->exists() && $actor->can('selling_price_group.'.$form['spg'])), 403, 'This selling price group is not assigned to you.');
            $form['spg'] = (string) $form['spg'];
        }
        return $form;
    }
    public function synchronize($actor, array $input): array
    {
        abort_unless($actor->can('discount.access'), 403, 'Discount permission is required.');
        $modules = app(ModuleUtil::class); abort_if($modules->notAllowedInDemo(), 403);
        return DB::transaction(function () use ($actor, $input, $modules) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $fingerprint = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $old = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('operation_id', $input['operationId'])->first();
            if ($old) { abort_unless(hash_equals($old->fingerprint, $fingerprint), 409, 'This operation belongs to different data.'); return $old->result; }
            abort_unless($modules->isSubscribed($actor->business_id), 403);
            $action = explode('.', $input['type'])[1]; $discount = null;
            if ($action !== 'create') {
                $discount = self::scope(Discount::query(), $actor)->lockForUpdate()->findOrFail($input['targetId']);
                abort_unless(hash_equals(self::record($discount)['version'], $input['version']), 409, 'This discount changed on the server. Your offline request remains saved.');
            }
            if ($action === 'delete') {
                $record = ['id' => $discount->id, 'deleted' => true]; $discount->variations()->detach(); $discount->delete();
            } elseif ($action === 'status') {
                $discount->is_active = $input['is_active']; $discount->save();
            } else {
                $form = $this->validateForm($actor, $input['form']); $ids = $form['variation_ids']; unset($form['variation_ids']);
                if ($action === 'create') $discount = Discount::create($form + ['business_id' => $actor->business_id]);
                else $discount->update($form);
                $discount->variations()->sync($ids);
            }
            $output = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => $record ?? self::record($discount->fresh())];
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id, 'operation_id' => $input['operationId'], 'fingerprint' => $fingerprint, 'result' => $output]);
            return $output;
        }, 3);
    }
}

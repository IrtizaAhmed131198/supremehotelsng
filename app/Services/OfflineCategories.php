<?php

namespace App\Services;

use App\Business;
use App\BusinessLocation;
use App\Category;
use App\OfflineOperation;
use App\Product;
use App\Utils\ModuleUtil;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OfflineCategories
{
    public static function record(Category $category): array
    {
        $locations = Category::normalizeBusinessLocationIds($category->business_location);
        if (!$locations) $locations = Category::normalizeBusinessLocationIds($category->getRawOriginal('business_location'));
        return ['id' => $category->id, 'name' => $category->name, 'short_code' => $category->short_code,
            'description' => $category->description, 'parent_id' => (int) $category->parent_id,
            'business_location' => $locations, 'icon' => $category->icon,
            'version' => hash('sha256', json_encode(Arr::sortRecursive($category->getAttributes()), JSON_THROW_ON_ERROR))];
    }
    public function synchronize($actor, array $input): array
    {
        $action = substr($input['type'], strlen('category.'));
        abort_unless($actor->can('category.'.$action), 403, 'You no longer have permission for this category operation.');
        $modules = app(ModuleUtil::class); abort_if($modules->notAllowedInDemo(), 403, 'This operation is unavailable in demo mode.');
        return DB::transaction(function () use ($actor, $input, $action, $modules) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $hash = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $previous = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('operation_id', $input['operationId'])->first();
            if ($previous) {
                abort_unless(hash_equals($previous->fingerprint, $hash), 409, 'This operation ID belongs to different information.'); return $previous->result;
            }
            abort_unless($modules->isSubscribed($actor->business_id), 403, 'An active subscription is required.');
            $category = null;
            if ($action !== 'create') {
                $category = Category::where('business_id', $actor->business_id)->where('category_type', 'product')->whereKey($input['targetId'])->lockForUpdate()->firstOrFail();
                abort_unless(hash_equals(self::record($category)['version'], $input['version']), 409,
                    'This category changed on the server. Your offline request remains saved; review the current category online.');
            }
            if ($action === 'delete') {
                foreach (self::record($category)['business_location'] as $location) $this->location($actor, $location);
                if (Category::where('parent_id', $category->id)->exists() || Product::where('category_id', $category->id)->orWhere('sub_category_id', $category->id)->exists()) {
                    throw ValidationException::withMessages(['category' => 'A category used by products or subcategories cannot be deleted offline.']);
                }
                $record = ['id' => $category->id, 'name' => $category->name, 'deleted' => true]; $category->delete();
            } else {
                $locations = Category::normalizeBusinessLocationIds($input['business_location'] ?? []);
                if (!$locations) $locations = Category::singleBusinessLocationIdsOrEmpty($actor->business_id);
                if (!$locations) throw ValidationException::withMessages(['business_location' => 'Select at least one business location.']);
                foreach ($locations as $location) $this->location($actor, $location);
                $parentId = $input['parent_id'] ?? 0;
                if ($parentId) {
                    $parent = Category::where('business_id', $actor->business_id)->where('category_type', 'product')->where('parent_id', 0)->whereKey($parentId)->lockForUpdate()->first();
                    if (!$parent || ($category && $parent->id === $category->id)) throw ValidationException::withMessages(['parent_id' => 'Select another available parent category.']);
                    if ($category && Category::where('parent_id', $category->id)->exists()) throw ValidationException::withMessages(['parent_id' => 'A category with subcategories cannot become a subcategory.']);
                }
                $data = ['name' => trim($input['name']), 'short_code' => $input['short_code'] ?? null, 'description' => $input['description'] ?? null,
                    'parent_id' => $parentId, 'business_location' => $locations];
                // Images deliberately stay outside offline writes. Existing icons are preserved.
                if ($category) $category->update($data);
                else $category = Category::create($data + ['business_id' => $actor->business_id, 'created_by' => $actor->id, 'category_type' => 'product']);
                $record = self::record($category->fresh());
            }
            $result = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => $record];
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id,
                'operation_id' => $input['operationId'], 'fingerprint' => $hash, 'result' => $result]); return $result;
        }, 3);
    }
    private function location($actor, int $id): void
    {
        $allowed = $actor->permitted_locations();
        abort_unless(BusinessLocation::where('business_id', $actor->business_id)->whereKey($id)->exists() &&
            ($allowed === 'all' || in_array($id, $allowed)), 403, 'This business location is not available to your account.');
    }
}

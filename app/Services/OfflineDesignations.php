<?php

namespace App\Services;

use App\Business;
use App\BusinessLocation;
use App\Category;
use App\OfflineOperation;
use App\Utils\ModuleUtil;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class OfflineDesignations
{
    public function synchronize($actor, array $input): array
    {
        // Designation taxonomy CRUD has the same authenticated access as TaxonomyController.
        $modules = app(ModuleUtil::class);
        abort_if($modules->notAllowedInDemo(), 403, 'This operation is unavailable in demo mode.');

        return DB::transaction(function () use ($actor, $input, $modules) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $hash = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $previous = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)
                ->where('operation_id', $input['operationId'])->first();
            if ($previous) {
                abort_unless(hash_equals($previous->fingerprint, $hash), 409, 'This operation ID belongs to different information.');
                return $previous->result;
            }
            abort_unless($modules->isSubscribed($actor->business_id), 403, 'An active subscription is required.');
            $action = substr($input['type'], strlen('designation.'));
            $category = null;
            if ($action !== 'create') {
                $category = Category::where('business_id', $actor->business_id)->where('category_type', 'hrm_designation')
                    ->whereKey($input['targetId'])->lockForUpdate()->firstOrFail();
                abort_unless(hash_equals(OfflineCategories::record($category)['version'], $input['version']), 409,
                    'This designation changed on the server. Review the latest designation online before retrying.');
            }
            if ($action === 'delete') {
                $record = ['id' => $category->id, 'name' => $category->name, 'deleted' => true];
                $category->delete();
            } else {
                $locations = Category::normalizeBusinessLocationIds($input['business_location'] ?? []);
                $permitted = $actor->permitted_locations();
                foreach ($locations as $id) {
                    abort_unless(BusinessLocation::where('business_id', $actor->business_id)->whereKey($id)->exists(), 422,
                        'Select locations belonging to this business.');
                    abort_unless($permitted === 'all' || in_array($id, $permitted), 403, 'This business location is not available to your account.');
                }
                $data = ['name' => trim($input['name']), 'short_code' => $input['short_code'] ?? null,
                    'description' => $input['description'] ?? null, 'business_location' => $locations ?: null, 'parent_id' => 0];
                if ($category) $category->update($data);
                else $category = Category::create($data + ['business_id' => $actor->business_id,
                    'created_by' => $actor->id, 'category_type' => 'hrm_designation']);
                $record = OfflineCategories::record($category->fresh());
            }
            $result = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => $record];
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id,
                'operation_id' => $input['operationId'], 'fingerprint' => $hash, 'result' => $result]);
            return $result;
        }, 3);
    }
}

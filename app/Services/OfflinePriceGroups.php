<?php

namespace App\Services;

use App\Business;
use App\OfflineOperation;
use App\SellingPriceGroup;
use App\Utils\ModuleUtil;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

class OfflinePriceGroups
{
    public static function record(SellingPriceGroup $group): array
    {
        return ['id' => $group->id, 'name' => $group->name, 'description' => $group->description,
            'is_active' => (bool) $group->is_active,
            'version' => hash('sha256', json_encode(Arr::sortRecursive($group->getAttributes()), JSON_THROW_ON_ERROR))];
    }

    public function synchronize($actor, array $input): array
    {
        $action = substr($input['type'], strlen('priceGroup.'));
        // Match the existing controller: update needs product.update, other group actions need product.create.
        abort_unless($actor->can($action === 'update' ? 'product.update' : 'product.create'), 403, 'You no longer have permission for this price group action.');
        $modules = app(ModuleUtil::class);
        abort_if($modules->notAllowedInDemo(), 403, 'This operation is unavailable in demo mode.');
        return DB::transaction(function () use ($actor, $input, $action, $modules) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $hash = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $previous = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('operation_id', $input['operationId'])->first();
            if ($previous) {
                abort_unless(hash_equals($previous->fingerprint, $hash), 409, 'This operation ID belongs to different information.');
                return $previous->result;
            }
            abort_unless($modules->isSubscribed($actor->business_id), 403, 'An active subscription is required.');
            if ($action === 'create') {
                $group = SellingPriceGroup::create(['business_id' => $actor->business_id, 'name' => trim($input['name']),
                    'description' => $input['description'] ?? null, 'is_active' => $input['is_active'] ?? true]);
                Permission::findOrCreate('selling_price_group.'.$group->id, 'web');
            } else {
                $group = SellingPriceGroup::where('business_id', $actor->business_id)->whereKey($input['targetId'])->lockForUpdate()->firstOrFail();
                abort_unless(hash_equals(self::record($group)['version'], $input['version']), 409,
                    'This selling price group changed on the server. Your offline request remains saved; review the current group online.');
                if ($action === 'delete') {
                    $record = ['id' => $group->id, 'name' => $group->name, 'deleted' => true];
                    $group->delete(); // Preserve the existing soft-delete behavior, group prices and permission history.
                } else {
                    if ($action === 'update') {
                        $group->name = trim($input['name']); $group->description = $input['description'] ?? null;
                    }
                    if (array_key_exists('is_active', $input)) {
                        if ((bool) $group->is_active !== (bool) $input['is_active']) abort_unless($actor->can('product.create'), 403, 'Status changes require product.create permission.');
                        $group->is_active = $input['is_active'];
                    }
                    $group->save();
                }
            }
            $record = $record ?? self::record($group->fresh());
            $result = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => $record];
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id,
                'operation_id' => $input['operationId'], 'fingerprint' => $hash, 'result' => $result]);
            return $result;
        }, 3);
    }
}

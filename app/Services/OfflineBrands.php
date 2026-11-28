<?php

namespace App\Services;

use App\Brands;
use App\Business;
use App\OfflineOperation;
use App\Utils\ModuleUtil;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OfflineBrands
{
    public static function record(Brands $brand): array
    {
        return ['id' => $brand->id, 'name' => $brand->name, 'description' => $brand->description,
            'use_for_repair' => (bool) $brand->use_for_repair,
            'version' => hash('sha256', json_encode(Arr::sortRecursive($brand->getAttributes()), JSON_THROW_ON_ERROR))];
    }
    public function synchronize($actor, array $input): array
    {
        $action = substr($input['type'], strlen('brand.'));
        abort_unless($actor->can('brand.'.$action), 403, 'You no longer have permission for this brand operation.');
        $modules = app(ModuleUtil::class); abort_if($modules->notAllowedInDemo(), 403, 'This operation is unavailable in demo mode.');
        return DB::transaction(function () use ($actor, $input, $action, $modules) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $hash = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $previous = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('operation_id', $input['operationId'])->first();
            if ($previous) {
                abort_unless(hash_equals($previous->fingerprint, $hash), 409, 'This operation ID belongs to different information.'); return $previous->result;
            }
            abort_unless($modules->isSubscribed($actor->business_id), 403, 'An active subscription is required.');
            $brand = null;
            if ($action !== 'create') {
                $brand = Brands::where('business_id', $actor->business_id)->whereKey($input['targetId'])->lockForUpdate()->firstOrFail();
                abort_unless(hash_equals(self::record($brand)['version'], $input['version']), 409,
                    'This brand changed on the server. Your offline request remains saved; review the current brand online.');
            }
            if ($action === 'delete') {
                $record = ['id' => $brand->id, 'name' => $brand->name, 'deleted' => true]; $brand->delete();
            } else {
                $data = ['name' => trim($input['name']), 'description' => $input['description'] ?? null];
                if ($modules->isModuleInstalled('Repair')) $data['use_for_repair'] = $input['use_for_repair'] ?? false;
                elseif (array_key_exists('use_for_repair', $input) && (bool) $input['use_for_repair'] !== (bool) $brand?->use_for_repair) {
                    throw ValidationException::withMessages(['use_for_repair' => 'The Repair module is no longer available. Review this setting online.']);
                }
                if ($brand) $brand->update($data);
                else $brand = Brands::create($data + ['business_id' => $actor->business_id, 'created_by' => $actor->id]);
                $record = self::record($brand->fresh());
            }
            $result = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => $record];
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id,
                'operation_id' => $input['operationId'], 'fingerprint' => $hash, 'result' => $result]); return $result;
        }, 3);
    }
}

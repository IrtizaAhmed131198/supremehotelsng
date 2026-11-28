<?php

namespace App\Services;

use App\Business;
use App\OfflineOperation;
use App\Product;
use App\Warranty;
use App\Utils\ModuleUtil;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class OfflineWarranties
{
    public static function record(Warranty $warranty): array
    {
        return ['id' => $warranty->id, 'name' => $warranty->name, 'description' => $warranty->description,
            'duration' => (int) $warranty->duration, 'duration_type' => $warranty->duration_type,
            'version' => hash('sha256', json_encode(Arr::sortRecursive($warranty->getAttributes()), JSON_THROW_ON_ERROR))];
    }
    private function deleteRecord($actor, Warranty $warranty): array
    {
        abort_unless($actor->can('product.delete'), 403, 'Deleting warranties requires product.delete permission.');
        if (Product::where('warranty_id', $warranty->id)->exists() || DB::table('sell_line_warranties')->where('warranty_id', $warranty->id)->exists() ||
            (Schema::hasColumn('transactions', 'repair_warranty_id') && DB::table('transactions')->where('repair_warranty_id', $warranty->id)->exists())) {
            throw ValidationException::withMessages(['warranty' => 'A warranty used by products, sales or repairs cannot be deleted.']);
        }
        $record = ['id' => $warranty->id, 'name' => $warranty->name, 'deleted' => true]; $warranty->delete(); return $record;
    }
    public function deleteOnline($actor, int $id): array
    {
        abort_unless($actor->can('product.delete'), 403);
        return DB::transaction(function () use ($actor, $id) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $warranty = Warranty::where('business_id', $actor->business_id)->whereKey($id)->lockForUpdate()->firstOrFail();
            return $this->deleteRecord($actor, $warranty);
        });
    }
    public function synchronize($actor, array $input): array
    {
        // Existing warranty Add/Edit routes require an authenticated business user, with no separate warranty permission.
        if ($input['type'] === 'warranty.delete') abort_unless($actor->can('product.delete'), 403, 'Deleting warranties requires product.delete permission.');
        $modules = app(ModuleUtil::class); abort_if($modules->notAllowedInDemo(), 403, 'This operation is unavailable in demo mode.');
        return DB::transaction(function () use ($actor, $input, $modules) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $hash = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $previous = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('operation_id', $input['operationId'])->first();
            if ($previous) { abort_unless(hash_equals($previous->fingerprint, $hash), 409, 'This operation ID belongs to different information.'); return $previous->result; }
            abort_unless($modules->isSubscribed($actor->business_id), 403, 'An active subscription is required.');
            $warranty = null;
            if ($input['type'] !== 'warranty.create') {
                $warranty = Warranty::where('business_id', $actor->business_id)->whereKey($input['targetId'])->lockForUpdate()->firstOrFail();
                abort_unless(hash_equals(self::record($warranty)['version'], $input['version']), 409,
                    'This warranty changed on the server. Your offline request remains saved; review the current warranty online.');
            }
            if ($input['type'] === 'warranty.delete') $record = $this->deleteRecord($actor, $warranty);
            else {
                $data = ['name' => trim($input['name']), 'description' => $input['description'] ?? null, 'duration' => $input['duration'], 'duration_type' => $input['duration_type']];
                if ($warranty) $warranty->update($data); else $warranty = Warranty::create($data + ['business_id' => $actor->business_id]);
                $record = self::record($warranty->fresh());
            }
            $result = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => $record];
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id,
                'operation_id' => $input['operationId'], 'fingerprint' => $hash, 'result' => $result]); return $result;
        }, 3);
    }
}

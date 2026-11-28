<?php

namespace App\Services;

use App\Business;
use App\OfflineOperation;
use App\Product;
use App\Unit;
use App\Utils\ModuleUtil;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OfflineUnits
{
    public static function record(Unit $unit): array
    {
        return ['id' => $unit->id, 'actual_name' => $unit->actual_name, 'short_name' => $unit->short_name,
            'allow_decimal' => (bool) $unit->allow_decimal, 'base_unit_id' => $unit->base_unit_id,
            'base_unit_multiplier' => $unit->base_unit_multiplier === null ? null : (float) $unit->base_unit_multiplier,
            'version' => hash('sha256', json_encode(Arr::sortRecursive($unit->getAttributes()), JSON_THROW_ON_ERROR))];
    }
    private function used(Unit $unit): bool
    {
        if (Product::where('unit_id', $unit->id)->orWhere('secondary_unit_id', $unit->id)->exists()) return true;
        // sub_unit_ids is a legacy text column. Decode its arrays without relying on database JSON support.
        foreach (Product::whereNotNull('sub_unit_ids')->select('id', 'sub_unit_ids')->cursor() as $product) {
            if (in_array((string) $unit->id, array_map('strval', (array) $product->sub_unit_ids), true)) return true;
        }
        return false;
    }
    public function synchronize($actor, array $input): array
    {
        $action = substr($input['type'], strlen('unit.'));
        abort_unless($actor->can('unit.'.$action), 403, 'You no longer have permission for this unit operation.');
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
            $unit = null;
            if ($action !== 'create') {
                $unit = Unit::where('business_id', $actor->business_id)->whereKey($input['targetId'])->lockForUpdate()->firstOrFail();
                abort_unless(hash_equals(self::record($unit)['version'], $input['version']), 409,
                    'This unit changed on the server. Your offline request remains saved; review the current unit online.');
            }
            if ($action === 'delete') {
                if ($this->used($unit) || Unit::where('base_unit_id', $unit->id)->exists()) {
                    throw ValidationException::withMessages(['unit' => 'A unit used by products or other units cannot be deleted.']);
                }
                $record = ['id' => $unit->id, 'actual_name' => $unit->actual_name, 'deleted' => true]; $unit->delete();
            } else {
                $base = $input['base_unit_id'] ?? null; $multiplier = $input['base_unit_multiplier'] ?? null;
                if ($base) {
                    $parent = Unit::where('business_id', $actor->business_id)->whereKey($base)->lockForUpdate()->first();
                    if (!$parent || $parent->base_unit_id !== null || ($unit && (int) $base === $unit->id) || !$multiplier || $multiplier <= 0) {
                        throw ValidationException::withMessages(['base_unit_id' => 'Select another available base unit and enter a positive multiplier.']);
                    }
                    if ($unit && Unit::where('base_unit_id', $unit->id)->exists()) {
                        throw ValidationException::withMessages(['base_unit_id' => 'A base unit with dependent units cannot become a sub-unit.']);
                    }
                } else { $base = null; $multiplier = null; }
                if ($unit && $this->used($unit) && ((string) $unit->base_unit_id !== (string) $base || (float) $unit->base_unit_multiplier !== (float) $multiplier)) {
                    throw ValidationException::withMessages(['base_unit_multiplier' => 'Change conversions for a unit already used by products using the online form.']);
                }
                $data = ['actual_name' => trim($input['actual_name']), 'short_name' => trim($input['short_name']),
                    'allow_decimal' => $input['allow_decimal'], 'base_unit_id' => $base, 'base_unit_multiplier' => $multiplier];
                if ($unit) $unit->update($data);
                else $unit = Unit::create($data + ['business_id' => $actor->business_id, 'created_by' => $actor->id]);
                $record = self::record($unit->fresh());
            }
            $result = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => $record];
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id,
                'operation_id' => $input['operationId'], 'fingerprint' => $hash, 'result' => $result]);
            return $result;
        }, 3);
    }
}

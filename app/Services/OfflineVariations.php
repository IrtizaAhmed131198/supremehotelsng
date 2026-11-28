<?php

namespace App\Services;

use App\Business;
use App\OfflineOperation;
use App\ProductVariation;
use App\Variation;
use App\VariationTemplate;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class OfflineVariations
{
    public static function record(VariationTemplate $template): array
    {
        $template->loadMissing('values');
        $values = $template->values->sortBy('id')->values()->map(fn ($value) => ['id' => $value->id, 'name' => $value->name])->all();
        return ['id' => $template->id, 'name' => $template->name, 'values' => $values,
            'used' => ProductVariation::where('variation_template_id', $template->id)->exists(),
            'version' => hash('sha256', json_encode(Arr::sortRecursive([$template->getAttributes(), $values]), JSON_THROW_ON_ERROR))];
    }

    public function synchronize($actor, array $input): array
    {
        $action = substr($input['type'], strlen('variation.'));
        abort_unless($actor->can('product.'.$action), 403, 'You no longer have permission for this variation operation.');
        $modules = app(\App\Utils\ModuleUtil::class);
        abort_if($modules->notAllowedInDemo(), 403, 'This operation is unavailable in demo mode.');
        return DB::transaction(function () use ($actor, $input, $action, $modules) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $hash = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $previous = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('operation_id', $input['operationId'])->first();
            if ($previous) {
                abort_unless(hash_equals($previous->fingerprint, $hash), 409, 'This operation ID was used for different information.');
                return $previous->result;
            }
            abort_unless($modules->isSubscribed($actor->business_id), 403, 'An active subscription is required.');
            $template = null;
            if ($action !== 'create') {
                $template = VariationTemplate::where('business_id', $actor->business_id)->whereKey($input['targetId'])->lockForUpdate()->firstOrFail();
                abort_unless(hash_equals(self::record($template)['version'], $input['version']), 409,
                    'This variation template changed on the server. Your offline request remains saved; review the current template online.');
            }
            if ($action === 'delete') {
                if (ProductVariation::where('variation_template_id', $template->id)->exists() ||
                    Variation::whereIn('variation_value_id', $template->values->pluck('id'))->exists()) {
                    throw ValidationException::withMessages(['template' => 'A variation template used by products cannot be deleted.']);
                }
                $record = ['id' => $template->id, 'name' => $template->name, 'deleted' => true];
                $template->values()->delete(); $template->delete();
            } else {
                $data = Validator::make($input, [
                    'name' => 'required|string|max:191', 'values' => 'required|array|min:1|max:200',
                    'values.*' => 'array:id,name', 'values.*.id' => 'nullable|integer|min:1',
                    'values.*.name' => 'required|string|max:191',
                ])->validate();
                $names = array_map(fn ($value) => mb_strtolower(trim($value['name'])), $data['values']);
                if (count(array_unique($names)) !== count($names) || in_array('', $names, true)) {
                    throw ValidationException::withMessages(['values' => 'Enter non-empty, distinct variation values.']);
                }
                $ids = array_values(array_filter(array_column($data['values'], 'id')));
                if (count(array_unique($ids)) !== count($ids)) throw ValidationException::withMessages(['values' => 'Variation value IDs must be distinct.']);
                if (!$template && $ids) throw ValidationException::withMessages(['values' => 'A new template cannot reuse existing value IDs.']);
                if ($template && array_diff($ids, $template->values->pluck('id')->all())) throw ValidationException::withMessages(['values' => 'These values do not belong to this template.']);
                if (!$template) $template = VariationTemplate::create(['business_id' => $actor->business_id, 'name' => trim($data['name'])]);
                else {
                    $template->update(['name' => trim($data['name'])]);
                    ProductVariation::where('variation_template_id', $template->id)->whereIn('product_id', DB::table('products')->where('business_id', $actor->business_id)->select('id'))->update(['name' => $template->name]);
                    // The existing Edit UI retains saved values. Missing IDs never silently delete them.
                    if (array_diff($template->values->pluck('id')->all(), $ids)) throw ValidationException::withMessages(['values' => 'Keep all existing values when editing.']);
                }
                foreach ($data['values'] as $value) {
                    if (!empty($value['id'])) {
                        $saved = $template->values()->findOrFail($value['id']); $saved->update(['name' => trim($value['name'])]);
                        Variation::where('variation_value_id', $saved->id)->whereHas('product', fn ($q) => $q->where('business_id', $actor->business_id))->update(['name' => $saved->name]);
                    } else $template->values()->create(['name' => trim($value['name'])]);
                }
                $record = self::record($template->fresh('values'));
            }
            $result = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => $record];
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id,
                'operation_id' => $input['operationId'], 'fingerprint' => $hash, 'result' => $result]);
            return $result;
        }, 3);
    }
}

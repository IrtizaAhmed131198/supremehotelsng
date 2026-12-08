<?php

namespace App\Services;

use App\Business;
use App\OfflineOperation;
use App\User;
use App\Utils\ModuleUtil;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Modules\Essentials\Entities\EssentialsUserSalesTarget;
use Modules\Essentials\Http\Controllers\SalesTargetController;

class OfflineHrmSalesTargets
{
    public static function authorize($actor): void
    {
        // Keep exactly the access rule used by the native SalesTargetController.
        abort_unless($actor->can('superadmin') || app(ModuleUtil::class)->hasThePermissionInSubscription($actor->business_id, 'essentials_module') ||
            $actor->can('essentials.access_sales_target'), 403, 'Unauthorized action.');
    }

    public static function record(User $user, $targets = null): array
    {
        $targets = $targets ?? EssentialsUserSalesTarget::where('user_id', $user->id)->orderBy('id')->get();
        $html = view('essentials::sales_targets.sales_target_modal', ['user' => $user, 'sales_targets' => $targets])->render();
        $html = preg_replace('/(<input\b[^>]*name="_token"[^>]*value=")[^"]*(")/i', '$1$2', $html);
        return ['id' => (int) $user->id, 'full_name' => ($user->surname ?? '').' '.($user->first_name ?? '').' '.($user->last_name ?? ''),
            'username' => $user->username, 'email' => $user->email, 'modal' => $html,
            'action' => '<button type="button" data-href="'.action([SalesTargetController::class, 'setSalesTarget'], [$user->id]).'" class="btn btn-xs btn-primary btn-modal" data-container="#set_sales_target_modal"><i class="fas fa-bullseye"></i> '.__('essentials::lang.set_sales_target').'</button>',
            'version' => hash('sha256', json_encode(Arr::sortRecursive($targets->map(fn ($row) => $row->getAttributes())->all()), JSON_THROW_ON_ERROR))];
    }

    public static function bundle($actor): array
    {
        self::authorize($actor);
        $users = User::where('business_id', $actor->business_id)->user()->where('allow_login', 1)->orderBy('id')->get();
        $targets = EssentialsUserSalesTarget::whereIn('user_id', $users->pluck('id'))->orderBy('id')->get()->groupBy('user_id');
        return ['records' => $users->map(fn ($user) => self::record($user, $targets->get($user->id, collect())))->all(),
            'currency' => Arr::only(session('currency', []), ['thousand_separator', 'decimal_separator'])];
    }

    public function synchronize(Request $request, array $input): array
    {
        $actor = $request->user(); self::authorize($actor);
        return DB::transaction(function () use ($request, $actor, $input) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $hash = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $previous = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('operation_id', $input['operationId'])->first();
            if ($previous) {
                abort_unless(hash_equals($previous->fingerprint, $hash), 409, 'This operation ID belongs to different information.');
                return $previous->result;
            }
            $user = User::where('business_id', $actor->business_id)->user()->where('allow_login', 1)->whereKey($input['targetId'])->lockForUpdate()->firstOrFail();
            $targets = EssentialsUserSalesTarget::where('user_id', $user->id)->orderBy('id')->lockForUpdate()->get();
            abort_unless(hash_equals(self::record($user, $targets)['version'], $input['version']), 409,
                'These sales targets changed on the server. Your offline changes remain saved; review the current targets online.');
            abort_unless(Arr::sort($input['currency']) === Arr::sort(Arr::only(session('currency', []), ['thousand_separator', 'decimal_separator'])), 409,
                'The number format changed. Review your saved targets before synchronizing.');
            foreach (array_keys($input['form']['edit_target'] ?? []) as $id) {
                abort_unless($targets->contains('id', $id), 422, 'An edited sales range is not available for this user.');
            }
            $form = $input['form'] + ['edit_target' => [], 'sales_amount_start' => [], 'sales_amount_end' => [], 'commission' => []];
            abort_unless(count($form['sales_amount_start']) === count($form['sales_amount_end']) && count($form['sales_amount_start']) === count($form['commission']), 422, 'Complete each sales range.');
            $form['user_id'] = $user->id;
            // Invoke the original save method, including num_uf, blank-row handling, updates and removals.
            $native = $request->duplicate($request->query->all(), $form);
            $native->setJson(new \Symfony\Component\HttpFoundation\InputBag($form));
            OfflinePos::invoke($native, fn () => app(SalesTargetController::class)->saveSalesTarget($native));
            $status = session('status');
            abort_unless(($status['success'] ?? false) === true, 422, $status['msg'] ?? 'The native sales target save failed.');
            $record = self::record($user);
            $result = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => $record];
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id,
                'operation_id' => $input['operationId'], 'fingerprint' => $hash, 'result' => $result]);
            return $result;
        }, 3);
    }
}

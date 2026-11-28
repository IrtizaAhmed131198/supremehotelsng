<?php

namespace App\Services;

use App\Business;
use App\BusinessLocation;
use App\Contact;
use App\Events\UserCreatedOrModified;
use App\OfflineOperation;
use App\User;
use App\Utils\ModuleUtil;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class OfflineUsers
{
    public function __construct(private ModuleUtil $modules, private OfflineUserCipher $cipher) {}

    public static function version(User $user): string
    {
        $user->loadMissing(['roles', 'permissions', 'contactAccess']);
        return hash('sha256', json_encode(Arr::sortRecursive([
            $user->getAttributes(), $user->roles->sortBy('id')->values()->pluck('id')->all(),
            $user->permissions->sortBy('id')->values()->pluck('name')->all(),
            $user->contactAccess->sortBy('id')->values()->pluck('id')->all(),
        ]), JSON_THROW_ON_ERROR));
    }

    public function synchronize($actor, array $input): array
    {
        $type = $input['type'];
        abort_unless($actor->can($type), 403, 'You no longer have permission for this user operation.');
        abort_if($this->modules->notAllowedInDemo(), 403, 'This operation is unavailable in demo mode.');
        return DB::transaction(function () use ($actor, $input, $type) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $hash = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $previous = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)
                ->where('operation_id', $input['operationId'])->first();
            if ($previous) {
                abort_unless(hash_equals($previous->fingerprint, $hash), 409, 'This operation ID already belongs to different information.');
                return $previous->result;
            }
            abort_unless($this->modules->isSubscribed($actor->business_id), 403, 'An active subscription is required.');
            $target = null;
            if ($type !== 'user.create') {
                $target = User::where('business_id', $actor->business_id)->user()->where('is_cmmsn_agnt', 0)
                    ->whereKey($input['targetId'])->lockForUpdate()->firstOrFail();
                abort_unless(hash_equals(self::version($target), $input['version']), 409,
                    'This user changed on the server. Your request remains saved. Reopen the current user online and review your changes.');
            }
            if ($type === 'user.delete') {
                abort_if((int) $target->id === (int) $actor->id, 422, 'You cannot delete your own signed-in account.');
                $this->protectAdmin($target, true);
                $record = ['id' => $target->id, 'name' => $target->user_full_name, 'deleted' => true];
                $this->modules->activityLog($target, 'deleted', null, ['name' => $target->user_full_name, 'id' => $target->id]);
                $target->delete();
                event(new UserCreatedOrModified($target, 'deleted'));
            } else {
                if (!$target) abort_unless($this->modules->isQuotaAvailable('users', $actor->business_id), 403, 'The user limit has been reached.');
                $data = $this->validateForm($actor, $this->cipher->decrypt($input['form']), $target);
                $request = Request::create('/users', 'POST', $data);
                $request->setLaravelSession(request()->session());
                if (!$target) {
                    if (!empty($data['dob'])) $request['dob'] = $this->modules->uf_date($data['dob']);
                    $request['cmmsn_percent'] = $this->modules->num_uf($data['cmmsn_percent'] ?? 0);
                    $request['max_sales_discount_percent'] = isset($data['max_sales_discount_percent']) ? $this->modules->num_uf($data['max_sales_discount_percent']) : null;
                    $target = $this->modules->createUser($request);
                    abort_unless($target instanceof User, 422, 'Unable to create this user.');
                    event(new UserCreatedOrModified($target, 'added'));
                } else {
                    $request->attributes->set('offline_user_sync', true);
                    $target = app(\App\Http\Controllers\ManageUserController::class)->update($request, $target->id);
                }
                $target = $target->fresh();
                $record = ['id' => $target->id, 'name' => $target->user_full_name, 'version' => self::version($target), 'form' => OfflineWorkspace::userForm($target)];
            }
            $result = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => $record];
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id,
                'operation_id' => $input['operationId'], 'fingerprint' => $hash, 'result' => $result]);
            return $result;
        }, 3);
    }

    private function protectAdmin(User $target, bool $removing): void
    {
        if ($removing && $target->hasRole('Admin#'.$target->business_id) &&
            User::where('business_id', $target->business_id)->role('Admin#'.$target->business_id)->where('status', 'active')->where('allow_login', 1)->count() <= 1) {
            throw ValidationException::withMessages(['role' => 'The last active administrator cannot be deleted, disabled or demoted.']);
        }
    }

    private function validateForm($actor, array $data, ?User $target): array
    {
        $allowed = explode(',', 'surname,first_name,last_name,email,allow_login,username,password,confirm_password,role,is_active,is_enable_service_staff_pin,service_staff_pin,access_all_locations,location_permissions,selected_contacts,selected_contact_ids,referral_code,cmmsn_percent,max_sales_discount_percent,dob,gender,marital_status,blood_group,contact_number,alt_number,family_number,fb_link,twitter_link,social_media_1,social_media_2,custom_field_1,custom_field_2,custom_field_3,custom_field_4,guardian_name,id_proof_name,id_proof_number,permanent_address,current_address,bank_details');
        foreach (array_keys($data) as $key) if (!in_array($key, $allowed, true)) {
            throw ValidationException::withMessages([$key => 'The '.$key.' field requires an online save. Your queued user request has been retained.']);
        }
        $rules = array_fill_keys($allowed, 'nullable|string|max:2000');
        $rules = array_merge($rules, [
            'first_name' => 'required|string|max:255', 'last_name' => 'nullable|string|max:255',
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($target?->id)],
            'role' => ['required', 'integer', Rule::exists('roles', 'id')->where('business_id', $actor->business_id)->where('guard_name', 'web')],
            'password' => [!$target && !empty($data['allow_login']) ? 'required' : 'nullable', 'string', 'min:5', 'max:128'],
            'confirm_password' => 'nullable|same:password',
            'location_permissions' => 'sometimes|array', 'location_permissions.*' => 'string|regex:/^location\.\d+$/',
            'selected_contact_ids' => 'sometimes|array', 'selected_contact_ids.*' => ['integer', Rule::exists('contacts', 'id')->where('business_id', $actor->business_id)],
            'bank_details' => 'sometimes|array:account_holder_name,account_number,bank_name,bank_code,branch,tax_payer_id',
            'bank_details.*' => 'nullable|string|max:255',
            'is_active' => 'nullable|in:active,inactive', 'allow_login' => 'nullable|in:1', 'selected_contacts' => 'nullable|in:1',
            'access_all_locations' => 'nullable|in:access_all_locations', 'is_enable_service_staff_pin' => 'nullable|in:1',
            'service_staff_pin' => 'nullable|string|min:4|max:32',
            'referral_code' => ['nullable', 'string', 'max:50', Rule::unique('users')->ignore($target?->id)],
        ]);
        $data = Validator::make($data, $rules)->validate();
        if (!empty($data['is_active'])) $data['is_active'] = 'active';
        if (!empty($data['allow_login']) && (!$target || !$target->allow_login) && empty($data['password'])) {
            throw ValidationException::withMessages(['password' => 'A password is required when enabling login.']);
        }
        if (!empty($data['is_enable_service_staff_pin']) && empty($data['service_staff_pin']) && empty($target?->service_staff_pin)) {
            throw ValidationException::withMessages(['service_staff_pin' => 'Enter the service staff PIN.']);
        }
        $role = Role::findOrFail($data['role']);
        if (!$this->modules->is_admin($actor, $actor->business_id) && $role->name === 'Admin#'.$actor->business_id) abort(403, 'Only an administrator can assign the Admin role.');
        if ($target) $this->protectAdmin($target, empty($data['is_active']) || empty($data['allow_login']) || $role->name !== 'Admin#'.$actor->business_id);
        if (!empty($data['username'])) {
            $name = trim($data['username']); $extension = $this->modules->getUsernameExtension();
            if ($extension && !str_ends_with($name, $extension)) $name .= $extension;
            Validator::make(['username' => $name], ['username' => ['string', 'max:191', 'regex:/^[a-zA-Z0-9_.@\-]+$/', Rule::unique('users')->ignore($target?->id)]])->validate();
            // createUser appends the extension; update avoids appending it twice.
            $data['username'] = !$target && $extension ? substr($name, 0, -strlen($extension)) : $name;
        }
        $permitted = $actor->permitted_locations();
        if (!empty($data['access_all_locations']) && $permitted !== 'all') abort(403, 'You cannot grant access to all locations.');
        foreach ($data['location_permissions'] ?? [] as $permission) {
            $id = (int) substr($permission, 9);
            abort_unless(BusinessLocation::where('business_id', $actor->business_id)->whereKey($id)->exists() &&
                ($permitted === 'all' || in_array($id, $permitted)), 403, 'This location is not available.');
        }
        foreach (['cmmsn_percent', 'max_sales_discount_percent'] as $key) {
            if (isset($data[$key]) && $data[$key] !== '') {
                $number = $this->modules->num_uf($data[$key]);
                if (!is_numeric($number) || $number < 0 || $number > 100) throw ValidationException::withMessages([$key => 'Enter a percentage between 0 and 100.']);
            }
        }
        $data['max_sales_discount_percent'] = $data['max_sales_discount_percent'] ?? null;
        return $data;
    }
}

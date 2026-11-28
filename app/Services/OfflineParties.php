<?php

namespace App\Services;

use App\Business;
use App\BusinessLocation;
use App\Contact;
use App\CustomerGroup;
use App\Events\ContactCreatedOrModified;
use App\OfflineOperation;
use App\SellingPriceGroup;
use App\User;
use App\Utils\ContactUtil;
use App\Utils\ModuleUtil;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OfflineParties
{
    public function __construct(private ContactUtil $contacts, private ModuleUtil $modules) {}
    public static function groupRecord(CustomerGroup $group): array
    {
        return array_merge($group->only(['id', 'name', 'amount', 'price_calculation_type', 'selling_price_group_id']),
            ['version' => hash('sha256', json_encode(Arr::sortRecursive($group->getAttributes()), JSON_THROW_ON_ERROR))]);
    }
    public static function contactRecord(Contact $contact, bool $lock = false): array
    {
        $transactions = DB::table('transactions')->where('business_id', $contact->business_id)->where('contact_id', $contact->id)->orderBy('id');
        if ($lock) $transactions->lockForUpdate();
        $transactions = $transactions->get();
        $payments = DB::table('transaction_payments')->whereIn('transaction_id', $transactions->pluck('id'))->orderBy('id');
        if ($lock) $payments->lockForUpdate(); $payments = $payments->get();
        $assigned = $contact->userHavingAccess()->orderBy('users.id')->pluck('users.id')->all();
        return self::contactSnapshot($contact, $transactions, $payments, $assigned);
    }
    public static function contactRecords(array $ids, int $businessId): array
    {
        $contacts = Contact::where('business_id', $businessId)->whereIn('id', $ids)->with('userHavingAccess')->get();
        $transactions = DB::table('transactions')->where('business_id', $businessId)->whereIn('contact_id', $ids)->orderBy('id')->get();
        $payments = DB::table('transaction_payments')->whereIn('transaction_id', $transactions->pluck('id'))->orderBy('id')->get();
        $out = [];
        foreach ($contacts as $contact) {
            $rows = $transactions->where('contact_id', $contact->id)->values();
            $out[$contact->id] = self::contactSnapshot($contact, $rows, $payments->whereIn('transaction_id', $rows->pluck('id'))->values(), $contact->userHavingAccess->sortBy('id')->pluck('id')->all());
        }
        return $out;
    }
    private static function contactSnapshot(Contact $contact, $transactions, $payments, array $assigned): array
    {
        $record = $contact->getAttributes(); unset($record['password'], $record['remember_token']);
        $record['shipping_custom_field_details'] = $contact->shipping_custom_field_details;
        $record['assigned_to_users'] = $assigned;
        $opening = $transactions->where('type', 'opening_balance');
        $record['opening_balance'] = (float) $opening->sum('final_total') - (float) $payments->whereIn('transaction_id', $opening->pluck('id'))->sum(fn ($p) => (!empty($p->is_return) ? -1 : 1) * $p->amount);
        $record['contact_type_radio'] = $contact->contact_type ?: (empty($contact->supplier_business_name) ? 'individual' : 'business');
        $record['version'] = hash('sha256', json_encode(Arr::sortRecursive(['contact' => $contact->getAttributes(), 'assigned' => $assigned,
            'transactions' => $transactions->map(fn ($row) => (array) $row)->all(), 'payments' => $payments->map(fn ($row) => (array) $row)->all()]), JSON_THROW_ON_ERROR));
        return $record;
    }
    private function permission($actor, string $kind, string $action, ?Contact $contact = null): void
    {
        foreach ($kind === 'both' ? ['supplier', 'customer'] : [$kind] as $type) {
            abort_unless(in_array($type, ['supplier', 'customer'], true), 422);
            abort_unless($actor->can($type.'.'.$action) || $actor->can($type.'.view_own'), 403, 'Your contact permissions have changed.');
            if ($contact && (!$actor->can($type.'.view') || $actor->selected_contacts)) {
                abort_unless((int) $contact->created_by === (int) $actor->id || $contact->userHavingAccess()->where('users.id', $actor->id)->exists(), 403, 'This contact is no longer assigned to you.');
            }
        }
        if ($contact?->business_location_id) $this->location($actor, $contact->business_location_id);
    }
    private function location($actor, int $id): void
    {
        $allowed = $actor->permitted_locations();
        abort_unless(BusinessLocation::where('business_id', $actor->business_id)->whereKey($id)->exists() && ($allowed === 'all' || in_array($id, $allowed)), 403, 'This business location is not available.');
    }
    public function synchronize($actor, array $input): array
    {
        $group = str_starts_with($input['type'], 'customerGroup.'); $action = explode('.', $input['type'])[1];
        if ($group) abort_unless($actor->can('customer.'.$action), 403);
        abort_if($this->modules->notAllowedInDemo(), 403);
        return DB::transaction(function () use ($actor, $input, $group, $action) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $hash = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $previous = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('operation_id', $input['operationId'])->first();
            if ($previous) {
                if (!$group) $this->permission($actor, $input['kind'], $action);
                abort_unless(hash_equals($previous->fingerprint, $hash), 409, 'This operation ID belongs to different information.'); return $previous->result;
            }
            abort_unless($this->modules->isSubscribed($actor->business_id), 403, 'An active subscription is required.');
            $target = null;
            if ($action !== 'create') {
                $target = ($group ? CustomerGroup::query() : Contact::query())->where('business_id', $actor->business_id)->whereKey($input['targetId'])->lockForUpdate()->firstOrFail();
                if (!$group) { abort_unless(in_array($input['kind'], [$target->type, 'both'], true) || $target->type === 'both', 403); $this->permission($actor, $target->type, $action, $target); }
                $record = $group ? self::groupRecord($target) : self::contactRecord($target, true);
                abort_unless(hash_equals($record['version'], $input['version']), 409, 'This record or its transactions changed on the server. Your offline request remains saved.');
            }
            if ($group) $record = $this->groupWrite($actor, $action, $target, $input['form'] ?? []);
            else $record = $this->contactWrite($actor, $action, $target, $input['form'] ?? [], $input['kind']);
            $result = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => $record];
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id, 'operation_id' => $input['operationId'], 'fingerprint' => $hash, 'result' => $result]); return $result;
        }, 3);
    }
    private function groupWrite($actor, string $action, ?CustomerGroup $group, array $form): array
    {
        if ($action === 'delete') {
            if (Contact::where('customer_group_id', $group->id)->exists()) throw ValidationException::withMessages(['group' => 'This customer group is assigned to contacts and cannot be deleted.']);
            $record = ['id' => $group->id, 'name' => $group->name, 'deleted' => true]; $group->delete(); return $record;
        }
        $data = Validator::make($form, ['name' => 'required|string|max:191', 'amount' => 'required|numeric|min:-100|max:1000000',
            'price_calculation_type' => ['required', Rule::in(['percentage', 'selling_price_group'])], 'selling_price_group_id' => 'nullable|integer|min:1'])->validate();
        if ($data['price_calculation_type'] === 'selling_price_group') {
            $price = SellingPriceGroup::where('business_id', $actor->business_id)->active()->find($data['selling_price_group_id'] ?? 0);
            if (!$price) throw ValidationException::withMessages(['selling_price_group_id' => 'Select an active selling price group for this business.']);
            abort_unless($actor->can('selling_price_group.'.$price->id), 403); $data['amount'] = 0;
        } else $data['selling_price_group_id'] = null;
        if ($group) $group->update($data); else $group = CustomerGroup::create($data + ['business_id' => $actor->business_id, 'created_by' => $actor->id]);
        return self::groupRecord($group->fresh());
    }
    private function contactWrite($actor, string $action, ?Contact $contact, array $form, string $kind): array
    {
        if ($action === 'delete') {
            abort_if($contact->is_default, 422, 'The default contact cannot be deleted.');
            if (DB::table('transactions')->where('business_id', $actor->business_id)->where('contact_id', $contact->id)->exists()) throw ValidationException::withMessages(['contact' => 'This contact has transactions and cannot be deleted.']);
            $record = ['id' => $contact->id, 'name' => $contact->name, 'type' => $contact->type, 'deleted' => true];
            $this->contacts->activityLog($contact, 'contact_deleted', ['id' => $contact->id, 'name' => $contact->name]);
            User::where('business_id', $actor->business_id)->where('crm_contact_id', $contact->id)->update(['allow_login' => 0]); $contact->delete();
            event(new ContactCreatedOrModified($contact, 'deleted')); return $record;
        }
        $allowed = explode(',', 'type,supplier_business_name,prefix,first_name,middle_name,last_name,tax_number,pay_term_number,pay_term_type,mobile,landline,alternate_number,city,state,country,address_line_1,address_line_2,customer_group_id,zip_code,contact_id,email,shipping_address,position,dob,shipping_custom_field_details,assigned_to_users,business_location_id,contact_type_radio,credit_limit,opening_balance,is_export');
        foreach (range(1, 10) as $i) $allowed[] = 'custom_field'.$i; foreach (range(1, 6) as $i) $allowed[] = 'export_custom_field_'.$i;
        foreach ($form as $key => $value) if (!in_array($key, $allowed, true)) {
            if ($value === null || $value === '' || $value === []) { unset($form[$key]); continue; }
            throw ValidationException::withMessages([$key => 'The '.$key.' module field requires an online save.']);
        }
        $rules = array_fill_keys($allowed, 'nullable|string|max:255');
        $rules = array_merge($rules, ['type' => ['required', Rule::in(['supplier', 'customer', 'both'])], 'mobile' => 'required|string|max:50',
            'contact_type_radio' => ['required', Rule::in(['individual', 'business'])], 'first_name' => 'required_if:contact_type_radio,individual|nullable|string|max:100',
            'supplier_business_name' => 'required_if:contact_type_radio,business|nullable|string|max:255', 'email' => 'nullable|email|max:255',
            'contact_id' => ['nullable', 'string', 'max:100', Rule::unique('contacts')->where('business_id', $actor->business_id)->ignore($contact?->id)],
            'customer_group_id' => ['nullable', 'integer', Rule::exists('customer_groups', 'id')->where('business_id', $actor->business_id)],
            'business_location_id' => 'nullable|integer|min:1', 'pay_term_number' => 'nullable|integer|min:0|max:99999', 'pay_term_type' => ['nullable', Rule::in(['days', 'months'])],
            'credit_limit' => 'nullable|numeric|min:0|max:9999999999.9999', 'opening_balance' => 'required|numeric|min:-9999999999.9999|max:9999999999.9999',
            'dob' => 'nullable|date_format:Y-m-d', 'is_export' => 'sometimes|boolean', 'assigned_to_users' => 'sometimes|array',
            'assigned_to_users.*' => ['integer', Rule::exists('users', 'id')->where('business_id', $actor->business_id)->whereNull('deleted_at')],
            'shipping_custom_field_details' => 'sometimes|nullable|array:shipping_custom_field_1,shipping_custom_field_2,shipping_custom_field_3,shipping_custom_field_4,shipping_custom_field_5',
            'shipping_custom_field_details.*' => 'nullable|string|max:255']);
        $data = Validator::make($form, $rules)->validate(); $this->permission($actor, $data['type'], $action, $contact);
        if ($data['type'] !== $kind && $data['type'] !== 'both' && $kind !== 'both') abort(422, 'The selected contact type does not match this list.');
        if (!empty($data['business_location_id'])) $this->location($actor, $data['business_location_id']);
        $data['contact_type'] = $data['contact_type_radio']; unset($data['contact_type_radio']);
        $data['name'] = trim(implode(' ', array_filter(Arr::only($data, ['prefix', 'first_name', 'middle_name', 'last_name']))));
        if (!$data['name']) $data['name'] = $data['supplier_business_name'];
        $assigned = $data['assigned_to_users'] ?? null; unset($data['assigned_to_users']);
        $data['business_location_id'] = $data['business_location_id'] ?? null; $data['customer_group_id'] = $data['customer_group_id'] ?? null;
        if ($contact) $output = $this->contacts->updateContact($data, $contact->id, $actor->business_id);
        else $output = $this->contacts->createNewContact($data + ['business_id' => $actor->business_id, 'created_by' => $actor->id, 'contact_status' => 'active']);
        if (empty($output['success']) || !($output['data'] ?? null) instanceof Contact) throw ValidationException::withMessages(['contact' => 'The contact could not be saved.']);
        $contact = $output['data']; if ($assigned !== null) $contact->userHavingAccess()->sync($assigned);
        if (Contact::withTrashed()->where('business_id', $actor->business_id)->where('contact_id', $contact->contact_id)->where('id', '!=', $contact->id)->exists()) throw ValidationException::withMessages(['contact_id' => 'This contact ID is already in use.']);
        event(new ContactCreatedOrModified($contact, $action === 'create' ? 'added' : 'updated'));
        if ($action === 'create') $this->modules->getModuleData('after_contact_saved', ['contact' => $contact, 'input' => $form]);
        $this->contacts->activityLog($contact, $action === 'create' ? 'added' : 'edited'); return self::contactRecord($contact->fresh());
    }
}

<?php

namespace App\Http\Controllers;

use App\Services\OfflineCatalogue;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OfflineCatalogueController extends Controller
{
    public function __construct(private OfflineCatalogue $catalogue)
    {
    }

    private function user(Request $request)
    {
        $user = $request->user();
        abort_unless($user->status === 'active' && $user->allow_login && $user->business?->is_active, 403);
        // Bind every download/write to the identity that owns the device queue.
        abort_unless((string) $user->id === $request->header('X-Offline-User') &&
            (string) $user->business_id === $request->header('X-Offline-Business'), 403, 'The signed-in account changed. Reload the application.');
        return $user;
    }

    private function json(array $data)
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }

    public function references(Request $request)
    {
        return $this->json($this->catalogue->references($this->user($request)));
    }

    public function download(Request $request, string $kind)
    {
        $user = $this->user($request);
        $data = $request->validate([
            'location_id' => 'required|integer|min:1', 'after' => 'sometimes|integer|min:0',
            'upper' => 'sometimes|integer|min:0', 'contact_type' => ['sometimes', Rule::in(['customer', 'supplier'])],
        ]);
        if ($kind === 'products') {
            $query = $this->catalogue->productQuery($user, $data['location_id']);
        } else {
            $query = $this->catalogue->contactQuery($user, $data['location_id'], $data['contact_type'] ?? 'customer');
        }
        $upper = isset($data['upper']) ? $data['upper'] : (int) (clone $query)->max('id');
        $query->where('id', '>', $data['after'] ?? 0)->where('id', '<=', $upper)->orderBy('id');
        if ($kind === 'products') {
            $query->with(['variations.variation_location_details' => fn ($q) => $q->where('location_id', $data['location_id'])]);
            $rows = $query->limit(201)->get(['id', 'name', 'sku', 'type', 'unit_id', 'brand_id', 'category_id', 'tax', 'enable_stock', 'product_description']);
            $records = $rows->take(200)->map(fn ($product) => array_merge($product->only([
                'id', 'name', 'sku', 'type', 'unit_id', 'brand_id', 'category_id', 'tax', 'enable_stock',
            ]), [
                'description' => strip_tags($product->product_description ?? ''),
                'variations' => $product->variations->map(fn ($v) => [
                    'id' => $v->id, 'name' => $v->name, 'sku' => $v->sub_sku,
                    'price' => $v->sell_price_inc_tax, 'stock' => $v->variation_location_details->sum('qty_available'),
                ])->values(),
            ]));
        } else {
            $rows = $query->limit(201)->get(['id', 'name', 'type', 'contact_id', 'mobile', 'email', 'supplier_business_name', 'address_line_1', 'city', 'customer_group_id']);
            $records = $rows->take(200)->map(fn ($contact) => $contact->only([
                'id', 'name', 'type', 'contact_id', 'mobile', 'email', 'supplier_business_name', 'address_line_1', 'city', 'customer_group_id',
            ]));
        }
        return $this->json([
            'records' => $records->values(), 'upper' => $upper, 'hasMore' => $rows->count() > 200,
            'next' => $records->isEmpty() ? (int) ($data['after'] ?? 0) : (int) $records->last()['id'],
        ]);
    }

    public function synchronize(Request $request)
    {
        $user = $this->user($request);
        $product = in_array($request->input('type'), ['product.create', 'product.update'], true);
        $fields = $product ? 'name,sku,unit_id,brand_id,category_id,sub_category_id,tax_id,selling_price,enable_stock,purchase_price,description,alert_quantity,barcode_type,tax_type,barcode,extras'
            : 'type,first_name,last_name,mobile,email,supplier_business_name,contact_id,customer_group_id,address_line_1,city';
        if ($request->input('type') === 'product.update') $fields .= ',product_id,version';
        if ($request->input('type') === 'product.delete') $fields = 'product_id,version,name';
        $input = $request->validate([
            'operationId' => 'required|uuid', 'type' => ['required', Rule::in(['product.create', 'product.update', 'product.delete', 'contact.create'])],
            'locationId' => 'required|integer|min:1', 'payload' => 'required|array:'.$fields,
            'payload.product_id' => 'required_if:type,product.update,product.delete|integer|min:1',
            'payload.version' => 'required_if:type,product.update,product.delete|string|size:64',
            'payload.name' => 'sometimes|nullable|string|max:255',
        ]);
        return $this->json($this->catalogue->synchronize($user, $input));
    }
}

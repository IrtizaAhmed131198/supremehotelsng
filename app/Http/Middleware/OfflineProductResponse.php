<?php

namespace App\Http\Middleware;

use Closure;

class OfflineProductResponse
{
    public function handle($request, Closure $next)
    {
        $userRead = preg_match('~^(?:(?:users|inventory-requests|pos|sells|sales-order)(?:/create|/\d+(?:/edit)?)?|reports/staff-referral-bonus-details/\d+|(?:discount|variation-templates|selling-price-group|units|brands|warranties|customer-group)(?:/create|/\d+/edit)?)$~', $request->path()) ||
            (preg_match('~^contacts(?:/create|/\d+/edit)?$~', $request->path()) && (in_array($request->input('type'), ['supplier', 'customer'], true) || $request->path() !== 'contacts'));
        if ($userRead && str_starts_with($request->path(), 'reports/')) abort_unless($request->user()?->can('user.view'), 403);
        $response = $next($request);
        $categoryRead = in_array(($request->input('type') ?? $request->input('category_type') ?? 'product'), ['product', 'hrm_department', 'hrm_designation'], true) &&
            preg_match('~^taxonomies(?:/create|/\d+/edit)?$~', $request->path());
        if ($request->isMethod('GET') && $request->user() &&
            ($userRead || $request->path() === 'hrm/sales-target' || in_array($request->path(), ['sells/drafts', 'sells/quotations'], true) || $categoryRead || in_array($request->path(), ['contacts/customers', 'purchases/get_products'], true) || preg_match('~^sells/pos/get_product_row/(?:\d+|null)/\d+$~', $request->path()) || preg_match('~^products(?:/create|/quick_add|/view/\d+|/\d+(?:/edit)?)?$~', $request->path())) && $response->isSuccessful()) {
            $response->headers->set('X-Offline-User', (string) $request->user()->id);
            $response->headers->set('X-Offline-Business', (string) $request->user()->business_id);
            $response->headers->set('Cache-Control', 'private, no-store');
        }
        return $response;
    }
}

<?php
namespace App\Http\Controllers;

use App\Services\OfflineWorkspace;
use Illuminate\Http\Request;

class OfflineWorkspaceController extends Controller
{
    private function actor(Request $request)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active &&
            (string) $actor->id === $request->header('X-Offline-User') && (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        return $actor;
    }
    public function templates(Request $request, OfflineWorkspace $workspace)
    {
        $actor = $this->actor($request); $revision = $workspace->revision($actor);
        return response()->json($workspace->templates($request, $revision))->header('Cache-Control', 'private, no-store');
    }
    public function state(Request $request, OfflineWorkspace $workspace)
    {
        $this->actor($request);
        $data = $request->validate(['cursors' => 'required|array|max:20', 'cursors.*' => 'integer|min:0|max:100000', 'known' => 'sometimes|array|max:20',
            'known.*' => 'array|max:100000', 'known.*.*' => 'string|size:64']);
        abort_if(array_diff(array_keys($data['cursors']), array_keys($workspace->modules($request->user()))), 403, 'Offline module permissions changed.');
        return response()->json(['modules' => $workspace->batch($request, $data['cursors'], $data['known'] ?? [])])->header('Cache-Control', 'private, no-store');
    }
}

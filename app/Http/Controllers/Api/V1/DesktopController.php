<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Desktop\RequestDispatcher;
use App\Services\Desktop\SnapshotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Synchronisation des applications desktop.
 *
 * - pull    : copie des données vers la base locale de l'application ;
 * - request : exécute une action du site (routes /admin/*) au nom de l'utilisateur.
 *             Les opérations saisies hors ligne passent donc par les mêmes contrôleurs,
 *             validations et droits que le site.
 */
class DesktopController extends Controller
{
    public function pull(Request $request, SnapshotService $snapshots): JsonResponse
    {
        $request->validate(['since' => 'nullable|date_format:Y-m-d H:i:s']);

        return response()->json($snapshots->pull($request->user(), $request->input('since')));
    }

    public function ids(Request $request, SnapshotService $snapshots): JsonResponse
    {
        $data = $request->validate(['tables' => 'required|array', 'tables.*' => 'string']);

        return response()->json($snapshots->ids($request->user(), $data['tables']));
    }

    public function request(Request $request, RequestDispatcher $dispatcher, SnapshotService $snapshots)
    {
        $data = $request->validate([
            'op_id'  => 'nullable|uuid',
            'method' => 'required|in:GET,POST,PUT,DELETE',
            'path'   => ['required', 'string', 'max:2048', 'regex:#^/admin/#'],
            'data'   => 'nullable|array',
            'files'  => 'nullable|array',
            'since'  => 'nullable|date_format:Y-m-d H:i:s',
        ]);

        $user   = $request->user();
        $result = $dispatcher->handle(
            $user,
            $data['method'],
            $data['path'],
            $data['data'] ?? [],
            $data['files'] ?? [],
            $data['op_id'] ?? null
        );

        // Documents (PDF, Excel) : renvoyés tels quels
        if (isset($result['binary'])) {
            return $result['binary'];
        }

        if ($data['method'] !== 'GET' && $request->filled('since')) {
            $result['sync'] = $snapshots->pull($user, $data['since']);
        }

        return response()->json($result);
    }
}

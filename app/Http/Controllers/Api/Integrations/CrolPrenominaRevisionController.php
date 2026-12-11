<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use App\Services\Integrations\Crol\CrolPrenominaRevisionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CrolPrenominaRevisionController extends Controller
{
    public function show(Request $request, int $periodo, CrolPrenominaRevisionService $revision): JsonResponse
    {
        $admin = $request->user();
        abort_unless($admin instanceof AdministradorAuth && $admin->tokenCan('admin:session') && (int) ($admin->currentAccessToken()?->id ?? 0) > 0, 403);
        return response()->json(['status'=>true,'data'=>$revision->revisar($admin, $periodo)])
            ->header('Cache-Control', 'private, no-store');
    }
}

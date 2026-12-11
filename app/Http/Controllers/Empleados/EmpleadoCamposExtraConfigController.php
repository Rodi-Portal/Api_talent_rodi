<?php

declare(strict_types=1);

namespace App\Http\Controllers\Empleados;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class EmpleadoCamposExtraConfigController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $admin = $request->user();

        abort_unless($admin instanceof AdministradorAuth, 403);

        abort_if(
            (int) $admin->status !== 1 ||
            (int) $admin->eliminado !== 0,
            403
        );

        $portalId = (int) $admin->id_portal;

        abort_if($portalId <= 0, 403);

        $portal = DB::connection('portal_main')
            ->table('portal')
            ->where('id', $portalId)
            ->where('status', 1)
            ->where('bloqueado', 0)
            ->first(['id', 'crol']);

        abort_if($portal === null, 403);

        $crolActivo = (int) $portal->crol === 1;

        $campos = [];

        if ($crolActivo) {
            foreach (config('empleados_campos_extra.crol', []) as $nombre => $campo) {
                $campos[] = [
                    'nombre' => $nombre,
                    'label' => $campo['label'],
                    'tipo' => $campo['tipo'],
                    'catalogo' => $campo['catalogo'] ?? null,
                    'required' => $campo['required'] ?? false,
                ];
            }
        }

        return response()->json([
            'status' => true,
            'data' => [
                'crol_activo' => $crolActivo,
                'campos_crol' => $campos,
            ],
        ]);
    }
}
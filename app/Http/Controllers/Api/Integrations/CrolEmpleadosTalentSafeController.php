<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use App\Services\Integrations\Crol\CrolEmpleadosTalentSafeService;
use App\Services\Integrations\Crol\PortalCrolContextService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CrolEmpleadosTalentSafeController extends Controller
{
    public function index(
        Request $request,
        PortalCrolContextService $portalContext,
        CrolEmpleadosTalentSafeService $service,
    ): JsonResponse {
        $administrador = $request->user();

        abort_unless(
            $administrador instanceof AdministradorAuth,
            403,
            'Se requiere una sesión administrativa.'
        );

        abort_if(
            (int) $administrador->status !== 1 ||
            (int) $administrador->eliminado !== 0,
            403,
            'El administrador no está habilitado.'
        );

        $portalId = (int) $administrador->id_portal;

        abort_if(
            $portalId <= 0,
            403,
            'El administrador no tiene portal.'
        );

        $validated = $request->validate([
            'id_cliente' => ['required', 'integer', 'min:1'],
        ]);

        // Verifica que el portal esté activo y tenga CROL habilitado.
        $portalContext->obtener($portalId);

        // El servicio valida los permisos del administrador sobre el cliente.
        $empleados = $service->listar(
            $administrador,
            (int) $validated['id_cliente']
        );

        return response()->json([
            'status' => true,
            'data' => [
                'portal_id' => $portalId,
                'cliente_id' => (int) $validated['id_cliente'],
                'empleados' => $empleados,
            ],
        ]);
    }
}

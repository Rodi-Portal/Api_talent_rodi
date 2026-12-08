<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use App\Services\Auth\AdminClientScopeService;
use App\Services\Integrations\Crol\PortalCrolContextService;
use App\Services\Integrations\Crol\TalentSafeIntegrationsApiClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final class CrolEmpleadosMetodosPagoController extends Controller
{
    public function __invoke(
        Request $request,
        AdminClientScopeService $scope,
        PortalCrolContextService $portalContext,
        TalentSafeIntegrationsApiClient $integraciones,
    ): JsonResponse {
        $admin = $request->user();
        abort_unless($admin instanceof AdministradorAuth, 403);
        abort_if((int) $admin->status !== 1 || (int) $admin->eliminado !== 0, 403);
        $portalId = (int) $admin->id_portal;
        abort_if($portalId <= 0, 403);

        $v = $request->validate(['id_cliente' => ['required', 'integer', 'min:1']]);
        $clienteIds = $scope->authorizeRequestedClients($admin, [(int) $v['id_cliente']]);
        $clientId = (int) $clienteIds[0];
        $portalContext->obtener($portalId);

        try {
            $respuesta = $integraciones->request(
                method: 'GET',
                path: '/api/internal/crol/empleados/metodos-pago',
                query: ['portal_id' => $portalId, 'client_id' => $clientId],
            );
            if (! $respuesta->successful() || $respuesta->json('status') !== true ||
                ! is_array($respuesta->json('data.metodos_pago'))) {
                return response()->json(['status' => false, 'message' => 'No se pudo consultar el catalogo de metodos de pago CROL.'], 502);
            }
            return response()->json(['status' => true, 'data' => $respuesta->json('data')]);
        } catch (Throwable $e) {
            report($e);
            return response()->json(['status' => false, 'message' => 'No fue posible recuperar los metodos de pago.'], 502);
        }
    }
}

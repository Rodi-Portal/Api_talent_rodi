<?php
namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use App\Services\Integrations\Crol\CrolEmpleadosConciliacionService;
use App\Services\Integrations\Crol\PortalCrolContextService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

class CrolEmpleadosConciliacionController extends Controller
{
    public function index(
        Request $request,
        PortalCrolContextService $portalContext,
        CrolEmpleadosConciliacionService $service,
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

        // Validar que el portal tenga habilitada la integración CROL.
        $portalContext->obtener($portalId);

        try {
            $resultado = $service->consultar(
                $administrador,
                (int) $validated['id_cliente']
            );

            return response()->json([
                'status' => true,
                'data'   => $resultado,
            ]);
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            return response()->json([
                'status'  => false,
                'message' => $e->getMessage(),
            ], 422);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'status'  => false,
                'message' => 'No fue posible conciliar los empleados.',
            ], 502);
        }
    }
}

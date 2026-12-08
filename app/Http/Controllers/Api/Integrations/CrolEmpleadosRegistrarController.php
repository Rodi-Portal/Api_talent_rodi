<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use App\Models\Empleado;
use App\Services\Auth\AdminClientScopeService;
use App\Services\Integrations\Crol\CrolEmpleadoPayloadBuilder;
use App\Services\Integrations\Crol\PortalCrolContextService;
use App\Services\Integrations\Crol\TalentSafeIntegrationsApiClient;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

final class CrolEmpleadosRegistrarController extends Controller
{
    public function __invoke(
        Request $request,
        AdminClientScopeService $scope,
        PortalCrolContextService $portalContext,
        TalentSafeIntegrationsApiClient $integraciones,
        CrolEmpleadoPayloadBuilder $builder,
    ): JsonResponse {
        $admin = $request->user();
        abort_unless($admin instanceof AdministradorAuth, 403);
        abort_if((int) $admin->status !== 1 || (int) $admin->eliminado !== 0, 403);
        $portalId = (int) $admin->id_portal;
        abort_if($portalId <= 0, 403);

        $datos = $request->validate([
            'id_cliente' => ['required', 'integer', 'min:1'],
            'empleado_id' => ['required', 'integer', 'min:1'],
            'grupo_nomina_id' => ['required', 'integer', 'min:1'],
            'sucursal_nomina_id' => ['required', 'integer', 'min:1'],
            'confirmar' => ['required', 'accepted'],
            'metodo_pago_id' => ['required', 'integer', 'min:1'],
        ]);

        return $this->registrar($admin, $datos, $scope, $portalContext, $integraciones, $builder);
    }

    /** Entrada interna: la huella nunca se toma del cuerpo de la petición pública. */
    public function registrar(
        AdministradorAuth $admin, array $datos, AdminClientScopeService $scope,
        PortalCrolContextService $portalContext, TalentSafeIntegrationsApiClient $integraciones,
        CrolEmpleadoPayloadBuilder $builder, ?string $huellaAprobada = null,
    ): JsonResponse {
        $portalId = (int) $admin->id_portal;
        $clientId = (int) $datos['id_cliente'];
        $enviado = false;
        try {
            $preparado = $this->preparar($admin, $datos, $scope, $portalContext, $integraciones, $builder);
            if ($huellaAprobada !== null && !hash_equals($huellaAprobada, self::huella($preparado))) {
                return response()->json(['status'=>false,'estado'=>'rechazado_local','message'=>'Los datos cambiaron desde la revisión.'],409);
            }
            $enviado = true;
            // Solo la API de integraciones, nunca el navegador, recibe el payload completo.
            $respuesta = $integraciones->request(
                method: 'POST',
                path: '/api/internal/crol/empleados/registrar',
                json: [
                    'portal_id' => $portalId,
                    'client_id' => $clientId,
                    'talentsafe_employee_id' => (int) $datos['empleado_id'],
                    'mapping_id' => $preparado['mapping_id'],
                    'empleado' => $preparado['empleado'],
                ],
            );

            $resultado = $respuesta->json();
            if (! is_array($resultado)) {
                return response()->json([
                    'status' => false,
                    'estado' => 'incierto',
                    'message' => 'No se pudo interpretar la respuesta de registro. Conciliar antes de reintentar.',
                ], 502);
            }
            return response()->json($resultado, $respuesta->status());
        } catch (AuthorizationException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (RuntimeException $e) {
            return response()->json(['status' => false, 'estado' => $enviado ? 'incierto' : 'rechazado_local', 'message' => $enviado ? 'No se pudo confirmar el registro.' : $e->getMessage()], $enviado ? 502 : 422);
        } catch (Throwable $e) {
            report($e);
            return response()->json([
                'status' => false,
                'estado' => 'incierto',
                'message' => 'No se pudo completar la solicitud. Consultar CROL antes de intentar de nuevo.',
            ], 502);
        }
    }
    /** Prepara exactamente el mismo cuerpo de alta que se utilizará al confirmar. No escribe. */
    public function preparar(
        AdministradorAuth $admin, array $datos, AdminClientScopeService $scope,
        PortalCrolContextService $portalContext, TalentSafeIntegrationsApiClient $integraciones,
        CrolEmpleadoPayloadBuilder $builder,
    ): array {
        abort_if((int) $admin->status !== 1 || (int) $admin->eliminado !== 0 || (int) $admin->id_portal <= 0, 403);
        $portalId = (int) $admin->id_portal;
        $clientIds = $scope->authorizeRequestedClients($admin, [(int) $datos['id_cliente']]);
        $clientId = (int) $clientIds[0];
        $portalContext->obtener($portalId);

        abort_unless($clientId === (int) $datos['id_cliente'], 403);
        $e = Empleado::query()
            ->with(['laborales', 'domicilioEmpleado'])
            ->where('id', (int) $datos['empleado_id'])
            ->where('id_portal', $portalId)
            ->where('id_cliente', $clientId)
            ->where('status', 1)
            ->where('eliminado', 0)
            ->firstOrFail();

        // La prevalidacion es necesaria pero no reemplaza comprobaciones de CROL.
        $repetido = Empleado::query()
            ->where('id_portal', $portalId)
            ->where('id_cliente', $clientId)
            ->where('id', '<>', (int) $e->id)
            ->where('id_empleado', $e->id_empleado)
            ->exists();
        if ($repetido) {
            throw new RuntimeException('Numero de empleado repetido en TalentSafe.');
        }

        $grupoRespuesta = $integraciones->request(
            method: 'GET',
            path: '/api/internal/crol/empleados/grupo-registro',
            query: [
                'portal_id' => $portalId,
                'client_id' => $clientId,
                'grupo_nomina_id' => (int) $datos['grupo_nomina_id'],
                'sucursal_nomina_id' => (int) $datos['sucursal_nomina_id'],
            ],
        );
        if (! $grupoRespuesta->successful() || $grupoRespuesta->json('status') !== true) {
            throw new RuntimeException('No se encontro el grupo de nomina CROL activo.');
        }
        $grupo = $grupoRespuesta->json('data');
        if (! is_array($grupo)) {
            throw new RuntimeException('Respuesta de grupo CROL invalida.');
        }
        $payload = $builder->construir($e, $grupo);
        $payload['empleado']['metodoPago'] = (int) $datos['metodo_pago_id'];

        return ['mapping_id'=>(int)$grupo['id'], 'empleado'=>$payload['empleado']];
    }

    public static function huella(array $preparado): string
    {
        return hash_hmac('sha256', json_encode($preparado, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), (string)config('app.key'));
    }
}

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

final class CrolEmpleadosVistaPreviaController extends Controller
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
            'metodo_pago_id' => ['required', 'integer', 'min:1'],
        ]);

        // No confiar en IDs de cliente ni portal que envie el navegador.
        $clienteIds = $scope->authorizeRequestedClients($admin, [(int) $datos['id_cliente']]);
        $clienteId = (int) $clienteIds[0];
        $portalContext->obtener($portalId);

        try {
            $empleado = Empleado::query()
                ->with(['laborales', 'domicilioEmpleado'])
                ->where('id', (int) $datos['empleado_id'])
                ->where('id_portal', $portalId)
                ->where('id_cliente', $clienteId)
                ->where('status', 1)
                ->where('eliminado', 0)
                ->firstOrFail();

            $respuesta = $integraciones->request(
                method: 'GET',
                path: '/api/internal/crol/empleados/grupo-registro',
                query: [
                    'portal_id' => $portalId,
                    'client_id' => $clienteId,
                    'grupo_nomina_id' => (int) $datos['grupo_nomina_id'],
                    'sucursal_nomina_id' => (int) $datos['sucursal_nomina_id'],
                ],
            );

            if (! $respuesta->successful() || $respuesta->json('status') !== true) {
                throw new RuntimeException('No se pudo validar el grupo de nomina CROL seleccionado.');
            }

            $grupo = $respuesta->json('data');
            if (! is_array($grupo)) {
                throw new RuntimeException('La configuracion del grupo CROL es invalida.');
            }

            // Mismo origen de organizacionId que utiliza el POST externo.
            $respuestaOrganizacion = $integraciones->crolEmpleados($portalId);
            $contextoOrganizacion = $respuestaOrganizacion->json('data');
            $organizacionTexto = is_array($contextoOrganizacion)
                ? trim((string) ($contextoOrganizacion['organization_id'] ?? ''))
                : '';
            if (! $respuestaOrganizacion->successful() ||
                $respuestaOrganizacion->json('status') !== true ||
                ! is_array($contextoOrganizacion) ||
                (int) ($contextoOrganizacion['connection_id'] ?? 0) !== (int) $grupo['integration_connection_id'] ||
                ! preg_match('/^[1-9][0-9]*$/D', $organizacionTexto) ||
                (string) (int) $organizacionTexto !== $organizacionTexto) {
                throw new RuntimeException('No se pudo confirmar la organizacion CROL de este grupo.');
            }

            $payload = $builder->construir($empleado, $grupo);
            $payload = ['organizacionId' => (int) $organizacionTexto] + $payload;
            $payload['empleado']['metodoPago'] = (int) $datos['metodo_pago_id'];

            return response()->json([
                'status' => true,
                'data' => [
                    'talentsafe_employee_id' => (int) $empleado->id,
                    'mapping_id' => (int) $grupo['id'],
                    'connection_id' => (int) $grupo['integration_connection_id'],
                    'payload' => $payload,
                    'enviado_a_crol' => false,
                    'advertencias' => [
                        'Pendiente validar catalogo de puestos en CROL.',
                        'Pendiente conciliacion de duplicados antes del registro.',
                    ],
                ],
            ]);
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            report($e);
            return response()->json([
                'status' => false,
                'message' => 'No fue posible preparar la vista previa del empleado CROL.',
            ], 502);
        }
    }
}

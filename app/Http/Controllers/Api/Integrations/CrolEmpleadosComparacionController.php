<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use App\Models\ClienteTalent;
use App\Models\Empleado;
use App\Services\Auth\AdminClientScopeService;
use App\Services\Integrations\Crol\CrolEmpleadoComparadorService;
use App\Services\Integrations\Crol\CrolEmpleadoComparacionPresenter;
use App\Services\Integrations\Crol\PortalCrolContextService;
use App\Services\Integrations\Crol\TalentSafeIntegrationsApiClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final class CrolEmpleadosComparacionController extends Controller
{
    public function show(
        Request $request,
        AdminClientScopeService $scope,
        PortalCrolContextService $context,
        TalentSafeIntegrationsApiClient $integraciones,
        CrolEmpleadoComparadorService $comparador,
        CrolEmpleadoComparacionPresenter $presentador,
    ): JsonResponse {
        $admin = $request->user();
        abort_unless($admin instanceof AdministradorAuth, 403);
        abort_if((int) $admin->status !== 1 || (int) $admin->eliminado !== 0, 403);
        $portalId = (int) $admin->id_portal;
        abort_if($portalId <= 0, 403);
        $params = $request->validate([
            'id_cliente' => ['required', 'integer', 'min:1'],
            'empleado_id' => ['required', 'integer', 'min:1'],
        ]);
        $clienteId = (int) $params['id_cliente'];
        $scope->authorizeRequestedClients($admin, [$clienteId]);
        $context->obtener($portalId);

        $cliente = ClienteTalent::query()
            ->where('id', $clienteId)->where('id_portal', $portalId)
            ->where('status', 1)->where('eliminado', 0)
            ->first(['id', 'crol_sucursal_nomina_id']);
        abort_unless($cliente, 404, 'Cliente no disponible.');
        $sucursal = (int) $cliente->crol_sucursal_nomina_id;
        abort_if($sucursal <= 0, 409, 'El cliente no tiene una sucursal CROL vinculada.');

        $empleado = Empleado::query()
            ->with(['laborales', 'domicilioEmpleado'])
            ->where('id', (int) $params['empleado_id'])
            ->where('id_portal', $portalId)
            ->where('id_cliente', $clienteId)
            ->where('eliminado', 0)
            ->firstOrFail();

        try {
            $response = $integraciones->crolEmpleadoComparacionBase(
                $portalId, $clienteId, (int) $empleado->id
            );
            $json = $response->json();
            if (!$response->successful() || !is_array($json)
                || ($json['status'] ?? false) !== true
                || !is_array($json['data']['vinculacion'] ?? null)
                || !is_array($json['data']['empleado'] ?? null)) {
                $status = $response->status() === 409 ? 409 : 502;
                return response()->json([
                    'status' => false,
                    'message' => $status === 409
                        ? 'La vinculacion requiere revision antes de comparar.'
                        : 'No fue posible consultar el detalle del empleado en CROL.',
                ], $status)->header('Cache-Control', 'private, no-store');
            }
            $link = $json['data']['vinculacion'];
            $crol = $json['data']['empleado'];
            if ((string) ($link['talentsafe_employee_id'] ?? '') !== (string) $empleado->id
                || (string) ($link['external_payroll_branch_id'] ?? '') !== (string) $sucursal
                || (string) ($link['external_employee_id'] ?? '') !== (string) ($crol['empleadoId'] ?? '')
                || (string) ($crol['sucursalId'] ?? '') !== (string) $sucursal) {
                return response()->json([
                    'status' => false,
                    'message' => 'La vinculacion o sucursal no coincide. Requiere revision.',
                ], 409)->header('Cache-Control', 'private, no-store');
            }
            // El fallo de catalogos no oculta los demas datos del empleado.
            $catalogos = [];
            try {
                $cat = $integraciones->crolEmpleadoCatalogosLaborales($portalId);
                $data = $cat->json('data');
                $conexion = $link['integration_connection_id'] ?? $json['data']['connection_id'] ?? null;
                if ($cat->successful() && $cat->json('status') === true && is_array($data)
                    && (int) ($data['connection_id'] ?? 0) > 0
                    && ($conexion === null || (string) $conexion === (string) $data['connection_id'])) {
                    $catalogos = $data;
                }
            } catch (Throwable $e) {
                logger()->warning('CROL catalogos para comparacion no disponibles', ['tipo' => get_class($e)]);
            }
            return response()->json([
                'status' => true,
                'data' => [
                    'talentsafe_employee_id' => (int) $empleado->id,
                    'external_employee_id' => (string) $link['external_employee_id'],
                    'link_id' => (int) ($link['id'] ?? 0),
                    'comparacion' => $presentador->presentar($comparador->comparar($empleado, $crol, $catalogos)),
                ],
            ])->header('Cache-Control', 'private, no-store');
        } catch (Throwable $e) {
            // Solo clase del error; nunca loggear credenciales ni datos personales.
            logger()->warning('CROL comparacion individual fallo', ['tipo' => get_class($e)]);
            return response()->json([
                'status' => false,
                'message' => 'No fue posible comparar el empleado con CROL.',
            ], 502)->header('Cache-Control', 'private, no-store');
        }
    }
}

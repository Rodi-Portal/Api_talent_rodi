<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use App\Models\ClienteTalent;
use App\Models\Empleado;
use App\Services\Auth\AdminClientScopeService;
use App\Services\Integrations\Crol\CrolEmpleadoCamposNomina;
use App\Services\Integrations\Crol\CrolEmpleadoSyncPreviewService;
use App\Services\Integrations\Crol\PortalCrolContextService;
use App\Services\Integrations\Crol\TalentSafeIntegrationsApiClient;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;
use Throwable;

/** Vista previa + confirmacion sin aceptar valores editables del navegador. */
final class CrolEmpleadosSincronizacionController extends Controller
{
    public function vistaPrevia(
        Request $request,
        AdminClientScopeService $scope,
        PortalCrolContextService $context,
        TalentSafeIntegrationsApiClient $integraciones,
        CrolEmpleadoSyncPreviewService $builder,
    ): JsonResponse {
        $params = $request->validate([
            'id_cliente' => ['required', 'integer', 'min:1'],
            'empleado_id' => ['required', 'integer', 'min:1'],
        ]);
        $admin = $this->admin($request);
        $clienteId = (int) $params['id_cliente'];
        $id = (int) $params['empleado_id'];
        $empleado = $this->empleado($admin, $clienteId, $id, $scope, $context);
        try {
            $remoto = $this->detalleCrol($integraciones, (int) $admin->id_portal, $clienteId, $empleado);
            $preview = $builder->construir($empleado, $remoto['empleado'], $this->catalogos($integraciones, (int) $admin->id_portal, $remoto['vinculacion']));
            $huella = $this->huella($remoto['vinculacion'], $preview);
            $token = Crypt::encryptString(json_encode([
                'v' => 1,
                'admin_id' => (int) $admin->id,
                'portal_id' => (int) $admin->id_portal,
                'client_id' => $clienteId,
                'employee_id' => $id,
                'creado' => time(),
                'huella' => $huella,
            ], JSON_THROW_ON_ERROR));
            return $this->sinCache(response()->json([
                'status' => true,
                'data' => [
                    'talentsafe_employee_id' => $id,
                    'external_employee_id' => (string) $remoto['vinculacion']['external_employee_id'],
                    'propuestas' => $preview['propuestas'],
                    'omitidos' => $preview['omitidos'],
                    'pendientes_mapeo' => $preview['pendientes_mapeo'],
                    'token' => $token,
                    'vence_en_segundos' => 600,
                ],
            ]));
        } catch (DomainException $e) {
            return $this->sinCache(response()->json(['status' => false, 'message' => $e->getMessage()], 409));
        } catch (Throwable $e) {
            logger()->warning('Vista previa sincronizacion CROL fallida', ['tipo' => get_class($e)]);
            return $this->sinCache(response()->json([
                'status' => false, 'message' => 'No fue posible preparar la sincronizacion. Comprueba la vinculacion y el detalle de CROL.',
            ], 502));
        }
    }

    public function confirmar(
        Request $request,
        AdminClientScopeService $scope,
        PortalCrolContextService $context,
        TalentSafeIntegrationsApiClient $integraciones,
        CrolEmpleadoSyncPreviewService $builder,
    ): JsonResponse {
        $params = $request->validate([
            'id_cliente' => ['required', 'integer', 'min:1'],
            'empleado_id' => ['required', 'integer', 'min:1'],
            'token' => ['required', 'string', 'max:10000'],
            'campos' => ['required', 'array', 'min:1', 'max:' . count(CrolEmpleadoCamposNomina::sincronizables())],
            'campos.*' => ['required', 'string', 'max:40'],
        ]);
        $admin = $this->admin($request);
        $clienteId = (int) $params['id_cliente'];
        $id = (int) $params['empleado_id'];
        $camposElegidos = $params['campos'];
        if (!array_is_list($camposElegidos) || count($camposElegidos) !== count(array_unique($camposElegidos))) {
            return $this->sinCache(response()->json(['status' => false, 'message' => 'La seleccion de campos no es valida.'], 422));
        }
        try {
            $firma = json_decode(Crypt::decryptString($params['token']), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return $this->sinCache(response()->json(['status' => false, 'message' => 'Vista previa invalida. Vuelve a comparar.'], 409));
        }
        if (!is_array($firma) || ($firma['v'] ?? null) !== 1
            || ($firma['admin_id'] ?? null) !== (int) $admin->id
            || ($firma['portal_id'] ?? null) !== (int) $admin->id_portal
            || ($firma['client_id'] ?? null) !== $clienteId
            || ($firma['employee_id'] ?? null) !== $id
            || !isset($firma['creado'], $firma['huella']) || !is_int($firma['creado'])
            || $firma['creado'] > time() || time() - $firma['creado'] > 600) {
            return $this->sinCache(response()->json(['status' => false, 'message' => 'Vista previa vencida o no corresponde al usuario. Vuelve a comparar.'], 409));
        }

        $empleado = $this->empleado($admin, $clienteId, $id, $scope, $context);
        $lock = Cache::lock('crol:sync:' . (int) $admin->id_portal . ':' . $clienteId . ':' . $id, 180);
        if (!$lock->get()) {
            return $this->sinCache(response()->json(['status' => false, 'message' => 'Ya existe una sincronizacion para este empleado.'], 409));
        }
        try {
            $remoto = $this->detalleCrol($integraciones, (int) $admin->id_portal, $clienteId, $empleado);
            $preview = $builder->construir($empleado, $remoto['empleado'], $this->catalogos($integraciones, (int) $admin->id_portal, $remoto['vinculacion']));
            if (!is_string($firma['huella']) || !hash_equals($firma['huella'], $this->huella($remoto['vinculacion'], $preview))) {
                throw new DomainException('Los datos cambiaron desde la vista previa. Vuelve a comparar.');
            }
            $propuestos = array_keys($preview['campos']);
            foreach ($camposElegidos as $campo) {
                if (!in_array($campo, $propuestos, true)) {
                    throw new DomainException('El campo seleccionado ya no es sincronizable. Vuelve a comparar.');
                }
            }
            // Los valores y las referencias anteriores se obtienen DEL SERVIDOR, nunca del formulario.
            $campos = array_intersect_key($preview['campos'], array_fill_keys($camposElegidos, true));
            $esperados = array_intersect_key($preview['esperados'], array_fill_keys($camposElegidos, true));
            $response = $integraciones->crolSincronizarEmpleadoSeguro(
                (int) $admin->id_portal, $clienteId, $id, $campos, $esperados,
            );
            $json = $response->json();
            if (!$response->successful() || !is_array($json) || ($json['status'] ?? false) !== true
                || !in_array($json['data']['estado'] ?? null, ['verificado', 'sin_cambios'], true)) {
                if ($response->status() === 409) {
                    throw new DomainException('El empleado cambio en CROL. Actualiza la comparacion antes de intentar de nuevo.');
                }
                throw new RuntimeException('Resultado incierto al sincronizar; consultar CROL antes de reintentar.');
            }
            return $this->sinCache(response()->json(['status' => true, 'data' => [
                'estado' => $json['data']['estado'],
                'talentsafe_employee_id' => $id,
                'external_employee_id' => (string) $remoto['vinculacion']['external_employee_id'],
                'campos_verificados' => $json['data']['campos_verificados'] ?? [],
            ]]));
        } catch (DomainException $e) {
            return $this->sinCache(response()->json(['status' => false, 'message' => $e->getMessage()], 409));
        } catch (Throwable $e) {
            logger()->warning('Confirmacion sincronizacion CROL sin verificar', ['tipo' => get_class($e)]);
            return $this->sinCache(response()->json(['status' => false,
                'message' => 'No se pudo verificar la actualizacion. Consulta CROL antes de reintentar.',
            ], 502));
        } finally {
            $lock->release();
        }
    }

    private function admin(Request $request): AdministradorAuth
    {
        $admin = $request->user();
        abort_unless($admin instanceof AdministradorAuth, 403);
        abort_if((int) $admin->status !== 1 || (int) $admin->eliminado !== 0 || (int) $admin->id_portal <= 0, 403);
        return $admin;
    }

    private function empleado(
        AdministradorAuth $admin,
        int $clienteId,
        int $id,
        AdminClientScopeService $scope,
        PortalCrolContextService $context,
    ): Empleado {
        $portalId = (int) $admin->id_portal;
        $scope->authorizeRequestedClients($admin, [$clienteId]);
        $context->obtener($portalId);
        $cliente = ClienteTalent::query()
            ->where('id', $clienteId)->where('id_portal', $portalId)
            ->where('status', 1)->where('eliminado', 0)
            ->first(['id', 'crol_sucursal_nomina_id']);
        abort_unless($cliente, 404, 'Cliente no disponible.');
        abort_if((int) $cliente->crol_sucursal_nomina_id <= 0, 409, 'El cliente no tiene sucursal CROL vinculada.');
        $empleado = Empleado::query()->with(['laborales', 'domicilioEmpleado'])
            ->where('id', $id)->where('id_portal', $portalId)
            ->where('id_cliente', $clienteId)->where('eliminado', 0)->firstOrFail();
        abort_if((int) $empleado->status !== 1, 409, 'El empleado no esta activo en TalentSafe.');
        return $empleado;
    }

    /** Retorna datos internos sin mascara, exclusivamente en el backend. */
    private function detalleCrol(
        TalentSafeIntegrationsApiClient $integraciones,
        int $portalId,
        int $clienteId,
        Empleado $empleado,
    ): array {
        $respuesta = $integraciones->crolEmpleadoComparacionBase($portalId, $clienteId, (int) $empleado->id);
        $json = $respuesta->json();
        if (!$respuesta->successful() || !is_array($json) || ($json['status'] ?? false) !== true
            || !is_array($json['data']['vinculacion'] ?? null) || !is_array($json['data']['empleado'] ?? null)) {
            if ($respuesta->status() === 409) {
                throw new DomainException('La vinculacion CROL requiere revision.');
            }
            throw new RuntimeException('No se obtuvo un detalle valido de CROL.');
        }
        $vinculo = $json['data']['vinculacion'];
        $crol = $json['data']['empleado'];
        $cliente = ClienteTalent::query()->where('id', $clienteId)
            ->where('id_portal', $portalId)->first(['crol_sucursal_nomina_id']);
        $sucursal = (int) $cliente?->crol_sucursal_nomina_id;
        if ((string) ($vinculo['talentsafe_employee_id'] ?? '') !== (string) $empleado->id
            || (int) ($vinculo['id'] ?? 0) <= 0
            || (int) ($vinculo['external_employee_id'] ?? 0) <= 0
            || (string) ($vinculo['external_payroll_branch_id'] ?? '') !== (string) $sucursal
            || (string) ($vinculo['external_employee_id'] ?? '') !== (string) ($crol['empleadoId'] ?? '')
            || (string) ($crol['sucursalId'] ?? '') !== (string) $sucursal) {
            throw new DomainException('La vinculacion o la sucursal de CROL no coincide.');
        }
        return ['vinculacion' => $vinculo, 'empleado' => $crol];
    }

    private function catalogos(TalentSafeIntegrationsApiClient $integraciones, int $portalId, array $vinculo): array
    {
        try {
            $r = $integraciones->crolEmpleadoCatalogosLaborales($portalId);
            $data = $r->json('data');
            $conexion = $vinculo['integration_connection_id'] ?? null;
            if ($r->successful() && $r->json('status') === true && is_array($data)
                && (int)($data['connection_id'] ?? 0) > 0
                && ($conexion === null || (string)$conexion === (string)$data['connection_id'])) return $data;
        } catch (Throwable $e) {
            logger()->warning('CROL catalogos para sincronizacion no disponibles', ['tipo' => get_class($e)]);
        }
        return [];
    }

    private function huella(array $vinculo, array $preview): string
    {
        return hash('sha256', json_encode([
            (int) $vinculo['id'],
            (string) $vinculo['external_employee_id'],
            (string) $vinculo['external_payroll_branch_id'],
            $preview['campos'], $preview['esperados'],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function sinCache(JsonResponse $response): JsonResponse
    {
        return $response->header('Cache-Control', 'private, no-store');
    }
}

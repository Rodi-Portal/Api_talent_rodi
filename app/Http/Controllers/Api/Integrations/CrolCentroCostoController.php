<?php
namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use App\Services\Integrations\Crol\PortalCrolContextService;
use App\Services\Integrations\Crol\TalentSafeIntegrationsApiClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

class CrolCentroCostoController extends Controller
{
    public function index(
        Request $request,
        PortalCrolContextService $portalContext,
        TalentSafeIntegrationsApiClient $integrationsApi,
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

        // Verificar que el portal puede utilizar CROL.
        $portalContext->obtener($portalId);

        try {
            $response = $integrationsApi
                ->crolCentrosCostos($portalId);

            $json = $response->json();

            if (
                ! $response->successful() ||
                ! is_array($json) ||
                ($json['status'] ?? false) !== true ||
                ! is_array($json['data'] ?? null) ||
                ! is_array($json['data']['centros'] ?? null)
            ) {
                throw new RuntimeException(
                    'Respuesta inválida al consultar centros de costo.'
                );
            }

            return response()->json([
                'status' => true,
                'data'   => $json['data'],
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'status'  => false,
                'message' =>
                'No fue posible obtener los centros de costo de nómina.',
            ], 502);
        }
    }

    public function store(
        Request $request,
        PortalCrolContextService $portalContext,
        TalentSafeIntegrationsApiClient $integrationsApi,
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

        $portalContext->obtener($portalId);

        $validated = $request->validate([
            'centroCostoNombre'      => ['required', 'string', 'max:255'],
            'centroCostoCodigo'      => ['required', 'string', 'max:100'],
            'centroCostoDescripcion' => ['nullable', 'string'],
            'centroCostoActivo'      => ['required', 'boolean'],
            'conceptoIdPadre'        => ['required', 'integer', 'min:1'],
        ]);

        try {
            $response = $integrationsApi->crolCrearCentroCosto(
                $portalId,
                $validated
            );

            $json = $response->json();

            if (! $response->successful()) {
                $status = in_array(
                    $response->status(),
                    [409, 422],
                    true
                ) ? $response->status() : 502;

                return response()->json([
                    'status'                => false,
                    'message'               => is_array($json)
                        ? ($json['message'] ??
                        'No fue posible registrar el centro de costo.')
                        : 'No fue posible confirmar el registro en CROL.',
                    'requiere_verificacion' =>
                    (bool) ($json['requiere_verificacion'] ?? true),
                ], $status);
            }

            if (
                ! is_array($json) ||
                ($json['status'] ?? false) !== true ||
                ! is_array($json['data']['centro'] ?? null)
            ) {
                throw new RuntimeException(
                    'Respuesta inválida al registrar el centro de costo.'
                );
            }

            return response()->json([
                'status' => true,
                'data'   => $json['data'],
            ], 201);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'status'  => false,
                'message' =>
                'No fue posible registrar el centro de costo en CROL.',
            ], 502);
        }
    }

    public function update(
        Request $request,
        PortalCrolContextService $portalContext,
        TalentSafeIntegrationsApiClient $integrationsApi,
        int $centroCostoId,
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

        $portalContext->obtener($portalId);

        abort_if(
            $centroCostoId <= 0,
            422,
            'El identificador del centro de costo no es válido.'
        );

        $validated = $request->validate([
            'centroCostoNombre'      => ['required', 'string', 'max:255'],
            'centroCostoCodigo'      => ['required', 'string', 'max:100'],
            'centroCostoDescripcion' => ['nullable', 'string'],
            'centroCostoActivo'      => ['required', 'boolean'],
            'conceptoIdPadre'        => ['required', 'integer', 'min:1'],
        ]);

        try {
            $response = $integrationsApi->crolActualizarCentroCosto(
                $portalId,
                $centroCostoId,
                $validated
            );

            $json = $response->json();

            if (! $response->successful()) {
                $status = in_array(
                    $response->status(),
                    [409, 422],
                    true
                ) ? $response->status() : 502;

                return response()->json([
                    'status'                => false,
                    'message'               => is_array($json)
                        ? ($json['message'] ??
                        'No fue posible actualizar el centro de costo.')
                        : 'No fue posible confirmar la actualización en CROL.',
                    'requiere_verificacion' =>
                    (bool) ($json['requiere_verificacion'] ?? true),
                ], $status);
            }

            if (
                ! is_array($json) ||
                ($json['status'] ?? false) !== true ||
                ! is_array($json['data']['centro'] ?? null) ||
                (int) ($json['data']['centro']['centroCostoId'] ?? 0)
                !== $centroCostoId
            ) {
                throw new RuntimeException(
                    'Respuesta inválida al actualizar el centro de costo.'
                );
            }

            return response()->json([
                'status' => true,
                'data'   => $json['data'],
            ]);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'status'  => false,
                'message' =>
                'No fue posible actualizar el centro de costo en CROL.',
            ], 502);
        }
    }

}

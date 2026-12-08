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

class CrolOrganizationBillingController extends Controller
{
    public function update(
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

        $payload = $request->validate([
            'facturacion'                      => [
                'required',
                'array',
            ],

            'facturacion.razon_social'         => [
                'required',
                'string',
                'max:255',
            ],

            'facturacion.rfc'                  => [
                'required',
                'string',
                'regex:/^[A-ZÑ&]{3,4}\d{6}[A-Z0-9]{3}$/i',
            ],

            'facturacion.regimen'              => [
                'required',
                'array',
            ],

            'facturacion.regimen.id'           => [
                'required',
                'integer',
                'min:1',
            ],

            'facturacion.regimen.tipo'         => [
                'nullable',
                'integer',
                'in:1,2',
            ],

            'facturacion.regimen.nombre'       => [
                'required',
                'string',
                'max:255',
            ],

            'facturacion.uso_cfdi'             => [
                'required',
                'array',
            ],

            'facturacion.uso_cfdi.clave'       => [
                'required',
                'string',
                'min:1',
                'max:10',
            ],

            'facturacion.uso_cfdi.descripcion' => [
                'nullable',
                'string',
                'max:255',
            ],
        ]);

        try {
            $response = $integrationsApi->crolActualizarFacturacion(
                portalId: $portalId,
                payload: $payload,
            );

            $json = $response->json();

            if (
                ! $response->successful() ||
                ! is_array($json) ||
                ($json['status'] ?? false) !== true
            ) {
                report(new RuntimeException(
                    'La API de integraciones rechazó la actualización fiscal CROL. HTTP ' .
                    $response->status()
                ));

                return response()->json([
                    'status'  => false,
                    'message' => 'No fue posible actualizar los datos de facturación en CROL.',
                ], 502);
            }

            return response()->json([
                'status' => true,
                'data'   => $json['data'] ?? null,
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'status'  => false,
                'message' => 'No fue posible comunicarse con la API de integraciones.',
            ], 502);
        }
    }
}

<?php

namespace App\Services\Integrations\Crol;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class CrolSucursalReconciliationService
{
    public function __construct(
        private TalentSafeIntegrationsApiClient $integrationsApi,
    ) {}

    public function conciliar(
        int $portalId,
        int $clienteId,
    ): array {
        $cliente = DB::connection('portal_main')
            ->table('cliente')
            ->where('id', $clienteId)
            ->where('id_portal', $portalId)
            ->where('status', 1)
            ->where('eliminado', 0)
            ->first([
                'id',
                'crol_sucursal_nomina_id',
            ]);

        if (! $cliente) {
            throw new RuntimeException(
                'La sucursal TalentSafe no existe o no está habilitada.'
            );
        }

        $response = $this->integrationsApi
            ->crolConsultarOperacionSucursal($portalId, $clienteId);

        $json = $response->json();

        if (
            ! $response->successful() ||
            ! is_array($json) ||
            ($json['status'] ?? false) !== true ||
            ! is_array($json['data'] ?? null)
        ) {
            throw new RuntimeException(
                'No fue posible consultar la operación de sucursal.'
            );
        }

        $operacion = $json['data'];

        $operationId = (int) ($operacion['operation_id'] ?? 0);
        $externalId = (int) ($operacion['external_branch_id'] ?? 0);
        $estado = $operacion['estado'] ?? null;

        if ($operationId <= 0 || $externalId <= 0) {
            throw new RuntimeException(
                'La operación no tiene un identificador CROL recuperable. '
                . 'Se requiere conciliación manual con CROL.'
            );
        }

        if (! in_array($estado, ['pending', 'uncertain', 'completed'], true)) {
            throw new RuntimeException(
                'La operación no tiene un estado válido para conciliación.'
            );
        }

        $idLocal = $cliente->crol_sucursal_nomina_id !== null
            ? (int) $cliente->crol_sucursal_nomina_id
            : null;

        if ($idLocal !== null && $idLocal !== $externalId) {
            throw new RuntimeException(
                'El ID de sucursal en TalentSafe no coincide con CROL.'
            );
        }

        if ($idLocal === null) {
            $actualizados = DB::connection('portal_main')
                ->table('cliente')
                ->where('id', $clienteId)
                ->where('id_portal', $portalId)
                ->where('status', 1)
                ->where('eliminado', 0)
                ->whereNull('crol_sucursal_nomina_id')
                ->update([
                    'crol_sucursal_nomina_id' => $externalId,
                ]);

            if ($actualizados !== 1) {
                throw new RuntimeException(
                    'No fue posible recuperar la vinculación local.'
                );
            }
        }

        try {
            $confirmacion = $this->integrationsApi
                ->crolConfirmarSucursal(
                    portalId: $portalId,
                    clienteId: $clienteId,
                    operationId: $operationId,
                    sucursalId: $externalId,
                );

            $confirmacionJson = $confirmacion->json();

            if (
                ! $confirmacion->successful() ||
                ! is_array($confirmacionJson) ||
                ($confirmacionJson['status'] ?? false) !== true ||
                ($confirmacionJson['data']['estado'] ?? null) !== 'completed'
            ) {
                throw new RuntimeException(
                    'No se pudo confirmar la conciliación.'
                );
            }
        } catch (Throwable $e) {
            throw new RuntimeException(
                'La vinculación local está conservada, pero '
                . 'la confirmación sigue pendiente. '
                . 'No se debe repetir el registro en CROL.',
                0,
                $e
            );
        }

        return [
            'cliente_id' => $clienteId,
            'operation_id' => $operationId,
            'crol_sucursal_nomina_id' => $externalId,
            'estado' => 'completed',
        ];
    }
}

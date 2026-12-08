<?php
namespace App\Services\Integrations\Crol;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class CrolSucursalRegistrationService
{
    public function __construct(
        private TalentSafeIntegrationsApiClient $integrationsApi,
    ) {}

    public function registrar(
        int $portalId,
        int $clienteId,
    ): array {
        $cliente = DB::connection('portal_main')
            ->table('cliente as c')
            ->leftJoin(
                'domicilios as d',
                'd.id',
                '=',
                'c.id_domicilios'
            )
            ->leftJoin(
                'datos_generales as dg',
                'dg.id',
                '=',
                'c.id_datos_generales'
            )
            ->where('c.id', $clienteId)
            ->where('c.id_portal', $portalId)
            ->where('c.status', 1)
            ->where('c.eliminado', 0)
            ->select([
                'c.id',
                'c.nombre',
                'c.clave',
                'c.crol_sucursal_id',
                'c.crol_sucursal_nomina_id',

                'd.calle',
                'd.exterior',
                'd.interior',
                'd.colonia',
                'd.cp',

                'dg.telefono',
            ])
            ->first();

        if ($cliente === null) {
            throw new RuntimeException(
                'La sucursal TalentSafe no existe o no está habilitada.'
            );
        }

        if (
            $cliente->crol_sucursal_nomina_id !== null &&
            (int) $cliente->crol_sucursal_nomina_id > 0
        ) {
            throw new RuntimeException(
                'La sucursal ya está vinculada con la nómina de CROL.'
            );
        }
        /*
 * Consultamos si ya existe una operación de registro.
 * Nunca repetimos un POST cuando existe una reserva.
 */
        $responseOperacion =
        $this->integrationsApi->crolConsultarOperacionSucursal(
            portalId: $portalId,
            clienteId: $clienteId,
        );

        $jsonOperacion = $responseOperacion->json();

        if (
            ! $responseOperacion->successful() ||
            ! is_array($jsonOperacion) ||
            ($jsonOperacion['status'] ?? false) !== true
        ) {
            throw new RuntimeException(
                'No fue posible verificar el estado del registro de la sucursal. '
                . 'Por seguridad, no se enviará una nueva solicitud a CROL.'
            );
        }

        $operacion = $jsonOperacion['data'] ?? [];

        if (! is_array($operacion)) {
            throw new RuntimeException(
                'La API de integraciones devolvió un estado de operación inválido.'
            );
        }

        $estado = $operacion['estado'] ?? null;

        if ($estado !== 'sin_operacion') {
            throw new RuntimeException(
                'Esta sucursal ya tiene una operación CROL con estado: '
                . (string) $estado
                . '. Se requiere conciliación antes de repetir el registro.'
            );
        }
        $payload = [
            'cliente_id' => $clienteId,

            'nombre'     =>
            trim((string) $cliente->nombre),

            'codigo'     =>
            trim((string) $cliente->clave),

            /*
             * El registro ya fue filtrado por
             * status = 1 y eliminado = 0.
             */
            'activo'     => true,

            'domicilio'  => [
                'calle'    =>
                $this->limpiar(
                    $cliente->calle
                ),

                'exterior' =>
                $this->limpiar(
                    $cliente->exterior
                ),

                'interior' =>
                $this->limpiar(
                    $cliente->interior
                ),

                'colonia'  =>
                $this->limpiar(
                    $cliente->colonia
                ),

                'cp'       =>
                $this->limpiar(
                    $cliente->cp
                ),
            ],

            'telefono'   =>
            $this->limpiar(
                $cliente->telefono
            ),
        ];

        $response =
        $this->integrationsApi
            ->crolCrearSucursal(
                portalId: $portalId,
                payload: $payload,
            );

        $json = $response->json();

        if (
            ! $response->successful() ||
            ! is_array($json) ||
            ($json['status'] ?? false) !== true
        ) {
            $message =
            is_array($json) &&
            is_string($json['message'] ?? null)
                ? trim($json['message'])
                : '';

            throw new RuntimeException(
                $message !== ''
                    ? $message
                    : 'No fue posible registrar la sucursal en CROL.'
            );
        }

        $data = $json['data'] ?? null;

        if (! is_array($data)) {
            throw new RuntimeException(
                'La API de integraciones no devolvió los datos de la sucursal.'
            );
        }

        $crolSucursalId =
        (int) ($data['sucursal_id'] ?? 0);

        if ($crolSucursalId <= 0) {
            throw new RuntimeException(
                'La API de integraciones no devolvió un ID de sucursal CROL válido.'
            );
        }
        $operationId = (int) ($data['operation_id'] ?? 0);

        if ($operationId <= 0) {
            throw new RuntimeException(
                'La API de integraciones no devolvió un identificador de operación válido.'
            );
        }

        /*
        * El identificador devuelto por CROL se utiliza
        * exclusivamente para nuestra integración de nómina.
        *
        * Conservamos intacto crol_sucursal_id (legado).
        */
        $actualizados = DB::connection('portal_main')
            ->table('cliente')
            ->where('id', $clienteId)
            ->where('id_portal', $portalId)
            ->whereNull('crol_sucursal_nomina_id')
            ->update([
                'crol_sucursal_nomina_id' =>
                $crolSucursalId,
            ]);

        if ($actualizados !== 1) {
            throw new RuntimeException(
                'CROL registró la sucursal, pero TalentSafe no pudo guardar su identificador.'
            );
        }
        /*
 * La vinculación ya quedó persistida en TalentSafe.
 * Confirmamos la operación en nuestra API de integraciones.
 *
 * Esta llamada NO realiza otro POST de creación en CROL.
 */
        try {
            $confirmacion = $this->integrationsApi->crolConfirmarSucursal(
                portalId: $portalId,
                clienteId: $clienteId,
                operationId: $operationId,
                sucursalId: $crolSucursalId,
            );

            $confirmacionJson = $confirmacion->json();

            if (
                ! $confirmacion->successful() ||
                ! is_array($confirmacionJson) ||
                ($confirmacionJson['status'] ?? false) !== true ||
                ($confirmacionJson['data']['estado'] ?? null) !== 'completed'
            ) {
                throw new RuntimeException(
                    'La API de integraciones no confirmó la operación.'
                );
            }
        } catch (\Throwable $e) {
            report($e);

            throw new RuntimeException(
                'La sucursal quedó vinculada en TalentSafe, pero '
                . 'no se pudo confirmar la operación de integración. '
                . 'No intentes registrarla nuevamente; requiere conciliación.',
                0,
                $e
            );
        }
        return [
            'operation_id'            => $operationId,

            'id'                      => (int) $cliente->id,

            'nombre'                  => $cliente->nombre,

            'clave'                   => $cliente->clave,

            'crol_sucursal_id'        =>
            $cliente->crol_sucursal_id !== null
                ? (int) $cliente->crol_sucursal_id
                : null,

            'crol_sucursal_nomina_id' => $crolSucursalId,

            'estado_crol'             => 'sincronizada',
        ];
    }

    private function limpiar(
        mixed $valor,
    ): string {
        if ($valor === null) {
            return '';
        }

        $valor = trim(
            (string) $valor
        );

        if (
            $valor === '' ||
            strtoupper($valor) === 'NULL'
        ) {
            return '';
        }

        return $valor;
    }
}

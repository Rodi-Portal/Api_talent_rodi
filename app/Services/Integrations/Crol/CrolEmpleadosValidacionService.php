<?php

namespace App\Services\Integrations\Crol;

use App\Models\Auth\AdministradorAuth;
use App\Models\Empleado;
use App\Services\Auth\AdminClientScopeService;

class CrolEmpleadosValidacionService
{
    public function __construct(
        private AdminClientScopeService $clientScope,
        private TalentSafeIntegrationsApiClient $integraciones,
    ) {}

    public function validar(
        AdministradorAuth $administrador,
        int $clienteId,
    ): array {
        $clientIds = $this->clientScope->authorizeRequestedClients(
            $administrador,
            [$clienteId]
        );

        $portalId = (int) $administrador->id_portal;
        $clienteId = (int) $clientIds[0];

        $empleados = Empleado::query()
            ->with([
                'laborales',
                'domicilioEmpleado',
            ])
            ->where('id_portal', $portalId)
            ->where('id_cliente', $clienteId)
            ->where('status', 1)
            ->where('eliminado', 0)
            ->orderBy('id')
            ->get();

        // Dos catalogos remotos por lote, no por empleado. Fallar cerrado.
        try {
            $respuesta = $this->integraciones->crolEmpleadoCatalogosLaborales($portalId);
            $catalogos = $respuesta->json('data');
            if (!$respuesta->successful() || $respuesta->json('status') !== true || !is_array($catalogos) ||
                !is_array($catalogos['contratos'] ?? null) || $catalogos['contratos'] === [] ||
                !is_array($catalogos['jornadas'] ?? null) || $catalogos['jornadas'] === []) {
                throw new \RuntimeException('Catalogos laborales CROL invalidos.');
            }
        } catch (\Throwable $e) {
            throw new \RuntimeException('No fue posible verificar los catalogos laborales de CROL.');
        }

        // Detectar números de empleado repetidos
        // dentro del conjunto de empleados activos del cliente.
        $conteoNumeros = [];

        foreach ($empleados as $empleado) {
            $numero = CrolEmpleadoCamposNomina::numeroEmpleadoAlta(
                $empleado->id_empleado
            );

            if ($numero !== null) {
                $conteoNumeros[$numero] =
                    ($conteoNumeros[$numero] ?? 0) + 1;
            }
        }

        $resultados = [];

        foreach ($empleados as $empleado) {
            $preparacion = CrolEmpleadoCamposNomina::prepararAltaLocal($empleado);
            $errores = $preparacion['errores'];
            foreach (['tipoContrato' => ['contratos', 'tipo_contrato_sat'], 'tipoJornada' => ['jornadas', 'tipo_jornada_sat']] as $campo => [$catalogo, $clavePublica]) {
                $clave = $preparacion['datos'][$campo] ?? null;
                if ($clave !== null) {
                    $id = $catalogos[$catalogo][$clave] ?? null;
                    if (!is_int($id) || $id <= 0 || $id > 2147483647) {
                        $this->agregarError($errores, $clavePublica, 'La clave SAT no tiene equivalencia disponible en CROL.', 'datos_laborales');
                    }
                }
            }
            $numero = CrolEmpleadoCamposNomina::numeroEmpleadoAlta($empleado->id_empleado);

            if ($numero !== null && ($conteoNumeros[$numero] ?? 0) > 1) {
                $this->agregarError(
                    $errores,
                    'id_empleado',
                    'El número de empleado está repetido en el cliente.',
                    'datos_generales'
                );
            }

            // Prevalidacion local: grupo, sucursal y metodo de pago se
            // verifican al preparar/confirmar el alta, no contra el SAT individual.
            $prevalidado = count($errores) === 0;

            $resultados[] = [
                'empleado_id' => (int) $empleado->id,
                'numero_empleado' => $empleado->id_empleado,
                'nombre_completo' => trim(
                    implode(' ', array_filter([
                        $empleado->nombre,
                        $empleado->paterno,
                        $empleado->materno,
                    ], fn ($valor) => filled($valor)))
                ),
                'estado' => $prevalidado
                    ? 'prevalidado'
                    : 'incompleto',
                'prevalidado' => $prevalidado,
                'total_errores' => count($errores),
                'errores' => $errores,
            ];
        }

        $totalPrevalidados = count(array_filter(
            $resultados,
            fn ($empleado) => $empleado['prevalidado']
        ));

        return [
            'portal_id' => $portalId,
            'cliente_id' => $clienteId,
            'resumen' => [
                'total' => count($resultados),
                'prevalidados' => $totalPrevalidados,
                'incompletos' =>
                    count($resultados) - $totalPrevalidados,
            ],
            'empleados' => $resultados,
        ];
    }

    private function agregarError(
        array &$errores,
        string $campo,
        string $mensaje,
        string $seccion,
    ): void {
        $errores[] = [
            'campo' => $campo,
            'mensaje' => $mensaje,
            'seccion' => $seccion,
        ];
    }
}

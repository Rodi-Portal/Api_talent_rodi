<?php

declare(strict_types=1);

namespace App\Services\Integrations\Crol;

use App\Models\Empleado;
use RuntimeException;

final class CrolEmpleadoPayloadBuilder
{
    public function construir(
        Empleado $empleado,
        array $grupo
    ): array {
        if (
            (int) $empleado->status !== 1 ||
            (int) $empleado->eliminado !== 0
        ) {
            throw new RuntimeException(
                'El empleado no esta activo en TalentSafe.'
            );
        }

        if (
            ! $empleado->relationLoaded('laborales') ||
            ! $empleado->relationLoaded('domicilioEmpleado')
        ) {
            throw new RuntimeException(
                'Faltan cargar las relaciones laborales y domicilio.'
            );
        }

        $laboral = $empleado->laborales;
        $domicilio = $empleado->domicilioEmpleado;

        if (! $laboral || ! $domicilio) {
            throw new RuntimeException(
                'Faltan datos laborales o domicilio.'
            );
        }

        // El grupo debe corresponder al cliente TalentSafe.
        if (
            ! isset($grupo['client_id']) ||
            (int) $grupo['client_id'] !==
                (int) $empleado->id_cliente
        ) {
            throw new RuntimeException(
                'El grupo de nomina no pertenece al cliente.'
            );
        }

        if ((int) ($grupo['is_active'] ?? 0) !== 1) {
            throw new RuntimeException(
                'El grupo de nomina CROL no esta activo.'
            );
        }

        // Configuracion heredada del grupo CROL.
        $grupoNomina = $this->enteroPositivo(
            $grupo['external_group_id'] ?? null,
            'grupoNomina'
        );

        $sucursal = $this->enteroPositivo(
            $grupo['external_branch_id'] ?? null,
            'sucursal'
        );

        $centroCosto = $this->requerido(
            $grupo['external_cost_center_id'] ?? null,
            'centroCosto'
        );

        if ($centroCosto === '0') {
            throw new RuntimeException(
                'El centro de costo CROL no es valido.'
            );
        }

        // El regimen efectivo proviene del grupo CROL seleccionado.
        $tipoRegimen = $this->requerido(
            $grupo['external_regime_id'] ?? null,
            'tipoRegimen'
        );

        $preparacion = CrolEmpleadoCamposNomina::prepararAltaLocal($empleado);
        if ($preparacion['errores'] !== []) {
            throw new RuntimeException($preparacion['errores'][0]['mensaje']);
        }

        $datos = $preparacion['datos'];
        // El contrato interno firmado distingue las claves SAT de IDs CROL.
        $datos['tipoContratoSat'] = $datos['tipoContrato'];
        $datos['tipoJornadaSat'] = $datos['tipoJornada'];
        unset($datos['tipoContrato'], $datos['tipoJornada']);
        $datos['activo'] = 1;
        $datos['tipoRegimen'] = $tipoRegimen;
        $datos['grupoNomina'] = $grupoNomina;
        $datos['sucursal'] = $sucursal;
        $datos['centroCosto'] = $centroCosto;

        // Nunca enviar empleadoId al registrar.
        return [
            'empleado' => $datos,
        ];
    }

    private function requerido(
        mixed $valor,
        string $campo
    ): string {
        $texto = trim((string) ($valor ?? ''));

        if ($texto === '') {
            throw new RuntimeException(
                "Falta el campo requerido: {$campo}."
            );
        }

        return $texto;
    }

    private function enteroPositivo(
        mixed $valor,
        string $campo
    ): int {
        $texto = trim((string) ($valor ?? ''));

        if (
            ! preg_match('/^[0-9]+$/D', $texto) ||
            (float) $texto < 1 ||
            (float) $texto > 2147483647
        ) {
            throw new RuntimeException(
                "Identificador numerico invalido: {$campo}."
            );
        }

        return (int) $texto;
    }
}

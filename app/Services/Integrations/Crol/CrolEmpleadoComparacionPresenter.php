<?php

declare(strict_types=1);

namespace App\Services\Integrations\Crol;

/** Explicit public response surface: never serialize the full 84-field CROL object. */
final class CrolEmpleadoComparacionPresenter
{
    private const CAMPOS = [
        'empleadoId', 'empleadoNumero', 'empleadoNombre', 'empleadoApellidoPaterno',
        'empleadoApellidoMaterno', 'rfc', 'curp', 'numeroSeguroSocial',
        'activo', 'activoDescripcion', 'empleadoFechaAlta', 'empleadoFechaBaja',
        'fechaAntiguedad', 'puestoNombre', 'departamentoNombre', 'empleadoFechaNacimiento', 'antiguedadCalculada',
        'tipoContratoDescripcion', 'tipoContratoClave', 'tipoJornadaId', 'horas',
        'salarioMensual', 'salarioDiario', 'salarioBaseCotizacion',
        'salarioDiarioIntegracion', 'tipoRegimenDescripcion', 'tipoRegimenClave',
        'grupoNomina', 'grupoNominaId', 'centroCostoNombre', 'centroCostoId',
        'sucursalNombre', 'sucursalId', 'tipoNominaId', 'metodoPagoId',
        'codigoPostalId', 'estadoNombre', 'municipioNombre', 'ciudad',
    ];
    private const SENSIBLES = ['rfc', 'curp', 'numeroSeguroSocial'];

    public function presentar(array $comparacion): array
    {
        $datos = is_array($comparacion['crol'] ?? null) ? $comparacion['crol'] : [];
        $permitidos = array_fill_keys(self::CAMPOS, true);
        $crol = array_intersect_key($datos, $permitidos);
        foreach (self::SENSIBLES as $campo) {
            if (array_key_exists($campo, $crol)) {
                $crol[$campo] = $this->ocultar($crol[$campo]);
            }
        }

        $diferencias = [];
        foreach ($comparacion['diferencias'] ?? [] as $fila) {
            if (!is_array($fila)) {
                continue;
            }
            $campoCrol = (string) ($fila['campo_crol'] ?? '');
            if (!isset($permitidos[$campoCrol])) {
                continue;
            }
            if (in_array($campoCrol, self::SENSIBLES, true)) {
                $fila['valor_crol'] = $this->ocultar($fila['valor_crol'] ?? null);
                $fila['valor_talentsafe'] = $this->ocultar($fila['valor_talentsafe'] ?? null);
            }
            $diferencias[] = $fila;
        }

        $propios = [];
        foreach ($comparacion['solo_crol'] ?? [] as $fila) {
            if (!is_array($fila)) {
                continue;
            }
            $campo = (string) ($fila['campo_crol'] ?? '');
            if (!isset($permitidos[$campo])) {
                continue;
            }
            $fila['valor_crol'] = $crol[$campo] ?? null;
            $propios[] = $fila;
        }
        $filas = [];
        foreach ($comparacion['filas'] ?? [] as $clave => $fila) {
            if (!isset($permitidos[$clave]) || !is_array($fila) || ($fila['campo_crol'] ?? null) !== $clave) continue;
            $fila = array_intersect_key($fila, array_fill_keys(['seccion','campo','etiqueta','campo_crol','valor_crol','valor_talentsafe','estado','escritura_habilitada','motivo'], true));
            if (in_array($clave, self::SENSIBLES, true)) {
                $fila['valor_crol'] = $this->ocultar($fila['valor_crol'] ?? null);
                $fila['valor_talentsafe'] = $this->ocultar($fila['valor_talentsafe'] ?? null);
            }
            $filas[$clave] = $fila;
        }
        return [
            'crol' => $crol,
            'filas' => $filas,
            'diferencias' => $diferencias,
            'solo_crol' => $propios,
            'no_comparables' => is_array($comparacion['no_comparables'] ?? null)
                ? $comparacion['no_comparables'] : [],
            'resumen' => is_array($comparacion['resumen'] ?? null)
                ? $comparacion['resumen'] : [],
            'solo_lectura' => true,
        ];
    }

    private function ocultar(mixed $valor): ?string
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }
        $texto = trim((string) $valor);
        $restante = min(4, strlen($texto));
        return str_repeat('*', max(0, strlen($texto) - $restante)) . substr($texto, -$restante);
    }
}

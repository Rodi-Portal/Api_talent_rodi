<?php

declare(strict_types=1);

namespace App\Services\Integrations\Crol;

use App\Models\Empleado;

/**
 * Prepara valores efectivos desde TalentSafe. No recibe valores del navegador.
 * Los campos con catalogo o herencia del grupo CROL quedan fuera hasta validar su equivalencia.
 */
final class CrolEmpleadoSyncPreviewService
{
    public function construir(Empleado $empleado, array $crol, array $catalogos = []): array
    {
        $talentSafe = CrolEmpleadoCamposNomina::valores($empleado);

        $propuestas = [];
        $campos = [];
        $esperados = [];
        $omitidos = [];
        foreach (CrolEmpleadoCamposNomina::sincronizables() as $campo => [,, $etiqueta, $claveCrol, $tipo]) {
            $valor = $talentSafe[$campo];
            if ($tipo === 'nss') $valor = CrolEmpleadoCamposNomina::normalizarNss($valor);
            if ($campo === 'tipoContrato' && !CrolEmpleadoCamposNomina::contratoComparable($valor, $crol, $catalogos)) {
                $omitidos[] = ['campo' => $campo, 'etiqueta' => $etiqueta, 'motivo' => 'Contrato SAT o referencia CROL sin equivalencia verificada'];
                continue;
            }
            if ($campo === 'tipoJornada' && !CrolEmpleadoCamposNomina::jornadaComparable($valor, $crol, $catalogos)) {
                $omitidos[] = ['campo' => $campo, 'etiqueta' => $etiqueta, 'motivo' => 'Jornada SAT o referencia CROL sin equivalencia verificada'];
                continue;
            }
            if ($campo === 'apellidoMaterno' && ($valor === null || $valor === '')
                && array_key_exists($claveCrol, $crol)
                && ($crol[$claveCrol] === null || $crol[$claveCrol] === '')) {
                continue;
            }
            if (!$this->valorValido($campo, $valor)) {
                $omitidos[] = ['campo' => $campo, 'etiqueta' => $etiqueta,
                    'motivo' => 'Completar o corregir el dato de TalentSafe'];
                continue;
            }
            if (!array_key_exists($claveCrol, $crol)) {
                $omitidos[] = ['campo' => $campo, 'etiqueta' => $etiqueta,
                    'motivo' => 'El detalle CROL no contiene un valor comparable'];
                continue;
            }
            $actual = $crol[$claveCrol];
            if ($tipo === 'fecha' && $actual !== null && $actual !== '' && CrolEmpleadoFecha::dia($actual) === null) {
                $omitidos[] = ['campo' => $campo, 'etiqueta' => $etiqueta, 'motivo' => 'Fecha de CROL invalida o formato no reconocido'];
                continue;
            }
            if ($tipo === 'nss' && $actual !== null && $actual !== '' && CrolEmpleadoCamposNomina::normalizarNss($actual) === null) {
                $omitidos[] = ['campo'=>$campo,'etiqueta'=>$etiqueta,'motivo'=>'Revisa el NSS de CROL: debe contener 11 dígitos.'];
                continue;
            }
            if ($tipo === 'horas' && $actual !== null && $actual !== '' && !CrolEmpleadoCamposNomina::horasValidas($actual, true)) {
                $omitidos[] = ['campo'=>$campo,'etiqueta'=>$etiqueta,'motivo'=>'Horas CROL fuera de rango o invalidas.'];
                continue;
            }
            if ($tipo === 'jornada') {
                $mapa = $catalogos['jornadas'];
                if ((string)$actual === (string)$mapa[$valor]) continue;
                $campos[$campo] = $valor;
                $esperados[$campo] = $actual;
                $anterior = array_search((int)$actual, $mapa, true);
                $propuestas[] = ['campo'=>$campo, 'etiqueta'=>$etiqueta,
                    'valor_crol'=>$anterior === false ? null : (string)$anterior,
                    'valor_talentsafe'=>$valor, 'sensible'=>false];
                continue;
            }
            if ($this->equivalentes($tipo, $actual, $valor)) {
                continue;
            }
            $nuevo = $tipo === 'fecha' ? CrolEmpleadoFecha::payload($valor)
                : ($tipo === 'horas' ? (float)$valor : ($tipo === 'importe' ? round((float) $valor, 2) : trim((string) $valor)));
            if ($tipo === 'rfc' || $tipo === 'curp') {
                $nuevo = strtoupper($nuevo);
            }
            $campos[$campo] = $nuevo;
            $esperados[$campo] = $actual;
            $propuestas[] = [
                'campo' => $campo,
                'etiqueta' => $etiqueta,
                'valor_crol' => $this->presentar($actual, $tipo),
                'valor_talentsafe' => $this->presentar($nuevo, $tipo),
                'sensible' => in_array($tipo, ['rfc', 'curp', 'nss'], true),
            ];
        }

        return [
            'propuestas' => $propuestas,
            'campos' => $campos,
            'esperados' => $esperados,
            'omitidos' => $omitidos,
            'pendientes_mapeo' => CrolEmpleadoCamposNomina::pendientesMapeo(),
        ];
    }

    private function valorValido(string $campo, mixed $valor): bool
    {
        if (in_array($campo, ['fechaAlta', 'fechaNacimiento'], true)) {
            return CrolEmpleadoFecha::dia($valor) !== null;
        }
        if ($campo === 'seguroSocial') return CrolEmpleadoCamposNomina::normalizarNss($valor) !== null;
        if ($campo === 'horas') return CrolEmpleadoCamposNomina::horasValidas($valor);
        if ($valor === null || is_bool($valor) || is_array($valor)) {
            return false;
        }
        if (in_array($campo, ['salarioMensual', 'salarioDiario'], true)) {
            return is_numeric($valor) && is_finite((float) $valor)
                && (float) $valor > 0 && (float) $valor <= 99999999.99;
        }
        $texto = trim((string) $valor);
        if ($texto === '' || str_contains($texto, '{{') || str_contains($texto, '}}')) {
            return false;
        }
        $longitud = function_exists('mb_strlen') ? mb_strlen($texto, 'UTF-8') : strlen($texto);
        return match ($campo) {
            'RFC' => $longitud >= 12 && $longitud <= 13,
            'CURP' => $longitud === 18,
            default => $longitud <= 150,
        };
    }

    private function equivalentes(string $tipo, mixed $a, mixed $b): bool
    {
        if ($tipo === 'fecha') return CrolEmpleadoFecha::equivalentes($a, $b);
        if ($a === null || $a === '' || $b === null || $b === '') {
            return ($a === null || $a === '') && ($b === null || $b === '');
        }
        if ($tipo === 'nss') {
            $n = CrolEmpleadoCamposNomina::normalizarNss($a);
            return $n !== null && $n === CrolEmpleadoCamposNomina::normalizarNss($b);
        }
        if ($tipo === 'horas') return CrolEmpleadoCamposNomina::horasValidas($a, true) && CrolEmpleadoCamposNomina::horasValidas($b, true) && (float)$a === (float)$b;
        if ($tipo === 'importe') {
            return is_numeric($a) && is_numeric($b)
                && number_format((float) $a, 2, '.', '') === number_format((float) $b, 2, '.', '');
        }
        $normalizar = static function (mixed $texto): string {
            $v = trim(preg_replace('/\s+/u', ' ', (string) $texto) ?? (string) $texto);
            return function_exists('mb_strtoupper') ? mb_strtoupper($v, 'UTF-8') : strtoupper($v);
        };
        return $normalizar($a) === $normalizar($b);
    }

    private function presentar(mixed $valor, string $tipo): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        if ($tipo === 'fecha') return CrolEmpleadoFecha::dia($valor);
        $texto = (string) ($tipo === 'nss' ? (CrolEmpleadoCamposNomina::normalizarNss($valor) ?? $valor) : $valor);
        if (in_array($tipo, ['rfc', 'curp', 'nss'], true)) {
            $final = min(4, strlen($texto));
            return str_repeat('*', max(0, strlen($texto) - $final)) . substr($texto, -$final);
        }
        if ($tipo === 'importe' && is_numeric($valor)) {
            return number_format((float) $valor, 2, '.', '');
        }
        return $texto;
    }
}

<?php

declare(strict_types=1);
namespace App\Services\Integrations\Crol;

/** Pure state/response rules, shared by the worker and standalone tests. */
final class CrolLoteReglas
{
    public static function pendiente(string $fase, array $fila): bool
    {
        return $fila['estado'] === ($fase === 'revision' ? 'pendiente' : 'preparado');
    }

    public static function siguiente(array $filas, string $fase, int $desde): ?int
    {
        for ($i = $desde; $i < count($filas); $i++) {
            if (self::pendiente($fase, $filas[$i])) return $i;
        }
        return null;
    }

    public static function mismoId(mixed $a, mixed $b): bool
    {
        return is_scalar($a) && is_scalar($b) && preg_match('/^[1-9][0-9]*$/D', (string)$a) === 1 && (string)$a === (string)$b;
    }

    public static function resultado(string $tipo, array $fila, int $http, array $r): string
    {
        $d = $r['data'] ?? [];
        if (!is_array($d)) return 'incierto';
        if ($tipo === 'sync') {
            if ($http === 200 && ($r['status'] ?? false) === true && self::mismoId($d['talentsafe_employee_id'] ?? null, $fila['id'])
                && self::mismoId($d['external_employee_id'] ?? null, $fila['crol_id'])) {
                if (($d['estado'] ?? null) === 'sin_cambios') return 'sin_cambios';
                $campos = $d['campos_verificados'] ?? null;
                if (($d['estado'] ?? null) === 'verificado' && is_array($campos) && is_array($fila['campos'] ?? null)
                    && count($campos) === count($fila['campos']) && count(array_unique($campos)) === count($campos)
                    && array_diff($fila['campos'], $campos) === []) return 'sincronizado';
            }
            // 409 from the individual controller conflates stale data and unconfirmed remote changes.
            // Never classify it as a definite rejection without a separate read.
            return 'incierto';
        }
        if ($http === 201 && ($r['status'] ?? false) === true && ($r['estado'] ?? null) === 'registrado'
            && self::mismoId($d['talentsafe_employee_id'] ?? null, $fila['id'])
            && self::mismoId($d['external_employee_id'] ?? null, $d['external_employee_id'] ?? null)) return 'registrado';
        if (in_array($r['estado'] ?? null, ['rechazado_local','rechazado_crol','rechazado','vinculado','existente_crol','ocupado'], true)
            && ($r['status'] ?? null) === false) return 'revision';
        return 'incierto';
    }

    public static function mensajesAlta(array $r): array
    {
        $campos = $r['campos_invalidos'] ?? [];
        if (($r['status'] ?? null) !== false || !in_array($r['estado'] ?? null, ['rechazado_local','rechazado_crol'], true) || !is_array($campos)) return [];
        $etiquetas = [
            'empleadoNumero' => 'número de empleado',
            'nombre' => 'nombre',
            'apellidoPaterno' => 'apellido paterno',
            'apellidoMaterno' => 'apellido materno',
            'RFC' => 'RFC',
            'CURP' => 'CURP',
            'seguroSocial' => 'NSS (11 dígitos)',
            'codigoPostal' => 'código postal',
            'puesto' => 'puesto',
            'salarioMensual' => 'salario mensual',
            'salarioDiario' => 'salario diario',
            'tipoRegimen' => 'régimen de nómina',
            'grupoNomina' => 'grupo de nómina',
            'sucursal' => 'sucursal',
            'centroCosto' => 'centro de costo',
            'metodoPago' => 'método de pago',
            'tipoContrato' => 'tipo de contrato SAT',
            'tipoJornada' => 'tipo de jornada SAT',
            'fechaAlta' => 'fecha de ingreso',
            'fechaNacimiento' => 'fecha de nacimiento',
            'horas' => 'horas de jornada',
            'activo' => 'estado del empleado',
        ];
        $mensajes = [];
        foreach ($campos as $campo) {
            if (!is_string($campo) || !isset($etiquetas[$campo])) continue;
            $mensajes[$campo] = $campo === 'seguroSocial'
                ? 'Revisa el NSS: debe contener 11 dígitos.'
                : 'Revisa el campo: '.$etiquetas[$campo].'.';
        }
        return array_values($mensajes);
    }

    public static function detener(array $filas, int $i, bool $incierto): array
    {
        foreach ($filas as $k => &$f) {
            if ($k === $i && $incierto) $f['estado'] = 'incierto';
            elseif (in_array($f['estado'], ['pendiente','preparado','revisando','enviando'], true)) $f['estado'] = 'no_procesado';
        }
        unset($f);
        return $filas;
    }

    public static function publico(array $fila): array
    {
        // Explicit allowlist; no encrypted tokens, fingerprints, mapping or raw payload.
        return array_intersect_key($fila, array_flip(['id','nombre','numero','tipo','estado','mensajes','cambios','salarioMensual']));
    }
}

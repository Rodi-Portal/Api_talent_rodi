<?php

declare(strict_types=1);

namespace App\Services\Integrations\Crol;

use InvalidArgumentException;

/** Borrador económico: nunca autoriza escrituras ni determina importes fiscales. */
final class CrolPrenominaConceptosMapper
{
    private const MAPA = [
        'sueldo_base' => ['101', '001', 'SUELDO ORDINARIO'],
        'horas_dobles' => ['105', '019', 'HORAS EXTRAS DOBLES'],
        'horas_triples' => ['106', '019', 'HORAS EXTRAS TRIPLES'],
        'festivos' => ['038', '038', 'DÍAS FESTIVOS'],
        'prima' => ['108', '021', 'PRIMA VACACIONAL'],
        'aguinaldo' => ['112', '002', 'AGUINALDO'],
    ];

    public static function indexar(array $catalogo): array
    {
        $indice = [];
        foreach ($catalogo as $concepto) {
            if (!is_array($concepto)) throw new InvalidArgumentException('Catálogo inválido.');
            $key = ($concepto['operacion'] ?? '').':'.($concepto['clave'] ?? '').':'.($concepto['tipoOperacionClave'] ?? '');
            $indice[$key][] = $concepto;
        }
        return $indice;
    }

    private static function numero(array $fila, string $campo, bool $requerido = false): float
    {
        $v = $fila[$campo] ?? null;
        if ($v === null && !$requerido) return 0.0;
        if (!is_numeric($v) || !is_finite((float) $v) || (float) $v < 0 || (float) $v > 99999999.99) {
            throw new InvalidArgumentException('Revisa el valor guardado de '.$campo.'.');
        }
        return (float) $v;
    }

    private static function dinero(float $v): int
    {
        if (!is_finite($v) || $v < 0 || $v > 99999999.99) throw new InvalidArgumentException('Importe fuera de rango.');
        return (int) round($v * 100, 0, PHP_ROUND_HALF_UP);
    }

    public static function preparar(array $fila, array $remoto, array $indice): array
    {
        $errores = [];
        $conceptos = [];
        $total = 0;
        $add = static function (string $campo, string $mensaje) use (&$errores): void { $errores[] = ['campo' => $campo, 'mensaje' => $mensaje]; };
        $emitir = static function (string $campo, int $centavos) use ($indice, &$conceptos, &$total, $add): void {
            if ($centavos === 0) return;
            [$clave, $sat, $nombre] = self::MAPA[$campo];
            $items = $indice['1:'.$clave.':'.$sat] ?? [];
            $c = count($items) === 1 ? $items[0] : null;
            if (!$c || !is_int($c['conceptoId'] ?? null) || $c['conceptoId'] <= 0 || trim((string) ($c['descripcion'] ?? '')) !== $nombre) {
                $add($campo, 'No se encontró una equivalencia única y reconocida en el catálogo CROL.');
                return;
            }
            $conceptos[] = ['conceptoId' => $c['conceptoId'], 'claveConcepto' => $clave, 'tipoConcepto' => 1,
                'nombreConcepto' => $nombre, 'importe' => $centavos / 100];
            $total += $centavos;
        };
        try {
            $n = static fn (string $campo, bool $required = false): float => self::numero($fila, $campo, $required);
            $base = self::dinero($n('sueldo_base', true));
            if ($base === 0) $add('sueldo_base', 'Revisa el sueldo base del periodo.');
            $emitir('sueldo_base', $base);
            $horas = $n('horas_extras');
            $tarifa = $n('pago_horas_extra');
            if ($horas > 0) {
                if (!isset($fila['horas_extras_dobles'], $fila['horas_extras_triples'])) {
                    $add('horas_extras', 'Confirma las horas triples (escribe cero si todas son dobles) en la prenómina.');
                } else {
                    $dobles = $n('horas_extras_dobles', true);
                    $triples = $n('horas_extras_triples', true);
                    $tarifaTriple = $n('pago_horas_extra_triple', true);
                    $diario = self::numero($remoto, 'salarioDiario', true);
                    $jornada = self::numero($remoto, 'horas', true);
                    if (abs($dobles + $triples - $horas) > 0.0000005 || $jornada <= 0 || $diario <= 0
                        || ($dobles > 0 && self::dinero($tarifa) !== self::dinero($diario / $jornada * 2))
                        || ($triples > 0 && abs(self::dinero($tarifaTriple) - self::dinero($diario / $jornada * 3)) > 1)) {
                        $add('horas_extras', 'Revisa las horas y tarifas: no coinciden con el salario y jornada registrados en CROL.');
                    } else {
                        $emitir('horas_dobles', self::dinero($dobles * $tarifa));
                        $emitir('horas_triples', self::dinero($triples * $tarifaTriple));
                    }
                }
            }
            if ($n('pago_horas_extra_triple_a') * $n('horas_extras_triples') > 0) {
                $add('pago_horas_extra_triple_a', 'Revisa los importes complementarios.');
            }
            $emitir('festivos', self::dinero($n('dias_festivos') * $n('pago_dias_festivos')));
            $emitir('prima', self::dinero($n('pago_vacaciones')));
            $emitir('aguinaldo', self::dinero($n('aguinaldo')));
            // No confundir vacaciones con otra percepción salarial ni descontar faltas dos veces.
            foreach (['dias_ausencia', 'dias_vacaciones', 'prestamos', 'sueldo_asimilado', 'sueldo_total_a', 'pago_vacaciones_a', 'aguinaldo_a'] as $campo) {
                if ($n($campo) > 0) $add($campo, 'Este movimiento aún requiere una equivalencia de nómina confirmada.');
            }
            foreach (['pago_horas_extra_a' => 'horas_extras', 'pago_dias_festivos_a' => 'dias_festivos', 'descuento_ausencias_a' => 'dias_ausencia'] as $rate => $quantity) {
                if ($n($rate) * $n($quantity) > 0) $add($rate, 'Revisa los importes complementarios.');
            }
            foreach (['prestaciones_extra', 'deducciones_extra', 'prestaciones_extra_a', 'deducciones_extra_a'] as $campo) {
                $items = $fila[$campo] ?? [];
                if (is_string($items)) $items = json_decode($items, true, 512, JSON_THROW_ON_ERROR);
                if ($items !== [] && $items !== null) $add($campo, 'Falta resolver los conceptos adicionales.');
            }
            $guardado = self::dinero($n('sueldo_total_t', true));
            if ($total !== $guardado) $add('total', 'La suma de conceptos propuestos no coincide con el total guardado.');
            if (self::dinero($n('sueldo_total', true)) !== $guardado) $add('total_ordinario', 'El total ordinario requiere revisión.');
        } catch (InvalidArgumentException|\JsonException $e) {
            $add('conceptos', 'Revisa los importes y conceptos económicos guardados.');
        }
        return ['conceptos_propuestos' => $conceptos, 'total_propuesto' => $total / 100, 'errores' => $errores];
    }
}

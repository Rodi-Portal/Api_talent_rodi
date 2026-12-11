<?php

namespace App\Services\Nomina;

use InvalidArgumentException;

/** Cálculo económico de TalentSafe; no determina impuestos ni timbra. */
final class PrenominaCalculator
{
    private const QUANTITIES = ['horas_extras', 'dias_festivos', 'dias_ausencia', 'dias_vacaciones'];

    private const RATES = [
        'pago_horas_extra' => 'pago_hora_extra',
        'pago_horas_extra_a' => 'pago_hora_extra_a',
        'pago_dias_festivos' => 'pago_dia_festivo',
        'pago_dias_festivos_a' => 'pago_dia_festivo_a',
        'descuento_ausencias' => 'descuento_ausencia',
        'descuento_ausencias_a' => 'descuento_ausencia_a',
        'prima_vacacional' => 'prima_vacacional',
    ];

    private const EXTRAS = ['prestaciones_extra', 'prestaciones_extra_a', 'deducciones_extra', 'deducciones_extra_a'];

    private static function label(string $field): string
    {
        return match ($field) {
            'sueldo_base' => 'sueldo base', 'sueldo_asimilado' => 'sueldo complementario',
            'sueldo_diario' => 'sueldo diario',
            'horas_extras' => 'horas extras', 'dias_festivos' => 'días festivos',
            'dias_ausencia' => 'días de ausencia', 'dias_vacaciones' => 'días de vacaciones',
            'pago_horas_extra' => 'tarifa de horas extras', 'pago_horas_extra_a' => 'tarifa complementaria de horas extras',
            'pago_dias_festivos' => 'tarifa de días festivos', 'pago_dias_festivos_a' => 'tarifa complementaria de días festivos',
            'descuento_ausencias' => 'descuento por ausencia', 'descuento_ausencias_a' => 'descuento complementario por ausencia',
            'prima_vacacional' => 'factor de prima vacacional', 'pago_vacaciones' => 'prima vacacional',
            'pago_vacaciones_a' => 'prima vacacional complementaria',
            'aguinaldo' => 'aguinaldo', 'aguinaldo_a' => 'aguinaldo complementario', 'prestamos' => 'préstamos',
            'prestaciones_extra' => 'percepciones adicionales', 'prestaciones_extra_a' => 'percepciones complementarias',
            'deducciones_extra' => 'deducciones adicionales', 'deducciones_extra_a' => 'deducciones complementarias',
            'sueldo_total' => 'total ordinario', 'sueldo_total_a' => 'total complementario', 'sueldo_total_t' => 'total general',
            default => 'concepto económico',
        };
    }

    private static function number(mixed $value, string $field, int $scale = 2, bool $signed = false): float
    {
        $value ??= 0;
        $limit = $scale === 6 ? 999999.999999 : 99999999.99;
        if (! is_numeric($value) || ! is_finite((float) $value)
            || abs((float) $value) > $limit || (! $signed && (float) $value < 0)) {
            throw new InvalidArgumentException('Revise el valor de ' . self::label($field) . '; está fuera del rango permitido.');
        }

        return round((float) $value, $scale, PHP_ROUND_HALF_UP);
    }

    private static function checkAmount(array $incoming, string $field, float $expected, int $toleranceCents = 0): void
    {
        if (! array_key_exists($field, $incoming)) {
            return;
        }
        $actual = self::number($incoming[$field], $field);
        if (abs((int) round($actual * 100) - (int) round($expected * 100)) > $toleranceCents) {
            throw new InvalidArgumentException('El importe de ' . self::label($field) . ' no coincide con el cálculo. Recargue la prenómina y revise los conceptos.');
        }
    }

    private static function sumExtras(mixed $items, string $field): float
    {
        if ($items === null || $items === '') {
            return 0;
        }
        // Para el guardado individual pueden existir conceptos complementarios previos.
        if (is_string($items)) {
            $items = json_decode($items, true, 512, JSON_THROW_ON_ERROR);
        }
        if (! is_array($items) || ! array_is_list($items)) {
            throw new InvalidArgumentException('Revise los conceptos guardados en ' . self::label($field) . '.');
        }
        $sum = 0.0;
        foreach ($items as $item) {
            if (! is_array($item) || ! is_string($item['nombre'] ?? null) || trim($item['nombre']) === ''
                || ! array_key_exists('valor', $item) || ! is_numeric($item['valor'])
                || ! is_finite((float) $item['valor']) || abs((float) $item['valor']) > 99999999.99) {
                throw new InvalidArgumentException('Existe un concepto inválido en ' . self::label($field) . '. Revise su nombre e importe.');
            }
            // El JSON conserva los valores capturados. El total monetario se redondea al final.
            $sum += (float) $item['valor'];
        }

        return $sum;
    }

    // La tarifa configurada para horas dobles se conserva; la triple es 1.5 veces esa tarifa.
    public static function tarifaTriple(mixed $doble): float
    {
        return self::number(self::number($doble, 'pago_horas_extra') * 1.5, 'pago_horas_extra_triple');
    }

    public static function prepare(array $incoming, array $saved, array $laboral): array
    {
        $values = array_replace($saved, $incoming);
        $result = $incoming;
        foreach (self::QUANTITIES as $field) {
            $result[$field] = self::number($values[$field] ?? null, $field, 6);
        }
        foreach (self::RATES as $field => $source) {
            $fallback = match ($field) {
                'descuento_ausencias' => $laboral['sueldo_diario'] ?? 0,
                'descuento_ausencias_a' => $laboral['sueldo_asimilado'] ?? 0,
                default => 0,
            };
            $expected = self::number($saved[$field] ?? $laboral[$source] ?? $fallback, $field);
            self::checkAmount($incoming, $field, $expected);
            $result[$field] = $expected;
        }
        // NULL conserva el significado histórico: horas acumuladas sin clasificación confirmada.
        $triple = $values['horas_extras_triples'] ?? null;
        $totalHoras = $result['horas_extras'];
        if (!array_key_exists('horas_extras_triples', $incoming) && isset($saved['horas_extras_triples'])
            && $totalHoras !== self::number($saved['horas_extras'] ?? 0, 'horas_extras', 6)) {
            throw new InvalidArgumentException('Confirme nuevamente la clasificación de horas extras.');
        }
        $dobles = $totalHoras;
        $triples = 0.0;
        $tarifaTriple = 0.0;
        $tarifaTripleA = 0.0;
        if ($triple !== null && $triple !== '') {
            $triples = self::number($triple, 'horas_extras_triples', 6);
            if ($triples > $totalHoras) {
                throw new InvalidArgumentException('Las horas triples no pueden exceder las horas extras totales.');
            }
            $dobles = round($totalHoras - $triples, 6);
            if ($totalHoras > 0 && $result['pago_horas_extra'] <= 0 && $result['pago_horas_extra_a'] <= 0) {
                throw new InvalidArgumentException('Configure la tarifa de horas extras en Datos laborales.');
            }
            $tarifaTriple = isset($saved['pago_horas_extra_triple'])
                ? self::number($saved['pago_horas_extra_triple'], 'pago_horas_extra_triple')
                : self::tarifaTriple($result['pago_horas_extra']);
            $tarifaTripleA = isset($saved['pago_horas_extra_triple_a'])
                ? self::number($saved['pago_horas_extra_triple_a'], 'pago_horas_extra_triple_a')
                : self::tarifaTriple($result['pago_horas_extra_a']);
            $result['horas_extras_dobles'] = $dobles;
            $result['horas_extras_triples'] = $triples;
            $result['pago_horas_extra_triple'] = $tarifaTriple;
            $result['pago_horas_extra_triple_a'] = $tarifaTripleA;
        } else {
            $result['horas_extras_dobles'] = null;
            $result['horas_extras_triples'] = null;
            $result['pago_horas_extra_triple'] = null;
            $result['pago_horas_extra_triple_a'] = null;
        }
        foreach (['sueldo_base', 'sueldo_asimilado', 'aguinaldo', 'aguinaldo_a', 'prestamos'] as $field) {
            $result[$field] = self::number($values[$field] ?? null, $field);
        }

        $sameVacation = isset($saved['dias_vacaciones'], $saved['prima_vacacional'])
            && self::number($saved['dias_vacaciones'], 'dias_vacaciones', 6) === $result['dias_vacaciones']
            && self::number($saved['prima_vacacional'], 'prima_vacacional') === $result['prima_vacacional'];
        foreach (['pago_vacaciones' => 'sueldo_diario', 'pago_vacaciones_a' => 'sueldo_asimilado'] as $field => $source) {
            $amount = $sameVacation && isset($saved[$field])
                ? $saved[$field]
                : $result['dias_vacaciones'] * self::number($laboral[$source] ?? 0, $source) * $result['prima_vacacional'];
            $expected = self::number($amount, $field);
            self::checkAmount($incoming, $field, $expected, 1);
            $result[$field] = $expected;
        }

        $extras = [];
        foreach (self::EXTRAS as $field) {
            $extras[$field] = self::sumExtras($values[$field] ?? null, $field);
        }

        $base = $result['sueldo_base']
            + $dobles * $result['pago_horas_extra'] + $triples * $tarifaTriple
            + $result['dias_festivos'] * $result['pago_dias_festivos']
            + $result['pago_vacaciones'] + $result['aguinaldo'] + $extras['prestaciones_extra']
            - $result['dias_ausencia'] * $result['descuento_ausencias']
            - $result['prestamos'] - $extras['deducciones_extra'];
        $complemento = $result['sueldo_asimilado']
            + $dobles * $result['pago_horas_extra_a'] + $triples * $tarifaTripleA
            + $result['dias_festivos'] * $result['pago_dias_festivos_a']
            + $result['pago_vacaciones_a'] + $result['aguinaldo_a'] + $extras['prestaciones_extra_a']
            - $result['dias_ausencia'] * $result['descuento_ausencias_a'] - $extras['deducciones_extra_a'];

        $result['sueldo_total'] = self::number(round($base, 2), 'sueldo_total');
        $result['sueldo_total_a'] = self::number(round($complemento, 2), 'sueldo_total_a');
        $result['sueldo_total_t'] = self::number($result['sueldo_total'] + $result['sueldo_total_a'], 'sueldo_total_t');
        // Vue redondea el total al final; se admiten solo diferencias de centavos
        // por redondeo de la prima/aguinaldo y el total combinado. Se persiste el cálculo del servidor.
        foreach (['sueldo_total', 'sueldo_total_a', 'sueldo_total_t'] as $field) {
            self::checkAmount($incoming, $field, $result[$field], 2);
        }

        return $result;
    }
}

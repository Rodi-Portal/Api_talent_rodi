<?php

namespace App\Services\Empleados;

use Illuminate\Validation\ValidationException;

final class HorasSemanales
{
    public static function normalizar(mixed $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        if ((!is_string($valor) && !is_int($valor) && !is_float($valor))
            || !preg_match('/\A[0-9]+(?:\.[0-9]{1,2})?\z/', (string) $valor)
            || (float) $valor > 168) {
            throw ValidationException::withMessages([
                'horasSemana' => 'Las horas semanales deben estar entre 0 y 168, con hasta dos decimales.',
            ]);
        }
        return number_format((float) $valor, 2, '.', '');
    }

    // Las plantillas anteriores y las celdas vacías no modifican el valor guardado.
    public static function desdeImportacion(mixed $valor): array
    {
        if (is_string($valor)) {
            $valor = trim($valor);
            if ($valor === '' || $valor === '--') {
                return [];
            }
            if (preg_match('/\A[0-9]+,[0-9]{1,2}\z/', $valor)) {
                $valor = str_replace(',', '.', $valor);
            }
        }
        return $valor === null ? [] : ['horas_semana' => self::normalizar($valor)];
    }
}

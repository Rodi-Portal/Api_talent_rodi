<?php

declare(strict_types=1);

namespace App\Services\Integrations\Crol;

/** Fechas civiles: conservar el dia que declara cada sistema, sin convertir a UTC. */
final class CrolEmpleadoFecha
{
    public static function dia(mixed $valor): ?string
    {
        if ($valor instanceof \DateTimeInterface) {
            $valor = $valor->format('Y-m-d');
        }
        if (!is_string($valor) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,7})?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)?)?$/D', $valor, $m)) {
            return null;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? substr($valor, 0, 10) : null;
    }

    public static function payload(mixed $valor): ?string
    {
        $dia = self::dia($valor);
        if ($dia === null) return null;
        // Medianoche civil en Mexico, con desplazamiento historico de la zona.
        return (new \DateTimeImmutable($dia . ' 00:00:00', new \DateTimeZone('America/Mexico_City')))->format('Y-m-d\TH:i:sP');
    }

    public static function equivalentes(mixed $a, mixed $b): bool
    {
        if ($a === null || $a === '' || $b === null || $b === '') {
            return ($a === null || $a === '') && ($b === null || $b === '');
        }
        $dia = self::dia($a);
        return $dia !== null && $dia === self::dia($b);
    }
}

<?php

namespace App\Services\Nomina;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/** Días de remuneración fija, independientes del rango natural de incidencias. */
final class PrenominaDiasPago
{
    public static function calcular(DateTimeInterface $inicio, DateTimeInterface $fin, string $periodicidad, string $tipo): int
    {
        $i = new DateTimeImmutable($inicio->format('Y-m-d'));
        $f = new DateTimeImmutable($fin->format('Y-m-d'));
        if ($f < $i) {
            throw new InvalidArgumentException('Las fechas del periodo no son válidas.');
        }
        $naturales = (int) $i->diff($f)->days + 1;
        if ($tipo !== 'ordinaria') {
            return $naturales;
        }
        $mismoMes = $i->format('Y-m') === $f->format('Y-m');
        $diaInicio = (int) $i->format('j');
        $diaFin = (int) $f->format('j');
        $finMes = $diaFin === (int) $f->format('t');

        if ($periodicidad === '04' && $mismoMes
            && (($diaInicio === 1 && $diaFin === 15) || ($diaInicio === 16 && $finMes))) {
            return 15;
        }
        if ($periodicidad === '05' && $mismoMes && $diaInicio === 1 && $finMes) {
            return 30;
        }
        // Semanas, catorcenas y decenas completas ya tienen 7, 14 y 10 días.
        // No convertir rangos parciales, bimestres ni otras modalidades sin una regla acordada.
        return $naturales;
    }
}

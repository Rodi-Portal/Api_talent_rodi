<?php
namespace App\Services\Empleados\Configuracion;

use DateTimeImmutable;
use DateTimeZone;

class CalculoVacacionesService
{
    public function fecha(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('America/Mexico_City'));
        return $date && $date->format('Y-m-d') === $value && (int) $date->format('Y') >= 1900 ? $date : null;
    }

    public function calcular(string $ingreso, string $hoy, int $extras): ?array
    {
        $hire = $this->fecha($ingreso);
        $today = $this->fecha($hoy);
        if (!$hire || !$today || $hire > $today) return null;
        $year = (int) $today->format('Y');
        $anniversary = $this->aniversario($hire, $year);
        if ($anniversary > $today) $anniversary = $this->aniversario($hire, --$year);
        $years = $year - (int) $hire->format('Y');
        $base = $years <= 0 ? 0 : ($years <= 5 ? 10 + 2 * $years : 22 + 2 * intdiv($years - 6, 5));
        return ['antiguedad' => $years, 'periodo' => $years > 0 ? $year : null,
            'aniversario' => $years > 0 ? $anniversary->format('Y-m-d') : null,
            'dias_base' => $base, 'dias_adicionales' => $years > 0 ? $extras : 0,
            'dias_referencia' => $base + ($years > 0 ? $extras : 0)];
    }

    private function aniversario(DateTimeImmutable $hire, int $year): DateTimeImmutable
    {
        $first = $hire->setDate($year, (int) $hire->format('m'), 1);
        return $first->setDate($year, (int) $hire->format('m'), min((int) $hire->format('d'), (int) $first->format('t')));
    }
}

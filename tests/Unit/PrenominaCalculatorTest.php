<?php

namespace Tests\Unit;

use App\Services\Nomina\PrenominaCalculator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PrenominaCalculatorTest extends TestCase
{
    private function laboral(): array
    {
        return [
            'sueldo_diario' => 500, 'sueldo_asimilado' => 100,
            'pago_hora_extra' => 80, 'pago_hora_extra_a' => 20,
            'pago_dia_festivo' => 400, 'pago_dia_festivo_a' => 100,
            'descuento_ausencia' => 500, 'descuento_ausencia_a' => 100,
            'prima_vacacional' => .25,
        ];
    }

    private function datos(): array
    {
        return [
            'sueldo_base' => 7500, 'sueldo_asimilado' => 1500,
            'horas_extras' => 2.5, 'dias_festivos' => 1, 'dias_ausencia' => .25,
            'dias_vacaciones' => .5, 'aguinaldo' => 100, 'aguinaldo_a' => 40, 'prestamos' => 50,
            'prestaciones_extra' => [['nombre' => 'Bono', 'valor' => 250]],
            'prestaciones_extra_a' => [['nombre' => 'Bono complementario', 'valor' => 70]],
            'deducciones_extra' => [['nombre' => 'Descuento', 'valor' => 30]],
            'deducciones_extra_a' => [['nombre' => 'Descuento complementario', 'valor' => 10]],
            'sueldo_total' => 8307.50, 'sueldo_total_a' => 1737.50, 'sueldo_total_t' => 10045,
        ];
    }

    public function test_calcula_ambos_sueldos_con_incidencias_fraccionarias(): void
    {
        $r = PrenominaCalculator::prepare($this->datos(), [], $this->laboral());
        self::assertSame(62.5, $r['pago_vacaciones']);
        self::assertSame(12.5, $r['pago_vacaciones_a']);
        self::assertSame(8307.5, $r['sueldo_total']);
        self::assertSame(1737.5, $r['sueldo_total_a']);
        self::assertSame(10045.0, $r['sueldo_total_t']);
    }

    public function test_rechaza_total_manipulado(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PrenominaCalculator::prepare(array_replace($this->datos(), ['sueldo_total' => 9000]), [], $this->laboral());
    }

    public function test_rechaza_tarifa_manipulada(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PrenominaCalculator::prepare($this->datos() + ['pago_horas_extra' => 900], [], $this->laboral());
    }

    public function test_rechaza_prima_vacacional_manipulada(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PrenominaCalculator::prepare($this->datos() + ['pago_vacaciones' => 5000], [], $this->laboral());
    }

    public function test_conserva_tarifas_y_prima_historicas_al_cambiar_laborales(): void
    {
        $saved = PrenominaCalculator::prepare($this->datos(), [], $this->laboral());
        $laboral = array_replace($this->laboral(), ['sueldo_diario' => 650, 'pago_hora_extra' => 90, 'prima_vacacional' => .3]);
        $r = PrenominaCalculator::prepare($saved, $saved, $laboral);
        self::assertSame(80.0, $r['pago_horas_extra']);
        self::assertSame(62.5, $r['pago_vacaciones']);
        self::assertSame(10045.0, $r['sueldo_total_t']);
    }

    public function test_respeta_descuento_cero(): void
    {
        $laboral = array_replace($this->laboral(), ['descuento_ausencia' => 0, 'descuento_ausencia_a' => 0]);
        $r = PrenominaCalculator::prepare(['sueldo_base' => 7500, 'dias_ausencia' => .5, 'descuento_ausencias' => 0], [], $laboral);
        self::assertSame(0.0, $r['descuento_ausencias']);
        self::assertSame(7500.0, $r['sueldo_total_t']);
    }

    public function test_rechaza_conceptos_invalidos_y_cantidades_negativas(): void
    {
        foreach ([['prestaciones_extra' => [['nombre' => 'Bono', 'valor' => 'no numérico']]], ['dias_ausencia' => -1], ['horas_extras' => INF]] as $data) {
            try {
                PrenominaCalculator::prepare($data, [], $this->laboral());
                self::fail('Se aceptó un dato inválido.');
            } catch (InvalidArgumentException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
    }

    public function test_normaliza_diferencias_minimas_de_redondeo(): void
    {
        $r = PrenominaCalculator::prepare(['sueldo_base' => 100, 'sueldo_total' => 100.01], [], $this->laboral());
        self::assertSame(100.0, $r['sueldo_total']);
    }
}

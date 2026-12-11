<?php

declare(strict_types=1);

namespace App\Services\Integrations\Crol;

use App\Models\Auth\AdministradorAuth;
use InvalidArgumentException;

/** Prepara una solicitud interna; no reserva, no realiza POST y no autoriza timbrado. */
final class CrolPrenominaPlanEnvio
{
    public function __construct(private CrolPrenominaPrevalidacionService $prevalidacion, private CrolPrenominaEnvios $envios) {}

    public function simular(AdministradorAuth $admin, int $periodoId, array $seleccion): array
    {
        $revision = $this->prevalidacion->prepararRevision($admin, $periodoId);
        return self::construir($revision, $this->envios->estados($revision), $seleccion);
    }

    /** Solo datos obtenidos y validados por el servidor; nunca recibir revision ni estados del navegador. */
    public static function construir(array $revision, array $estados, array $seleccion): array
    {
        if (!array_is_list($seleccion) || count($seleccion) !== 1 || !is_int($seleccion[0]) || $seleccion[0] <= 0) {
            throw new InvalidArgumentException('La prueba inicial admite un solo empleado.');
        }
        $id = $seleccion[0];
        $filas = array_values(array_filter($revision['empleados'] ?? [], static fn ($e) => ($e['empleado_id'] ?? null) === $id));
        if (count($filas) !== 1 || !array_key_exists($id, $estados) || $estados[$id] !== null
            || ($filas[0]['estado'] ?? null) !== 'prevalidado' || ($filas[0]['errores'] ?? null) !== []) {
            throw new InvalidArgumentException('El empleado no está disponible para la prueba.');
        }
        $e = $filas[0];
        $ano = self::id($revision['ano'] ?? null);
        $periodo = self::id($revision['periodo'] ?? null);
        $tipo = self::id($revision['_tipo_nomina_id'] ?? null);
        $grupo = self::id($e['_grupo_id'] ?? null);
        $externo = self::id($e['_externo_id'] ?? null);
        if ($ano < 2000 || $ano > 2100 || $periodo > 24 || $tipo !== 1) {
            throw new InvalidArgumentException('Periodo ordinario quincenal requerido.');
        }
        $numero = $e['numero_empleado'] ?? null;
        $conceptos = $e['conceptos_propuestos'] ?? null;
        if (!is_string($numero) || trim($numero) === '' || !is_array($conceptos) || !array_is_list($conceptos) || !$conceptos) {
            throw new InvalidArgumentException('Conceptos o número de empleado inválidos.');
        }
        $total = 0; $items = []; $ids = []; $claves = [];
        foreach ($conceptos as $c) {
            $cid = self::id($c['conceptoId'] ?? null);
            $clave = $c['claveConcepto'] ?? null;
            $nombre = $c['nombreConcepto'] ?? null;
            if ($cid > 2147483647 || ($c['tipoConcepto'] ?? null) !== 1 || !is_string($clave) || trim($clave) === ''
                || !is_string($nombre) || trim($nombre) === '' || isset($ids[$cid]) || isset($claves[$clave])) {
                throw new InvalidArgumentException('Concepto duplicado o fuera del alcance de la prueba.');
            }
            $importe = self::centavos($c['importe'] ?? null);
            $total += $importe;
            $ids[$cid] = true; $claves[$clave] = true;
            // Los importes fiscales, fórmulas y sueldoBase opcional no se inventan.
            $items[] = ['conceptoId'=>$cid,'claveConcepto'=>$clave,'tipoConcepto'=>1,'nombreConcepto'=>$nombre,'importe'=>number_format($importe / 100, 2, '.', '')];
        }
        if (!isset($claves['101']) || $total !== self::centavos($e['total_guardado'] ?? null)
            || $total !== self::centavos($e['total_propuesto'] ?? null)) {
            throw new InvalidArgumentException('El total de conceptos no coincide con la prenómina.');
        }
        $payload = ['grupoNominaId'=>(string) $grupo,'nombre'=>sprintf('TalentSafe %d Q%02d G%d', $ano, $periodo, $grupo),
            'periodicidadId'=>'4','tipoNominaId'=>'1','ano'=>$ano,'periodo'=>$periodo,
            'empleados'=>[['empleadoId'=>$externo,'empleadoNumero'=>$numero,'conceptos'=>$items]]];
        $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $reserva = ['portal_id'=>self::id($revision['_portal_id'] ?? null),'client_id'=>self::id($revision['cliente_id'] ?? null),
            'local_period_id'=>self::id($revision['periodo_id'] ?? null),'local_employee_id'=>$id,
            'connection_id'=>self::id($revision['_connection_id'] ?? null),'organization_id'=>self::id($revision['_organization_id'] ?? null),
            'external_employee_id'=>$externo,'payroll_group_id'=>$grupo,'fiscal_year'=>$ano,'fiscal_period'=>$periodo,'payroll_type'=>$tipo,
            'payload_hash'=>$hash];
        return ['simulacion'=>true,'envio_habilitado'=>false,'total'=>number_format($total / 100, 2, '.', ''),'payload'=>$payload,'reserva_propuesta'=>$reserva];
    }

    private static function id(mixed $value): int
    {
        if (!is_int($value) && !is_string($value)) throw new InvalidArgumentException('Identificador inválido.');
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if ($id === false) throw new InvalidArgumentException('Identificador inválido.');
        return $id;
    }

    private static function centavos(mixed $value): int
    {
        if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric($value)) throw new InvalidArgumentException('Importe inválido.');
        $n = (float) $value;
        if (!is_finite($n) || $n <= 0 || $n > 9999999999.99 || abs($n - round($n, 2)) > 0.000001) throw new InvalidArgumentException('Importe inválido.');
        return (int) round($n * 100);
    }
}

<?php

namespace App\Services\Asistencia;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Consulta de condiciones de festivos para Comunicación Interna; no genera incidencias. */
final class FestivosAsistenciaService
{
    public function __construct(private string $conn = 'portal_main') {}

    /**
     * El llamador debe autorizar el acceso al cliente. Este servicio verifica también
     * el ámbito del empleado y utiliza exclusivamente su política efectiva del día.
     * Una ausencia de configuración no certifica que la fecha sea laborable.
     */
    public function resolverDia(int $portal, int $cliente, int $empleado, string $fecha): array
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $fecha);
        if (!$date || $date->format('Y-m-d') !== $fecha || min($portal, $cliente, $empleado) <= 0) {
            throw new InvalidArgumentException('Ámbito o fecha inválidos.');
        }
        $db = DB::connection($this->conn);
        if (!$db->table('empleados')->where('id', $empleado)
            ->where('id_portal', $portal)->where('id_cliente', $cliente)->exists()) {
            throw new InvalidArgumentException('Empleado fuera del ámbito solicitado.');
        }

        $comunes = $db->table('festivos_cliente as a')
            ->join('festivos_catalogo as f', function ($join) {
                $join->on('a.id_festivo', '=', 'f.id')->on('a.id_portal', '=', 'f.id_portal');
            })
            ->where('a.id_portal', $portal)->where('a.id_cliente', $cliente)
            ->where('a.activo', 1)->where('f.fecha', $fecha)
            ->get(['f.id', 'f.nombre', 'a.es_laborado'])->map(fn ($r) => (array) $r)->all();

        $politica = (new ResolverPolitica($this->conn))->getEffectivePolicy($portal, $cliente, $empleado, $fecha);
        $idPolitica = isset($politica['id']) ? (int) $politica['id'] : null;
        $anteriores = $idPolitica === null ? [] : $db->table('politica_festivos')
            ->where('id_politica_asistencia', $idPolitica)->where('fecha', $fecha)
            ->get(['id', 'nombre', 'es_laborado'])->map(fn ($r) => (array) $r)->all();

        return self::conciliar($comunes, $anteriores) + ['id_politica' => $idPolitica];
    }

    /** No modificar, ampliar ni suprimir excepciones antiguas automáticamente. */
    public static function conciliar(array $comunes, array $anteriores): array
    {
        $base = ['calendario_empleados' => $comunes, 'politica_anterior' => $anteriores];
        $registros = array_merge($comunes, $anteriores);
        if (!$registros) {
            return ['estado' => 'sin_festivo_configurado', 'es_laborado' => null, 'origen' => null] + $base;
        }
        $valores = [];
        foreach ($registros as $r) {
            if (!in_array($r['es_laborado'] ?? null, [0, 1, '0', '1', false, true], true)) {
                return ['estado' => 'conflicto', 'es_laborado' => null, 'origen' => null] + $base;
            }
            $valores[(int) $r['es_laborado']] = true;
        }
        if (count($valores) !== 1) {
            return ['estado' => 'conflicto', 'es_laborado' => null, 'origen' => null] + $base;
        }
        return ['estado' => 'festivo', 'es_laborado' => (bool) array_key_first($valores),
            'origen' => $comunes && $anteriores ? 'ambos' : ($comunes ? 'calendario_empleados' : 'politica_anterior')] + $base;
    }
}

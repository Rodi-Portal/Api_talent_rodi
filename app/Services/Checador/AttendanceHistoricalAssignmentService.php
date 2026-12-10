<?php

namespace App\Services\Checador;

use App\Models\Comunicacion360\Checador\ChecadorAsignacion;
use Illuminate\Support\Collection;

/**
 * Recupera exclusivamente referencias originales de una jornada ya delimitada.
 * No determina la asignacion vigente ni reconstruye versiones del horario.
 */
class AttendanceHistoricalAssignmentService
{
    public function resolver(
        int $idPortal,
        int $idCliente,
        int $idEmpleado,
        Collection $checadas,
        ?Collection $asignacionesPrecargadas = null
    ): array {
        $resultado = [
            'estado' => 'sin_registros',
            'asignacion' => null,
            'referencias' => [],
            'referencias_no_disponibles' => [],
            'checadas_sin_referencia' => 0,
            'horario_historico_confirmado' => false,
        ];

        // El llamador delimita la jornada (incluidos turnos nocturnos).
        // Nunca combinar registros de empleados o clientes diferentes.
        $pertenece = static fn ($item): bool =>
            (int) $item->id_portal === $idPortal &&
            (int) $item->id_cliente === $idCliente &&
            (int) $item->id_empleado === $idEmpleado;

        if ($idPortal <= 0 || $idCliente <= 0 || $idEmpleado <= 0 ||
            $checadas->contains(fn ($item) => ! $pertenece($item))) {
            $resultado['estado'] = 'contexto_invalido';
            return $resultado;
        }

        if ($checadas->isEmpty()) {
            return $resultado;
        }

        $ids = $checadas->map(fn ($item) => (int) $item->id_asignacion)
            ->filter(fn ($id) => $id > 0)->unique()->sort()->values()->all();
        $resultado['referencias'] = $ids;
        $resultado['checadas_sin_referencia'] = $checadas
            ->filter(fn ($item) => (int) $item->id_asignacion <= 0)->count();

        if ($ids === []) {
            $resultado['estado'] = 'sin_referencia';
            return $resultado;
        }

        // No filtrar por activa: se consulta una referencia registrada, no
        // se habilita una asignacion antigua para capturar nuevas checadas.
        $asignaciones = $asignacionesPrecargadas ?? ChecadorAsignacion::query()
            ->where('id_portal', $idPortal)
            ->where('id_cliente', $idCliente)
            ->where('id_empleado', $idEmpleado)
            ->whereIn('id', $ids)
            ->get();

        $validas = $asignaciones->filter(fn ($item) =>
            $pertenece($item) && in_array((int) $item->id, $ids, true)
        )->keyBy(fn ($item) => (int) $item->id);

        $resultado['referencias_no_disponibles'] = array_values(array_diff(
            $ids, $validas->keys()->map(fn ($id) => (int) $id)->all()
        ));

        if ($resultado['referencias_no_disponibles'] !== []) {
            $resultado['estado'] = 'referencia_no_disponible';
        } elseif (count($ids) > 1) {
            $resultado['estado'] = 'referencias_multiples';
        } else {
            $resultado['estado'] = 'referencia_unica';
            $resultado['asignacion'] = $validas->get($ids[0]);
        }

        // Incluso una referencia unica NO demuestra que el horario actual
        // asociado sea la version que existia al registrar la checada.
        return $resultado;
    }
}

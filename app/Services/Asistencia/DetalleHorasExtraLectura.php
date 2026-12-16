<?php

namespace App\Services\Asistencia;

use Illuminate\Support\Facades\DB;

final class DetalleHorasExtraLectura
{
    /** Recibe exclusivamente IDs de eventos ya autorizados por el controlador. */
    public static function porEventos($ids): array
    {
        $ids = collect($ids)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }
        $result = [];
        foreach ($ids->chunk(500) as $chunk) {
            $rows = DB::connection('portal_main')->table('checador_evento_detalles')
                ->whereIn('id_evento', $chunk->all())
                ->where('tipo_operativo', 'horas_extra')
                ->get(['id_evento', 'hora_inicio', 'hora_fin', 'minutos_detectados', 'minutos_aprobados', 'minutos_pagables'])
                ->groupBy('id_evento');
            foreach ($rows as $eventId => $details) {
                // No inventar un intervalo si el historial es ambiguo.
                if ($details->count() !== 1) {
                    continue;
                }
                $d = $details->first();
                $result[$eventId] = [
                    'hora_inicio' => $d->hora_inicio,
                    'hora_fin' => $d->hora_fin,
                    'minutos_detectados' => $d->minutos_detectados === null ? null : (int) $d->minutos_detectados,
                    'minutos_aprobados' => $d->minutos_aprobados === null ? null : (int) $d->minutos_aprobados,
                    'minutos_pagables' => $d->minutos_pagables === null ? null : (int) $d->minutos_pagables,
                ];
            }
        }
        return $result;
    }
}

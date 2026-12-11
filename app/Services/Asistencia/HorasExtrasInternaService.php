<?php

namespace App\Services\Asistencia;

use App\Services\Empleados\Configuracion\AsignacionesHorasExtrasService;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Registro administrativo de autorizaciones; no evalua ni altera checadas. */
final class HorasExtrasInternaService
{
    public static function intervalo(array $data, int $index): array
    {
        $fail = static function (string $field, string $message) use ($index): never {
            throw ValidationException::withMessages(["eventos.{$index}.{$field}" => $message]);
        };
        if (!in_array($data['autorizacion_confirmada'] ?? null, [true, 1, '1'], true)) {
            $fail('autorizacion_confirmada', 'Confirma expresamente la autorizacion de horas extras.');
        }
        // UTC is used only for comparing civil date/time values, not as the time zone of a checada.
        $parse = static function ($date, $time) {
            if (!is_string($date) || !is_string($time)) return null;
            $value = $date . ' ' . $time;
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value, new DateTimeZone('UTC'));
            return $dt && $dt->format('Y-m-d H:i') === $value ? $dt : null;
        };
        $start = $parse($data['start'] ?? null, $data['hora_inicio'] ?? null);
        $end = $parse($data['end'] ?? null, $data['hora_fin'] ?? null);
        if (!$start || !$end || $end <= $start) {
            $fail('hora_fin', 'Indica fechas y horas validas; el fin debe ser posterior al inicio.');
        }
        $minutes = intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
        if ($minutes >= 1440) {
            $fail('hora_fin', 'Registra un intervalo de menos de 24 horas por evento.');
        }
        return [
            'fecha' => $start->format('Y-m-d'),
            'fecha_fin' => $end->format('Y-m-d'),
            'hora_inicio' => $start->format('H:i:s'),
            'hora_fin' => $end->format('H:i:s'),
            'minutos_aprobados' => $minutes,
        ];
    }

    /** Called inside the existing calendar transaction; serializes Interna authorizations per employee. */
    public function preparar(int $portal, int $client, int $employee, array $data, int $index, ?int $excludeEvent = null): array
    {
        $interval = self::intervalo($data, $index);
        $db = DB::connection('portal_main');
        if (!$db->table('empleados')->where('id', $employee)->where('id_portal', $portal)
            ->where('id_cliente', $client)->where('eliminado', 0)->lockForUpdate()->first(['id'])) {
            throw ValidationException::withMessages(["eventos.{$index}.colaboradorId" => 'El colaborador no esta disponible en esta sucursal.']);
        }
        $start = $interval['fecha'] . ' ' . $interval['hora_inicio'];
        $end = $interval['fecha_fin'] . ' ' . $interval['hora_fin'];
        $previous = (new DateTimeImmutable($interval['fecha'], new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
        // Include previous-day authorizations that could cross midnight. Current reads avoid a stale transaction snapshot.
        $rows = $db->table('calendario_eventos as e')
            ->leftJoin('checador_evento_detalles as d', function ($join) {
                $join->on('d.id_evento', '=', 'e.id')->where('d.tipo_operativo', '=', 'horas_extra');
            })
            ->where('e.id_empleado', $employee)->where('e.id_tipo', 9)->where('e.eliminado', 0)
            ->whereNotIn('e.estado_aprobacion', ['rechazado','cancelado'])
            ->when($excludeEvent !== null, fn ($q) => $q->where('e.id', '<>', $excludeEvent))
            ->where('e.inicio', '<=', $interval['fecha_fin'])->where('e.fin', '>=', $previous)
            ->lockForUpdate()->get(['e.id','e.inicio','e.fin','d.fecha','d.hora_inicio','d.hora_fin']);
        foreach ($rows as $row) {
            if (!$row->fecha || !$row->hora_inicio || !$row->hora_fin) {
                // Legacy event without a structured interval: no implicit conversion or duplicate authorization.
                $conflict = $row->fin >= $interval['fecha'] && $row->inicio <= $interval['fecha_fin'];
            } else {
                $otherStart = $row->fecha . ' ' . $row->hora_inicio;
                $otherEndDate = $row->fecha;
                if ($row->hora_fin <= $row->hora_inicio) {
                    $otherEndDate = (new DateTimeImmutable($row->fecha, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
                }
                $otherEnd = $otherEndDate . ' ' . $row->hora_fin;
                $conflict = $start < $otherEnd && $otherStart < $end;
            }
            if ($conflict) {
                throw ValidationException::withMessages(["eventos.{$index}.hora_inicio" => 'Existe otro evento de horas extras coincidente o sin intervalo definido. Revisalo antes de autorizar.']);
            }
        }
        $interval['politicas_aplicadas'] = $this->validarPoliticas($portal, $client, $employee, $interval, $index, $excludeEvent);
        return $interval;
    }

    /** Reparte minutos civiles en dias calendario; medianoche exacta no ocupa el dia siguiente. */
    public static function minutosPorDia(array $interval): array
    {
        $parse = static function ($date, $time): DateTimeImmutable {
            $value = $date . ' ' . $time;
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
            if (!$dt || $dt->format('Y-m-d H:i:s') !== $value || $dt->format('s') !== '00') {
                throw new \InvalidArgumentException('Intervalo de autorizacion invalido.');
            }
            return $dt;
        };
        $start = $parse($interval['fecha'], $interval['hora_inicio']);
        $end = $parse($interval['fecha_fin'], $interval['hora_fin']);
        $minutes = intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
        if ($minutes <= 0 || $minutes >= 1440 || $minutes !== (int) $interval['minutos_aprobados']) {
            throw new \InvalidArgumentException('Duracion de autorizacion inconsistente.');
        }
        $days = [];
        for ($cursor = $start; $cursor < $end; $cursor = $next) {
            $boundary = $cursor->modify('tomorrow')->setTime(0, 0);
            $next = $boundary < $end ? $boundary : $end;
            $days[$cursor->format('Y-m-d')] = intdiv($next->getTimestamp() - $cursor->getTimestamp(), 60);
        }
        return $days;
    }

    private static function periodos(string $day): array
    {
        $date = new DateTimeImmutable($day, new DateTimeZone('UTC'));
        $monday = $date->modify('monday this week');
        return [
            $monday->format('Y-m-d'), $monday->modify('+6 days')->format('Y-m-d'),
            $date->modify('first day of this month')->format('Y-m-d'),
            $date->modify('last day of this month')->format('Y-m-d'),
        ];
    }

    /** Evalua el presupuesto de autorizaciones, no las horas trabajadas ni el pago. */
    public static function comprobarLimites(array $requested, array $existing, array $policies, int $index): void
    {
        $fail = static function (string $message) use ($index): never {
            throw ValidationException::withMessages(["eventos.{$index}.hora_fin" => $message]);
        };
        $totals = $existing;
        foreach ($requested as $day => $minutes) {
            $totals[$day] = ($totals[$day] ?? 0) + $minutes;
        }
        foreach ($requested as $day => $minutes) {
            $policy = $policies[$day] ?? null;
            if (!$policy) $fail("No hay una politica de horas extras vigente para {$day}. Configurala en Empleados.");
            if ($policy->modo !== 'manual' || (int) $policy->requiere_autorizacion !== 1) {
                $fail("La politica de horas extras no permite esta autorizacion para {$day}.");
            }
            [$weekStart, $weekEnd, $monthStart, $monthEnd] = self::periodos($day);
            $weekly = $monthly = $weeklyDays = 0;
            foreach ($totals as $date => $total) {
                if ($date >= $weekStart && $date <= $weekEnd) {
                    $weekly += $total;
                    if ($total > 0) ++$weeklyDays;
                }
                if ($date >= $monthStart && $date <= $monthEnd) $monthly += $total;
            }
            foreach ([
                ['diario', $totals[$day], $policy->max_minutos_dia, 'minutos'],
                ['semanal', $weekly, $policy->max_minutos_semana, 'minutos'],
                ['mensual', $monthly, $policy->max_minutos_mes, 'minutos'],
                ['de dias por semana', $weeklyDays, $policy->max_dias_semana, 'dias'],
            ] as [$name, $total, $limit, $unit]) {
                // NULL = sin limite configurado para esta dimension. Cero no es ilimitado.
                if ($limit !== null && $total > (int) $limit) {
                    $fail("La autorizacion supera el limite {$name} de {$limit} {$unit} para {$day} (total: {$total}).");
                }
            }
        }
    }

    private function validarPoliticas(int $portal, int $client, int $employee, array $interval, int $index, ?int $excludeEvent): array
    {
        $requested = self::minutosPorDia($interval);
        $resolver = app(AsignacionesHorasExtrasService::class);
        $policies = $applied = [];
        $from = $to = null;
        foreach ($requested as $day => $minutes) {
            $resolved = $resolver->resolverEnFecha($portal, $client, $employee, $day, true);
            if ($resolved['conflicto']) {
                throw ValidationException::withMessages(["eventos.{$index}.hora_fin" => "La politica asignada no es compatible o no esta disponible para {$day}."]);
            }
            $policy = $resolved['politica'];
            if (!$policy || $policy->modo !== 'manual' || (int) $policy->requiere_autorizacion !== 1) {
                self::comprobarLimites([$day => $minutes], [], [$day => $policy], $index);
            }
            $policies[$day] = $policy;
            $assignment = $resolved['origen'] === 'individual' ? $resolved['individual'] : $resolved['sucursal'];
            $applied[$day] = ['id_politica' => (int) $policy->id, 'codigo' => $policy->codigo,
                'id_asignacion' => (int) $assignment->id, 'origen' => $resolved['origen']];
            [$ws, $we, $ms, $me] = self::periodos($day);
            $from = min($from ?? $ws, $ws, $ms);
            $to = max($to ?? $we, $we, $me);
        }
        $previous = (new DateTimeImmutable($from, new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
        // Solo autorizaciones activas de Interna, incluyendo las ya evaluadas o pagadas.
        // Se excluye el propio evento al editar. El bloqueo del empleado ya esta adquirido.
        $rows = DB::connection('portal_main')->table('calendario_eventos as e')
            ->join('checador_evento_detalles as d', 'd.id_evento', '=', 'e.id')
            ->where('e.id_portal', $portal)->where('e.id_cliente', $client)->where('e.id_empleado', $employee)
            ->where('e.id_tipo', 9)->where('e.eliminado', 0)->where('e.estado_aprobacion', 'aprobado')
            ->where('d.tipo_operativo', 'horas_extra')
            ->where('e.inicio', '<=', $to)->where('e.fin', '>=', $previous)
            ->when($excludeEvent !== null, fn ($q) => $q->where('e.id', '<>', $excludeEvent))
            ->lockForUpdate()->get(['e.id','e.inicio','e.fin','d.fecha','d.hora_inicio','d.hora_fin','d.minutos_aprobados','d.metadata']);
        $existing = $seen = [];
        foreach ($rows as $row) {
            $metadata = json_decode((string) $row->metadata, true);
            if (($metadata['registrado_desde'] ?? null) !== 'comunicacion_interna') continue;
            try {
                if (isset($seen[$row->id]) || $row->fecha !== $row->inicio || ($metadata['fecha_fin'] ?? null) !== $row->fin) {
                    throw new \InvalidArgumentException('Detalle inconsistente.');
                }
                $seen[$row->id] = true;
                $days = self::minutosPorDia(['fecha' => $row->fecha, 'fecha_fin' => $row->fin,
                    'hora_inicio' => $row->hora_inicio, 'hora_fin' => $row->hora_fin, 'minutos_aprobados' => $row->minutos_aprobados]);
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages(["eventos.{$index}.hora_fin" => "Revisa la autorizacion previa {$row->id}: su detalle es inconsistente."]);
            }
            foreach ($days as $day => $minutes) {
                if ($day >= $from && $day <= $to) $existing[$day] = ($existing[$day] ?? 0) + $minutes;
            }
        }
        self::comprobarLimites($requested, $existing, $policies, $index);
        return $applied;
    }

    public function guardarDetalle(int $event, int $admin, array $interval): void
    {
        DB::connection('portal_main')->table('checador_evento_detalles')->insert([
            'id_evento' => $event,
            'tipo_operativo' => 'horas_extra',
            'fecha' => $interval['fecha'],
            'hora_inicio' => $interval['hora_inicio'],
            'hora_fin' => $interval['hora_fin'],
            'minutos_detectados' => 0,
            'minutos_aprobados' => $interval['minutos_aprobados'],
            'minutos_pagables' => 0,
            'modo_aprobacion' => 'directa_admin',
            'requiere_confirmacion_empleado' => 0,
            'confirmacion_empleado_estado' => 'no_requiere',
            'aprobado_por_tipo' => 'admin',
            'aprobado_por_id' => $admin,
            'aprobado_at' => now(),
            // Aislar del lector de autorizaciones de Comunicacion 360. Interna usara su propio origen.
            'impacta_asistencia' => 0,
            'impacta_prenomina' => 0,
            'visible_analisis' => 1,
            'metadata' => json_encode(['registrado_desde' => 'comunicacion_interna', 'fecha_fin' => $interval['fecha_fin'], 'politicas_aplicadas' => $interval['politicas_aplicadas']], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
    /** Solo las autorizaciones estructuradas de Interna son mutables desde este flujo. */
    public static function esPropia(object $event, object $detail): bool
    {
        $metadata = json_decode((string) $detail->metadata, true);
        return (int) $event->id_tipo === 9
            && (int) $event->eliminado === 0
            && $event->estado_aprobacion === 'aprobado'
            && $event->origen_evento === 'manual'
            && (int) $event->requiere_aprobacion === 0
            && (int) $detail->id_evento === (int) $event->id
            && $detail->tipo_operativo === 'horas_extra'
            && $detail->modo_aprobacion === 'directa_admin'
            && (int) $detail->requiere_confirmacion_empleado === 0
            && $detail->confirmacion_empleado_estado === 'no_requiere'
            && $detail->aprobado_por_tipo === 'admin'
            && (int) $detail->aprobado_por_id > 0
            && ($metadata['registrado_desde'] ?? null) === 'comunicacion_interna'
            && ($metadata['fecha_fin'] ?? null) === (string) $event->fin
            && (string) $detail->fecha === (string) $event->inicio;
    }

    public static function editable(object $event, object $detail): bool
    {
        return self::esPropia($event, $detail)
            && (int) $detail->impacta_prenomina === 0
            && (int) $detail->minutos_pagables === 0
            && (int) $detail->minutos_detectados === 0;
    }

    /** Huella del registro, no una autorizacion de acceso. Evita sobrescribir una edicion concurrente. */
    private static function revision(object $event, object $detail): string
    {
        $values = [];
        foreach (['id','id_portal','id_cliente','id_empleado','id_tipo','inicio','fin','descripcion','archivo','eliminado','estado_aprobacion','id_usuario'] as $key) {
            $values[] = (string) ($event->$key ?? '');
        }
        foreach (['id','fecha','hora_inicio','hora_fin','minutos_aprobados','minutos_detectados','minutos_pagables','impacta_prenomina','impacta_asistencia','aprobado_por_id','aprobado_at','metadata'] as $key) {
            $values[] = (string) ($detail->$key ?? '');
        }
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    public static function resumen(object $event, object $detail): ?array
    {
        if (!self::esPropia($event, $detail)) return null;
        return [
            'hora_inicio' => substr((string) $detail->hora_inicio, 0, 5),
            'hora_fin' => substr((string) $detail->hora_fin, 0, 5),
            'minutos_aprobados' => (int) $detail->minutos_aprobados,
            'estado_aprobacion' => $event->estado_aprobacion,
            'editable' => self::editable($event, $detail),
            'revision' => self::revision($event, $detail),
        ];
    }

    /** Actualiza o cancela en una transaccion; conserva el ID y la evidencia de checadas. */
    public function operar(int $portal, int $client, int $employee, int $eventId, int $admin, array $data, bool $cancelar): array
    {
        $db = DB::connection('portal_main');
        return $db->transaction(function () use ($db, $portal, $client, $employee, $eventId, $admin, $data, $cancelar) {
            // Mismo orden de bloqueo que el alta: empleado antes del evento.
            $employeeRow = $db->table('empleados')->where('id', $employee)->where('id_portal', $portal)
                ->where('id_cliente', $client)->lockForUpdate()->first(['id','eliminado']);
            if (!$employeeRow || (!$cancelar && (int) $employeeRow->eliminado !== 0)) {
                throw ValidationException::withMessages(['evento' => 'El colaborador no esta disponible en esta sucursal.']);
            }
            $event = $db->table('calendario_eventos')->where('id', $eventId)->where('id_portal', $portal)
                ->where('id_cliente', $client)->where('id_empleado', $employee)->lockForUpdate()->first();
            $details = $db->table('checador_evento_detalles')->where('id_evento', $eventId)->lockForUpdate()->get();
            $detail = $details->count() === 1 ? $details->first() : null;
            if (!$event || !$detail || !self::editable($event, $detail)
                || $db->table('checador_evento_aprobaciones')->where('id_evento', $eventId)->exists()) {
                throw ValidationException::withMessages(['evento' => 'Solo se pueden modificar autorizaciones propias de Interna sin evaluacion ni pago.']);
            }
            if (!hash_equals(self::revision($event, $detail), (string) ($data['revision'] ?? ''))) {
                throw ValidationException::withMessages(['revision' => 'El evento cambio. Actualiza el calendario y vuelve a intentar.']);
            }
            $before = ['evento' => (array) $event, 'detalle' => (array) $detail];
            $now = now();
            if ($cancelar) {
                if (!in_array($data['cancelacion_confirmada'] ?? null, [true, 1, '1'], true)) {
                    throw ValidationException::withMessages(['evento' => 'Confirma la cancelacion de la autorizacion.']);
                }
                $eventChanges = ['eliminado' => 1, 'estado_aprobacion' => 'cancelado', 'id_usuario' => $admin, 'updated_at' => $now];
                // Se conserva el intervalo y los minutos originalmente autorizados como historial.
                $detailChanges = ['impacta_asistencia' => 0, 'impacta_prenomina' => 0, 'visible_analisis' => 0, 'updated_at' => $now];
            } else {
                $interval = $this->preparar($portal, $client, $employee, $data, 0, $eventId);
                $eventChanges = ['inicio' => $interval['fecha'], 'fin' => $interval['fecha_fin'],
                    'dias_evento' => $interval['fecha'] === $interval['fecha_fin'] ? 1 : 2,
                    'descripcion' => $data['descripcion'] ?? '', 'id_usuario' => $admin, 'updated_at' => $now];
                $metadata = json_decode((string) $detail->metadata, true, 512, JSON_THROW_ON_ERROR);
                $metadata['fecha_fin'] = $interval['fecha_fin'];
                $metadata['politicas_aplicadas'] = $interval['politicas_aplicadas'];
                $detailChanges = ['fecha' => $interval['fecha'], 'hora_inicio' => $interval['hora_inicio'],
                    'hora_fin' => $interval['hora_fin'], 'minutos_aprobados' => $interval['minutos_aprobados'],
                    'aprobado_por_id' => $admin, 'aprobado_at' => $now, 'impacta_asistencia' => 0,
                    'observaciones' => $eventChanges['descripcion'],
                    'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR), 'updated_at' => $now];
            }
            $db->table('calendario_eventos')->where('id', $eventId)->update($eventChanges);
            $db->table('checador_evento_detalles')->where('id', $detail->id)->where('id_evento', $eventId)->update($detailChanges);
            return ['antes' => $before, 'despues' => [
                'evento' => array_replace((array) $event, $eventChanges),
                'detalle' => array_replace((array) $detail, $detailChanges),
            ]];
        });
    }
}

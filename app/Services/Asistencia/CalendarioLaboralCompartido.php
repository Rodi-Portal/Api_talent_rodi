<?php

namespace App\Services\Asistencia;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Calendario de solicitudes: horario efectivo por fecha y festivos por sucursal. Solo lectura. */
final class CalendarioLaboralCompartido
{
    public function resolver(int $portal, int $cliente, int $empleado, string $inicio, string $fin): array
    {
        $inicio = substr($inicio, 0, 10); $fin = substr($fin, 0, 10);
        if (!AsignacionHorarioInternaService::fechaValida($inicio) || !AsignacionHorarioInternaService::fechaValida($fin)
            || $fin < $inicio || (new DateTimeImmutable($inicio))->diff(new DateTimeImmutable($fin))->days > 366) {
            throw ValidationException::withMessages(['fechaFin' => 'Selecciona un periodo valido de hasta 367 dias.']);
        }
        $db = DB::connection('portal_main');
        $asignaciones = $db->table('checador_asignaciones')->where('id_portal', $portal)->where('id_cliente', $cliente)
            ->where('id_empleado', $empleado)->where('activa', 1)->where('fecha_inicio', '<=', $fin)
            ->where(fn ($q) => $q->whereNull('fecha_fin')->orWhere('fecha_fin', '>=', $inicio))
            ->orderByDesc('prioridad')->orderByDesc('id')->limit(1001)->get();
        if ($asignaciones->count() > 1000) throw ValidationException::withMessages(['fechaInicio'=>'Demasiadas asignaciones en el periodo.']);
        $horarios = $db->table('checador_horario_plantillas')->where('id_portal', $portal)->where('id_cliente', $cliente)
            ->whereIn('id', $asignaciones->pluck('id_plantilla_horario')->unique())->pluck('id');
        $detalles = $db->table('checador_horario_detalles')->whereIn('id_plantilla', $horarios)
            ->orderBy('orden')->orderBy('id')->get(['id_plantilla','dia_semana','labora'])->groupBy('id_plantilla');
        $festivos = $db->table('festivos_cliente as a')->join('festivos_catalogo as f', fn ($j) =>
            $j->on('a.id_festivo', '=', 'f.id')->on('a.id_portal', '=', 'f.id_portal'))
            ->where('a.id_portal', $portal)->where('a.id_cliente', $cliente)->where('a.activo', 1)
            ->whereBetween('f.fecha', [$inicio,$fin])->get(['f.fecha','a.es_laborado'])->groupBy('fecha');
        // Mantener snapshots administrativos antiguos hasta su migracion; no reescribirlos.
        $anteriores = $db->table('asignaciones_horarios_interna')->where('id_portal',$portal)->where('id_cliente',$cliente)
            ->whereIn('id_empleado',[0,$empleado])->where('vigente_desde','<=',$fin)
            ->where(fn($q)=>$q->whereNull('vigente_hasta')->orWhere('vigente_hasta','>=',$inicio))
            ->orderByDesc('id_empleado')->orderByDesc('vigente_desde')->orderByDesc('id')->limit(1001)->get();
        if ($anteriores->count()>1000) throw ValidationException::withMessages(['fechaInicio'=>'Demasiados horarios anteriores en el periodo.']);
        $dias = [];
        for ($d = new DateTimeImmutable($inicio); $d->format('Y-m-d') <= $fin; $d = $d->modify('+1 day')) {
            $fecha = $d->format('Y-m-d'); $dow = (int)$d->format('w');
            $a = $asignaciones->first(fn ($x) => (string)$x->fecha_inicio <= $fecha && ($x->fecha_fin === null || (string)$x->fecha_fin >= $fecha));
            $laborable = null;
            if ($a) {
                $lista = $detalles->get($a->id_plantilla_horario, collect());
                if ($lista->isEmpty()) throw ValidationException::withMessages(['fechaInicio'=>"Horario sin detalles validos para {$fecha}."]);
                $detalle = $lista->first(fn ($x) => (int)$x->dia_semana === $dow);
                $laborable = $detalle !== null && (int)$detalle->labora === 1;
            }
            $prev = $anteriores->first(fn ($x) => (string)$x->vigente_desde <= $fecha && ($x->vigente_hasta === null || (string)$x->vigente_hasta >= $fecha));
            if ($prev) {
                $snapshot = json_decode((string)$prev->horario_json,true);
                if (!is_array($snapshot['detalles']??null) || !$snapshot['detalles']) throw ValidationException::withMessages(['fechaInicio'=>"Horario anterior sin detalles validos para {$fecha}."]);
                $old = collect($snapshot['detalles'])->first(fn ($x) => (int)($x['dia_semana']??-1) === $dow);
                $anteriorLaborable = $old !== null && (int)($old['labora']??0) === 1;
                if ($laborable !== null && $laborable !== $anteriorLaborable) throw ValidationException::withMessages(['fechaInicio'=>"Horarios compartido y anterior en conflicto para {$fecha}. Consulta a Recursos Humanos."]);
                $laborable ??= $anteriorLaborable;
            }
            $festivo = self::estadoFestivo($festivos->get($fecha, collect())->all());
            $dias[$fecha] = ['laborable'=>$laborable,'festivo_laborado'=>$festivo];
        }
        return $dias;
    }

    public static function estadoFestivo(array $rows): ?bool
    {
        if (!$rows) return null;
        foreach ($rows as $r) if (!in_array($r->es_laborado,[0,1,'0','1',false,true],true)) throw ValidationException::withMessages(['fechaInicio'=>'Festivo de sucursal sin estado valido.']);
        $values = array_unique(array_map(fn($r)=>(int)$r->es_laborado,$rows));
        if (count($values)!==1 || !in_array(reset($values),[0,1],true)) throw ValidationException::withMessages(['fechaInicio'=>'Existen festivos de sucursal en conflicto.']);
        return (bool)reset($values);
    }

    /** El festivo laborado no convierte automaticamente un dia de descanso en laborable. */
    public static function seleccionar(array $dias, ?callable $fallback = null): array
    {
        $validos=[];
        foreach($dias as $fecha=>$dia) {
            $laborable=$dia['laborable']; $festivo=$dia['festivo_laborado'];
            if ($laborable===null) {
                if (!$fallback) throw ValidationException::withMessages(['fechaInicio'=>"No hay horario vigente para {$fecha}."]);
                $legacy=$fallback($fecha);
                $laborable=$legacy['laborable']; $festivo??=$legacy['festivo_laborado'];
            }
            if ($laborable && $festivo!==false) $validos[]=$fecha;
        }
        return $validos;
    }
}

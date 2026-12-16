<?php

namespace App\Services\Asistencia;

use App\Services\Empleados\Configuracion\AsignacionesHorasExtrasService;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Presupuesto compartido de autorizaciones y solicitudes; no calcula pago ni aprueba eventos. */
final class LimitesHorasExtrasService
{
    private static function fail(int $index, string $message): never
    {
        throw ValidationException::withMessages(["eventos.{$index}.hora_fin" => $message]);
    }

    private static function fechaHora(string $date, string $time): DateTimeImmutable
    {
        if (strlen($time) === 5) $time .= ':00';
        $raw = $date . ' ' . $time;
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw, new DateTimeZone('UTC'));
        if (!$dt || $dt->format('Y-m-d H:i:s') !== $raw || $dt->format('s') !== '00') {
            throw new \InvalidArgumentException('Fecha u hora inconsistente.');
        }
        return $dt;
    }

    /** 360 actualmente guarda eventos de una sola fecha. No inventar fechas de fin. */
    public static function intervalo360(array $data): array
    {
        $day = (string) ($data['fecha'] ?? '');
        try {
            $start = self::fechaHora($day, (string) ($data['hora_inicio'] ?? ''));
            $end = self::fechaHora($day, (string) ($data['hora_fin'] ?? ''));
            $minutes = filter_var($data['minutos_aprobados'] ?? null, FILTER_VALIDATE_INT);
            $span = intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
            if ($minutes === false || $minutes < 1 || $minutes > $span) throw new \InvalidArgumentException();
        } catch (\InvalidArgumentException $e) {
            self::fail(0, 'Indica un intervalo valido de una sola fecha y minutos que no superen su duracion. Separa los cruces de medianoche.');
        }
        return ['fecha'=>$day, 'fecha_fin'=>$day, 'hora_inicio'=>$start->format('H:i:s'),
            'hora_fin'=>$end->format('H:i:s'), 'minutos_aprobados'=>$minutes];
    }

    /** El llamador debe tener una transaccion y el bloqueo del empleado. */
    public function validar360(int $portal, int $client, int $employee, array $data): array
    {
        $db = DB::connection('portal_main');
        $day = (string) ($data['fecha'] ?? '');
        // Transicion: no imponer una politica inexistente a usuarios productivos de 360.
        // Una referencia explicita, incluso incompatible, nunca permite omitir las reglas.
        $linked = $db->table('checador_asignaciones as a')
            ->join('checador_checada_plantillas as p', fn($j) => $j->on('p.id','=','a.id_plantilla_checada')
                ->on('p.id_portal','=','a.id_portal')->on('p.id_cliente','=','a.id_cliente'))
            ->where('a.id_portal',$portal)->where('a.id_cliente',$client)->where('a.id_empleado',$employee)
            ->where('a.activa',1)->where('a.fecha_inicio','<=',$day)
            ->where(fn($q)=>$q->whereNull('a.fecha_fin')->orWhere('a.fecha_fin','>=',$day))
            ->whereNotNull('p.codigo_politica_horas_extras')->sharedLock()->first(['a.id']);
        if (!$linked) return [];
        if (!in_array($data['modo_aprobacion']??null,['directa_admin','flujo_aprobadores'],true)) self::fail(0,'Modo de autorizacion no valido.');
        return $this->validar($portal,$client,$employee,self::intervalo360($data),0,null,true);
    }

    /** Cuenta solicitudes pendientes como reserva, no como horas aprobadas ni pagables. */
    public static function minutosExistentes(object $row): array
    {
        if (!in_array($row->estado_aprobacion,['aprobado','pendiente'],true)) return [];
        $meta = json_decode((string) $row->metadata,true);
        $start = self::fechaHora((string)$row->fecha,(string)$row->hora_inicio);
        $end = self::fechaHora((string)$row->fin,(string)$row->hora_fin);
        if ((string)$row->fecha !== (string)$row->inicio) throw new \InvalidArgumentException('Fecha inicial inconsistente.');
        if (($meta['registrado_desde'] ?? null) === 'comunicacion_interna') {
            if ($row->estado_aprobacion !== 'aprobado' || ($meta['fecha_fin']??null)!==(string)$row->fin) throw new \InvalidArgumentException('Detalle administrativo inconsistente.');
        } elseif ($end <= $start && (string)$row->fin === (string)$row->inicio && $end != $start) {
            // Formato de 360 anterior: solo interpretar un cruce si su duracion completa es comprobable.
            $end = $end->modify('+1 day');
        }
        $span = intdiv($end->getTimestamp()-$start->getTimestamp(),60);
        $minutes = (int) ($row->estado_aprobacion==='pendiente' ? $row->minutos_detectados : $row->minutos_aprobados);
        if ($span<1 || $span>=1440 || $minutes<1 || $minutes>$span || (($meta['registrado_desde']??null)==='comunicacion_interna' && $minutes!==$span)) throw new \InvalidArgumentException('Minutos inconsistentes.');
        if ($start->format('Y-m-d')===$end->format('Y-m-d')) return [$start->format('Y-m-d')=>$minutes];
        if ($minutes!==$span) throw new \InvalidArgumentException('No se puede repartir una autorizacion parcial nocturna.');
        return HorasExtrasInternaService::minutosPorDia(['fecha'=>$start->format('Y-m-d'),'fecha_fin'=>$end->format('Y-m-d'),
            'hora_inicio'=>$start->format('H:i:s'),'hora_fin'=>$end->format('H:i:s'),'minutos_aprobados'=>$minutes]);
    }

    public function validar(int $portal,int $client,int $employee,array $interval,int $index,?int $excludeEvent=null,bool $solo360=false): array
    {
        $db=DB::connection('portal_main');
        if ($db->transactionLevel()<1) throw new \LogicException('Se requiere transaccion.');
        $requested=$solo360 ? [$interval['fecha']=>$interval['minutos_aprobados']] : HorasExtrasInternaService::minutosPorDia($interval);
        $resolver=app(AsignacionesHorasExtrasService::class);
        $policies=$applied=[]; $from=$to=null;
        foreach ($requested as $day=>$minutes) {
            $r=$resolver->resolverDesdeAsistencia($portal,$client,$employee,$day,true);
            if ($r['conflicto'] || ($solo360 && $r['origen']!=='politica_asistencia')) self::fail($index,"La politica asignada es incompatible o no esta disponible para {$day}.");
            $p=$r['politica'];
            HorasExtrasInternaService::comprobarLimites([$day=>$minutes],[],[$day=>$p],$index);
            $policies[$day]=$p;
            $a=in_array($r['origen'],['individual','politica_asistencia'],true)?$r['individual']:$r['sucursal'];
            $applied[$day]=['id_politica'=>(int)$p->id,'codigo'=>$p->codigo,'id_asignacion'=>(int)$a->id,'origen'=>$r['origen']];
            $d=new DateTimeImmutable($day,new DateTimeZone('UTC'));$m=$d->modify('monday this week');
            $from=min($from??$day,$m->format('Y-m-d'),$d->modify('first day of this month')->format('Y-m-d'));
            $to=max($to??$day,$m->modify('+6 days')->format('Y-m-d'),$d->modify('last day of this month')->format('Y-m-d'));
        }
        $previous=(new DateTimeImmutable($from,new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
        $rows=$db->table('calendario_eventos as e')->leftJoin('checador_evento_detalles as d',fn($j)=>$j->on('d.id_evento','=','e.id')->where('d.tipo_operativo','horas_extra'))
            ->where('e.id_portal',$portal)->where('e.id_cliente',$client)->where('e.id_empleado',$employee)
            ->where('e.id_tipo',9)->where('e.eliminado',0)
            ->where(fn($q)=>$q->whereNull('e.estado_aprobacion')->orWhereNotIn('e.estado_aprobacion',['cancelado','rechazado']))
            ->where('e.inicio','<=',$to)->where('e.fin','>=',$previous)
            ->when($excludeEvent!==null,fn($q)=>$q->where('e.id','<>',$excludeEvent))->lockForUpdate()
            ->get(['e.id','e.inicio','e.fin','e.estado_aprobacion','d.fecha','d.hora_inicio','d.hora_fin','d.minutos_aprobados','d.minutos_detectados','d.metadata']);
        $start=self::fechaHora($interval['fecha'],$interval['hora_inicio']);
        $end=self::fechaHora($interval['fecha_fin'],$interval['hora_fin']);
        $existing=$seen=[];
        foreach($rows as $row) {
            try {
                if(isset($seen[$row->id])) throw new \InvalidArgumentException('Detalle duplicado.');
                $seen[$row->id]=true;
                if (!$row->fecha || !$row->hora_inicio || !$row->hora_fin) throw new \InvalidArgumentException('Evento sin intervalo.');
                $otherStart=self::fechaHora((string)$row->fecha,(string)$row->hora_inicio);
                $otherEnd=self::fechaHora((string)$row->fin,(string)$row->hora_fin);
                if($otherEnd<$otherStart && $row->fin===$row->inicio) $otherEnd=$otherEnd->modify('+1 day');
                if ($otherEnd<=$otherStart || (string)$row->fecha!==(string)$row->inicio) throw new \InvalidArgumentException('Intervalo inconsistente.');
                if($start<$otherEnd && $otherStart<$end) self::fail($index,"Existe otro evento de horas extras coincidente (#{$row->id}).");
                if (!in_array($row->estado_aprobacion,['aprobado','pendiente'],true)) throw new \InvalidArgumentException('Estado no confirmado.');
                $days=self::minutosExistentes($row);
            } catch(\InvalidArgumentException $e) {
                self::fail($index,"Revisa el evento previo {$row->id}: no se puede comprobar su intervalo, estado o minutos.");
            }
            foreach($days as $day=>$minutes) if($day>=$from && $day<=$to) $existing[$day]=($existing[$day]??0)+$minutes;
        }
        HorasExtrasInternaService::comprobarLimites($requested,$existing,$policies,$index);
        return $applied;
    }
}

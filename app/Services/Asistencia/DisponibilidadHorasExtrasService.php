<?php

namespace App\Services\Asistencia;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/** Resumen de cupos, exclusivamente de lectura. No reemplaza la validación de escritura. */
final class DisponibilidadHorasExtrasService
{
    private static function periodos(string $day): array
    {
        $d = new DateTimeImmutable($day, new DateTimeZone('UTC'));
        $m = $d->modify('monday this week');
        return [$m->format('Y-m-d'), $m->modify('+6 days')->format('Y-m-d'),
            $d->modify('first day of this month')->format('Y-m-d'), $d->modify('last day of this month')->format('Y-m-d')];
    }

    public static function calcular(string $day, ?object $p, iterable $rows): array
    {
        if (!$p) return ['estado'=>'sin_politica'];
        if (!in_array($p->modo, ['manual','no_permitir'], true) || (int)$p->requiere_autorizacion !== 1) return ['estado'=>'revisar'];
        [$ws,$we,$ms,$me] = self::periodos($day);
        $result = ['estado'=>'vigente','fecha'=>$day,'semana_inicio'=>$ws,'semana_fin'=>$we,
            'limite_dia'=>$p->max_minutos_dia === null ? null : (int)$p->max_minutos_dia,
            'limite_semana'=>$p->max_minutos_semana === null ? null : (int)$p->max_minutos_semana,
            'limite_mes'=>$p->max_minutos_mes === null ? null : (int)$p->max_minutos_mes,
            'limite_dias_semana'=>$p->max_dias_semana === null ? null : (int)$p->max_dias_semana];
        foreach (['limite_dia','limite_semana','limite_mes','limite_dias_semana'] as $k) {
            if ($result[$k] !== null && $result[$k] < 0) return ['estado'=>'revisar'];
        }
        $approved = $pending = $seen = [];
        foreach ($rows as $r) {
            if (in_array($r->estado_aprobacion, ['rechazado','cancelado'], true)) continue;
            try {
                if (isset($seen[$r->id]) || !$r->fecha || !$r->hora_inicio || !$r->hora_fin || !in_array($r->estado_aprobacion,['aprobado','pendiente'],true)) throw new \InvalidArgumentException();
                $seen[$r->id] = true;
                $days = LimitesHorasExtrasService::minutosExistentes($r);
                if (!$days) throw new \InvalidArgumentException();
                foreach ($days as $date=>$minutes) {
                    if ($r->estado_aprobacion==='aprobado') $approved[$date]=($approved[$date]??0)+$minutes;
                    else $pending[$date]=($pending[$date]??0)+$minutes;
                }
            } catch (\InvalidArgumentException $e) { return ['estado'=>'revisar']; }
        }
        $sum = static fn(array $data,string $from,string $to): int => array_sum(array_filter($data,fn($date)=>$date >= $from && $date <= $to,ARRAY_FILTER_USE_KEY));
        $today = ($approved[$day]??0)+($pending[$day]??0);
        $weekA = $sum($approved,$ws,$we); $weekP = $sum($pending,$ws,$we);
        $month = $sum($approved,$ms,$me)+$sum($pending,$ms,$me);
        $daysUsed = count(array_filter(array_unique(array_merge(array_keys($approved),array_keys($pending))),fn($date)=>$date >= $ws && $date <= $we));
        $remaining = static fn($limit,int $used): ?int => $limit===null ? null : max(0,$limit-$used);
        $week = $remaining($result['limite_semana'],$weekA+$weekP);
        $monthLeft = $remaining($result['limite_mes'],$month);
        $dailyCaps = array_values(array_filter([$remaining($result['limite_dia'],$today),$week,$monthLeft],fn($x)=>$x!==null));
        $daily = $dailyCaps ? min($dailyCaps) : null;
        // A new day consumes a slot; exceeding a changed limit blocks even on a previously used day.
        if ($result['limite_dias_semana']!==null && ($daysUsed>$result['limite_dias_semana'] || ($today===0 && $daysUsed >= $result['limite_dias_semana']))) $daily=0;
        if ($p->modo==='no_permitir') { $daily=0; $week=0; $result['estado']='no_permitido'; }
        return $result+['disponible_dia'=>$daily,'disponible_semana'=>$week,'disponible_mes'=>$monthLeft,
            'aprobados_dia'=>$approved[$day]??0,'pendientes_dia'=>$pending[$day]??0,
            'aprobados_semana'=>$weekA,'pendientes_semana'=>$weekP,'dias_usados_semana'=>$daysUsed];
    }

    /** El conjunto de empleados debe provenir del listado ya autorizado. Consultas acotadas por lotes y zona horaria. */
    public function paraListado(int $portal, iterable $employees): array
    {
        $db=DB::connection('portal_main');
        $roster=[]; $result=[];
        foreach ($employees as $e) {
            if ((int)$e->id_portal!==$portal) continue;
            $roster[(int)$e->id]=(int)$e->id_cliente;
            $result[(int)$e->id]=['estado'=>'sin_politica','laboral'=>['estado'=>'sin_asignacion']];
        }
        $now=now('UTC')->toDateTimeImmutable();
        $from=$now->modify('-1 day')->format('Y-m-d'); $to=$now->modify('+1 day')->format('Y-m-d');
        foreach (array_chunk($roster,500,true) as $chunk) {
            $ids=array_keys($chunk); $clients=array_values(array_unique($chunk));
            $assignments=$db->table('checador_asignaciones as a')
                ->leftJoin('checador_checada_plantillas as p',fn($j)=>$j->on('p.id','=','a.id_plantilla_checada')->on('p.id_portal','=','a.id_portal')->on('p.id_cliente','=','a.id_cliente'))
                ->leftJoin('checador_horario_plantillas as h',fn($j)=>$j->on('h.id','=','a.id_plantilla_horario')->on('h.id_portal','=','a.id_portal')->on('h.id_cliente','=','a.id_cliente'))
                ->leftJoin('checador_politicas_checadas as v',fn($j)=>$j->on('v.id','=','p.id_politica_checadas')->on('v.id_portal','=','p.id_portal')->on('v.id_cliente','=','p.id_cliente'))
                ->where('a.id_portal',$portal)->whereIn('a.id_cliente',$clients)->whereIn('a.id_empleado',$ids)->where('a.activa',1)
                ->where('a.fecha_inicio','<=',$to)->where(fn($q)=>$q->whereNull('a.fecha_fin')->orWhere('a.fecha_fin','>=',$from))
                ->orderByDesc('a.prioridad')->orderByDesc('a.id')
                ->get(['a.id','a.id_cliente','a.id_empleado','a.fecha_inicio','a.fecha_fin','a.prioridad','p.activo as politica_activa','p.codigo_politica_horas_extras as codigo','h.timezone','h.nombre as horario_nombre','h.activo as horario_activo','p.nombre as politica_nombre','p.id_politica_checadas','v.nombre as ventanas_nombre','v.activo as ventanas_activo','v.configuracion as ventanas_config'])->groupBy('id_empleado');
            $byDate=[];
            foreach ($assignments as $id=>$rows) {
                $candidates=[]; $dates=[]; $invalid=false;
                foreach ($rows as $a) {
                    if ((int)$a->id_cliente!==$chunk[$id]) continue;
                    try { if (!$a->timezone) throw new \InvalidArgumentException(); $date=$now->setTimezone(new DateTimeZone($a->timezone))->format('Y-m-d'); }
                    catch (\Exception $e) { $invalid=true; continue; }
                    if ($a->fecha_inicio>$date || ($a->fecha_fin!==null && $a->fecha_fin<$date)) continue;
                    $candidates[]=$a; $dates[$date]=true;
                }
                if ($invalid || count($dates)>1 || (count($candidates)>1 && (int)$candidates[0]->prioridad===(int)$candidates[1]->prioridad)) { $result[$id]=['estado'=>'revisar','laboral'=>['estado'=>'revisar']]; continue; }
                if (!$candidates) continue;
                $a=$candidates[0];
                if ((int)$a->politica_activa!==1) { $result[$id]=['estado'=>'revisar','laboral'=>['estado'=>'revisar']]; continue; }
                $config = $a->id_politica_checadas !== null && (int)$a->ventanas_activo === 1
                    ? \App\Services\Checador\ReglasLaboralesService::configuracion($a->ventanas_config) : null;
                $result[$id]['laboral']=['estado'=>(int)$a->horario_activo===1?'vigente':'revisar',
                    'fecha'=>array_key_first($dates),'politica'=>$a->politica_nombre,'horario'=>$a->horario_nombre,
                    'ventanas_nombre'=>$a->ventanas_nombre,'ventanas_estado'=>$a->id_politica_checadas===null?'sin_configurar':($config===null?'revisar':($config['control_ventana_checadas']?'activa':'desactivada')),
                    'entrada_min'=>$config['ventana_entrada_antes_min']??null,'salida_min'=>$config['ventana_salida_despues_min']??null,
                    'extras_nombre'=>null];
                if ($a->codigo===null) continue;
                $byDate[array_key_first($dates)][$id]=$a;
            }
            foreach ($byDate as $day=>$selected) {
                $codes=array_values(array_unique(array_map(fn($a)=>$a->codigo,$selected)));
                $clientIds=array_values(array_unique(array_map(fn($a)=>(int)$a->id_cliente,$selected)));
                $p=$db->table('politicas_horas_extras')->where('politicas_horas_extras.id_portal',$portal)->whereIn('politicas_horas_extras.id_cliente',$clientIds)->whereIn('politicas_horas_extras.codigo',$codes)->where('politicas_horas_extras.vigente_desde','<=',$day);
                $latest=(clone $p)->selectRaw('id_cliente,codigo,MAX(vigente_desde) as fecha')->groupBy('id_cliente','codigo');
                $policies=$p->joinSub($latest,'v',fn($j)=>$j->on('politicas_horas_extras.id_cliente','=','v.id_cliente')->on('politicas_horas_extras.codigo','=','v.codigo')->on('politicas_horas_extras.vigente_desde','=','v.fecha'))
                    ->select('politicas_horas_extras.*')->get()->groupBy(fn($r)=>$r->id_cliente.'|'.$r->codigo);
                [$ws,$we,$ms,$me]=self::periodos($day);
                $prev=(new DateTimeImmutable(min($ws,$ms)))->modify('-1 day')->format('Y-m-d');
                $events=$db->table('calendario_eventos as e')
                    ->join('empleados as emp',fn($j)=>$j->on('emp.id','=','e.id_empleado')->on('emp.id_portal','=','e.id_portal')->on('emp.id_cliente','=','e.id_cliente'))
                    ->leftJoin('checador_evento_detalles as d',fn($j)=>$j->on('d.id_evento','=','e.id')->where('d.tipo_operativo','horas_extra'))
                    ->where('e.id_portal',$portal)->whereIn('e.id_cliente',$clientIds)->whereIn('e.id_empleado',array_keys($selected))
                    ->where('e.id_tipo',9)->where('e.eliminado',0)->where(fn($q)=>$q->whereNull('e.estado_aprobacion')->orWhereNotIn('e.estado_aprobacion',['cancelado','rechazado']))
                    ->where('e.inicio','<=',max($we,$me))->where('e.fin','>=',$prev)
                    ->get(['e.id','e.id_empleado','e.inicio','e.fin','e.estado_aprobacion','d.fecha','d.hora_inicio','d.hora_fin','d.minutos_aprobados','d.minutos_detectados','d.metadata'])->groupBy('id_empleado');
                foreach ($selected as $id=>$a) {
                    $matches=$policies->get($a->id_cliente.'|'.$a->codigo,collect());
                    $laboral=$result[$id]['laboral'];
                    if ($matches->count()===1) {
                        $laboral['extras_nombre']=$matches->first()->nombre;
                        $result[$id]=self::calcular($day,$matches->first(),$events->get($id,[]));
                    } else {
                        $result[$id]=['estado'=>'revisar'];
                    }
                    $result[$id]['laboral']=$laboral;
                }
            }
        }
        return $result;
    }
}

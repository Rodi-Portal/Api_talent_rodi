<?php

namespace App\Services\Asistencia;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Consulta por página de empleados; no llama al evaluador legado ni escribe incidencias. */
final class CentroAsistenciaInterna
{
    public function consultar(int $portal,int $cliente,string $desde,string $hasta,int $pagina=1,?int $empleado=null): array
    {
        if (min($portal,$cliente,$pagina)<=0 || !AsignacionHorarioInternaService::fechaValida($desde) || !AsignacionHorarioInternaService::fechaValida($hasta) || $desde>$hasta || (new \DateTimeImmutable($desde))->diff(new \DateTimeImmutable($hasta))->days>30) {
            throw ValidationException::withMessages(['periodo'=>'El periodo debe contener de 1 a 31 días.']);
        }
        $db=DB::connection('portal_main');
        $anterior=(new \DateTimeImmutable($desde))->modify('-1 day')->format('Y-m-d');
        $base=$db->table('checadas')->where('id_portal',$portal)->where('id_cliente',$cliente)->whereBetween('check_time',[$desde.' 00:00:00',$hasta.' 23:59:59']);
        $roster=$db->table('empleados')->where('id_portal',$portal)->where('id_cliente',$cliente);
        $fuera=(clone $base)->when($empleado!==null,fn($q)=>$q->where('id_empleado',$empleado))->whereNotIn('id_empleado',(clone $roster)->select('id'))->count();
        $empleados=(clone $roster)->when($empleado!==null,fn($q)=>$q->where('id',$empleado))
            ->where(fn($q)=>$q->where(fn($x)=>$x->where('eliminado',0)->where('status',1))->orWhereIn('id',(clone $base)->select('id_empleado')))
            ->orderBy('nombre')->orderBy('paterno')->orderBy('id')->paginate(25,['id','id_empleado','nombre','paterno','materno','fecha_ingreso','fecha_salida'],'page',$pagina);
        $ids=$empleados->getCollection()->pluck('id')->map(fn($v)=>(int)$v)->all();
        $dias=[]; for($d=new \DateTimeImmutable($desde);$d->format('Y-m-d')<=$hasta;$d=$d->modify('+1 day')) $dias[]=$d->format('Y-m-d');
        $movs=$db->table('checadas')->where('id_portal',$portal)->where('id_cliente',$cliente)->whereIn('id_empleado',$ids)->whereBetween('check_time',[$anterior.' 00:00:00',$hasta.' 23:59:59'])->orderBy('check_time')->orderBy('id')->limit(30001)->get(['id','id_empleado','fecha','check_time','tipo','clase','origen','timezone','estatus_validacion']);
        if ($movs->count()>30000) throw ValidationException::withMessages(['periodo'=>'Demasiadas checadas; consulta un periodo menor o un empleado.']);
        $porDia=[]; foreach($movs as $m) $porDia[(int)$m->id_empleado][substr($m->check_time,0,10)][]=(array)$m;
        $asignaciones=$db->table(AsignacionHorarioInternaService::TABLE)->where('id_portal',$portal)->where('id_cliente',$cliente)->whereIn('id_empleado',[0,...$ids])->where('vigente_desde','<=',$hasta)->where(fn($q)=>$q->whereNull('vigente_hasta')->orWhere('vigente_hasta','>=',$anterior))->limit(10001)->get();
        if ($asignaciones->count()>10000) throw ValidationException::withMessages(['periodo'=>'Demasiadas asignaciones; consulta un periodo menor.']);
        $porEmpleado=[]; foreach($asignaciones as $a) $porEmpleado[(int)$a->id_empleado][]=(array)$a;
        // Calendario compartido vigente al consultar, no certifica el calendario histórico ni sustituye permisos.
        $festivos=$db->table('festivos_cliente as a')->join('festivos_catalogo as f',fn($j)=>$j->on('a.id_festivo','=','f.id')->on('a.id_portal','=','f.id_portal'))->where('a.id_portal',$portal)->where('a.id_cliente',$cliente)->where('a.activo',1)->whereBetween('f.fecha',[$desde,$hasta])->get(['f.fecha','f.nombre','a.es_laborado'])->groupBy('fecha');
        $filas=[];$resumen=['jornadas_con_checadas'=>0,'registros_completos'=>0,'requieren_revision'=>0,'sin_horario'=>0,'sin_checadas'=>0,'retardos'=>0,'salidas_anticipadas'=>0,'tiempo_adicional'=>0];
        foreach($empleados as $e) {
            $id=(int)$e->id; $intervalos=array_merge($porEmpleado[0]??[],$porEmpleado[$id]??[]);
            $prev=EvaluadorJornadaInterna::horario($intervalos,$id,$anterior);
            $prevFecha=$anterior;
            foreach($dias as $fecha) {
                $m=$porDia[$id][$fecha]??[];
                $h=EvaluadorJornadaInterna::horario($intervalos,$id,$fecha);
                $ambigua=in_array($prev['estado'],['nocturno','horario_especial','horario_ambiguo','cambio_horario'],true);
                $prevMovs=$porDia[$id][$prevFecha]??[];
                $ultimoPrev=$prevMovs?end($prevMovs):null;
                if ($ultimoPrev && $ultimoPrev['tipo']==='in') $ambigua=true;
                $prev=$h; $prevFecha=$fecha;
                // No usar la situación actual del empleado para afirmar que trabajaba antes de su ingreso o después de su salida.
                $fueraVigencia=($e->fecha_ingreso && $e->fecha_ingreso!=='0000-00-00' && $fecha<$e->fecha_ingreso)||($e->fecha_salida && $e->fecha_salida!=='0000-00-00' && $fecha>$e->fecha_salida);
                if (!$m && $fueraVigencia) continue;
                $f=$festivos->get($fecha,collect())->map(fn($r)=>(array)$r)->all();
                $r=EvaluadorJornadaInterna::evaluar($fecha,$h,$m,$f,$ambigua||$fueraVigencia);
                if ($fueraVigencia) $r['avisos'][]='vigencia_empleado';
                if ($m) $resumen['jornadas_con_checadas']++; else $resumen['sin_checadas']++;
                if ($r['estado']==='registros_completos') $resumen['registros_completos']++;
                if ($r['estado']==='revision') $resumen['requieren_revision']++;
                if ($h['estado']==='sin_horario' && $m) $resumen['sin_horario']++;
                foreach(['segundos_retardo'=>'retardos','segundos_salida_anticipada'=>'salidas_anticipadas','segundos_adicionales'=>'tiempo_adicional'] as $k=>$v) if ($r[$k]>0) $resumen[$v]++;
                $filas[]=['empleado_id'=>$id,'numero'=>$e->id_empleado,'nombre'=>trim(implode(' ',[$e->nombre,$e->paterno,$e->materno])),'fecha'=>$fecha,'horario'=>$h,'festivos'=>$f]+$r;
            }
        }
        return ['desde'=>$desde,'hasta'=>$hasta,'dias'=>$dias,'filas'=>$filas,'resumen'=>$resumen,'pagina'=>$empleados->currentPage(),'paginas'=>$empleados->lastPage(),'total_empleados'=>$empleados->total(),'checadas_fuera_padron'=>$fuera,'evaluacion'=>'descriptiva'];
    }
}

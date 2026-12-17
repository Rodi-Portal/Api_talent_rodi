<?php

namespace App\Services\Asistencia;

use App\Services\Checador\AttendanceHistoricalAssignmentService;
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
        $movs=$db->table('checadas')->where('id_portal',$portal)->where('id_cliente',$cliente)->whereIn('id_empleado',$ids)->whereBetween('check_time',[$anterior.' 00:00:00',$hasta.' 23:59:59'])->orderBy('check_time')->orderBy('id')->limit(30001)->get(['id','id_portal','id_cliente','id_empleado','id_asignacion','fecha','check_time','tipo','clase','origen','timezone','estatus_validacion','observacion','metodo_validacion','metadata']);
        if ($movs->count()>30000) throw ValidationException::withMessages(['periodo'=>'Demasiadas checadas; consulta un periodo menor o un empleado.']);
        $porDia=[]; foreach($movs as $m) $porDia[(int)$m->id_empleado][substr($m->check_time,0,10)][]=(array)$m;
        $asignaciones=$db->table(AsignacionHorarioInternaService::TABLE)->where('id_portal',$portal)->where('id_cliente',$cliente)->whereIn('id_empleado',[0,...$ids])->where('vigente_desde','<=',$hasta)->where(fn($q)=>$q->whereNull('vigente_hasta')->orWhere('vigente_hasta','>=',$anterior))->limit(10001)->get();
        if ($asignaciones->count()>10000) throw ValidationException::withMessages(['periodo'=>'Demasiadas asignaciones; consulta un periodo menor.']);
        $porEmpleado=[]; foreach($asignaciones as $a) $porEmpleado[(int)$a->id_empleado][]=(array)$a;
        // Reutilizar las asignaciones del checador sin modificar su configuración.
        // Cargar por página; nunca consultar la base por empleado/día.
        $referencias=$movs->pluck('id_asignacion')->filter(fn($v)=>(int)$v>0)->map(fn($v)=>(int)$v)->unique()->values()->all();
        $legacy=$db->table('checador_asignaciones')->where('id_portal',$portal)->where('id_cliente',$cliente)->whereIn('id_empleado',$ids)
            ->where(function($q)use($referencias,$anterior,$hasta){
                $q->where(fn($a)=>$a->where('activa',1)->where('fecha_inicio','<=',$hasta)->where(fn($b)=>$b->whereNull('fecha_fin')->orWhere('fecha_fin','>=',$anterior)));
                if ($referencias) $q->orWhereIntegerInRaw('id',$referencias);
            })->limit(10001)->get(['id','id_portal','id_cliente','id_empleado','id_plantilla_horario','fecha_inicio','fecha_fin','activa','created_at','updated_at']);
        if ($legacy->count()>10000) throw ValidationException::withMessages(['periodo'=>'Demasiadas asignaciones del checador; consulta un periodo menor.']);
        $legacyPorEmpleado=$legacy->groupBy('id_empleado');
        $horarioIds=$legacy->pluck('id_plantilla_horario')->filter(fn($v)=>(int)$v>0)->map(fn($v)=>(int)$v)->unique()->values()->all();
        $plantillas=$db->table('checador_horario_plantillas')->where('id_portal',$portal)->where('id_cliente',$cliente)->whereIntegerInRaw('id',$horarioIds)->get(['id','id_portal','id_cliente','nombre','timezone','tolerancia_entrada_min','tolerancia_salida_min','permite_descanso','minutos_descanso_permitidos','activo'])->keyBy('id');
        $detalles=$db->table('checador_horario_detalles')->whereIntegerInRaw('id_plantilla',$plantillas->keys()->all())->orderBy('dia_semana')->orderBy('orden')->orderBy('id')->limit(70001)->get(['id','id_plantilla','dia_semana','labora','hora_entrada','hora_salida','descanso_inicio','descanso_fin']);
        if ($detalles->count()>70000) throw ValidationException::withMessages(['periodo'=>'Demasiados detalles de horario; consulta un periodo menor.']);
        $detalles=$detalles->groupBy('id_plantilla');
        $snapshots=[];
        foreach($plantillas as $h) {
            $snapshots[(int)$h->id]=(array)$h+['detalles'=>$detalles->get($h->id,collect())->map(fn($d)=>(array)$d)->all()];
        }
        // Un lote de auditoría por página, incluyendo eventos posteriores al periodo
        // para comprobar continuidad contra la versión actual. Nunca truncar en silencio.
        $eventos=$db->table('auditoria_eventos')->where('id_portal',$portal)->where('id_cliente',$cliente)
            ->where('entidad_tipo','horario_checada')->where('resultado','exitoso')->whereIntegerInRaw('entidad_id',$plantillas->keys()->all())
            ->orderBy('created_at')->orderBy('id')->limit(10001)
            ->get(['id','id_portal','id_cliente','entidad_tipo','entidad_id','accion','resultado','created_at','datos_anteriores','datos_nuevos']);
        $versiones=[]; $zonaAudit=config('app.timezone','UTC'); $ahora=time();
        if ($eventos->count()<=10000) {
            $porHorario=$eventos->groupBy('entidad_id');
            foreach ($snapshots as $idHorario=>$snapshot) {
                $versiones[$idHorario]=HorarioHistoricoService::versiones($snapshot,$porHorario->get($idHorario,collect())->map(fn($e)=>(array)$e)->all(),$portal,$cliente,$idHorario,$zonaAudit,$ahora);
            }
        }
        $historico=new AttendanceHistoricalAssignmentService();
        // Calendario compartido vigente al consultar, no certifica el calendario histórico ni sustituye permisos.
        $festivos=$db->table('festivos_cliente as a')->join('festivos_catalogo as f',fn($j)=>$j->on('a.id_festivo','=','f.id')->on('a.id_portal','=','f.id_portal'))->where('a.id_portal',$portal)->where('a.id_cliente',$cliente)->where('a.activo',1)->whereBetween('f.fecha',[$desde,$hasta])->get(['f.fecha','f.nombre','a.es_laborado'])->groupBy('fecha');
        $filas=[];$resumen=['jornadas_con_checadas'=>0,'registros_completos'=>0,'en_curso'=>0,'requieren_revision'=>0,'sin_horario'=>0,'sin_checadas'=>0,'retardos'=>0,'salidas_anticipadas'=>0,'tiempo_adicional'=>0,'tiempo_adicional_estimado'=>0];
        foreach($empleados as $e) {
            $id=(int)$e->id; $intervalos=array_merge($porEmpleado[0]??[],$porEmpleado[$id]??[]);
            $asignacionesMiPortal=$legacyPorEmpleado->get($id,collect());
            $resolver=function(string $fecha,array $movimientos)use($intervalos,$id,$portal,$cliente,$historico,$asignacionesMiPortal,$snapshots,$versiones,$zonaAudit){
                // La confirmación administrativa de archivo no sustituye evidencia de otros canales.
                $aplicables=$intervalos;
                if (!EvaluadorJornadaInterna::archivoOriginal($movimientos)) {
                    $aplicables=array_values(array_filter($intervalos,static function($a){
                        $h=json_decode($a['horario_json'],true);
                        return ($h['confirmacion_compartida']['version']??null)!==1;
                    }));
                }
                $interno=EvaluadorJornadaInterna::horario($aplicables,$id,$fecha);
                $referencia=$historico->resolver($portal,$cliente,$id,collect($movimientos)->map(fn($m)=>(object)$m),$asignacionesMiPortal);
                return HorarioMiPortalReferencia::resolver($interno,$referencia,$asignacionesMiPortal->all(),$snapshots,$id,$fecha,$versiones,$movimientos,$zonaAudit);
            };
            $prev=$resolver($anterior,$porDia[$id][$anterior]??[]);
            $prevFecha=$anterior;
            foreach($dias as $fecha) {
                $m=$porDia[$id][$fecha]??[];
                $h=$resolver($fecha,$m);
                $prevMovs=$porDia[$id][$prevFecha]??[];
                $ambigua=in_array($prev['estado'],['nocturno','horario_especial','horario_ambiguo','cambio_horario'],true)
                    && (($prev['historico_confirmado']??true) || (bool)$prevMovs);
                $ultimoPrev=$prevMovs?end($prevMovs):null;
                if ($ultimoPrev && $ultimoPrev['tipo']==='in') $ambigua=true;
                $prev=$h; $prevFecha=$fecha;
                // No usar la situación actual del empleado para afirmar que trabajaba antes de su ingreso o después de su salida.
                $fueraVigencia=($e->fecha_ingreso && $e->fecha_ingreso!=='0000-00-00' && $fecha<$e->fecha_ingreso)||($e->fecha_salida && $e->fecha_salida!=='0000-00-00' && $fecha>$e->fecha_salida);
                if (!$m && $fueraVigencia) continue;
                $f=$festivos->get($fecha,collect())->map(fn($r)=>(array)$r)->all();
                $r=EvaluadorJornadaInterna::evaluar($fecha,$h,$m,$f,$ambigua||$fueraVigencia,$zonaAudit,$ahora);
                // La observación se usa en el servidor; no ampliar la exposición de datos originales.
                foreach ($r['movimientos'] as &$movimiento) unset($movimiento['observacion'],$movimiento['metadata']);
                unset($movimiento);
                if ($fueraVigencia) $r['avisos'][]='vigencia_empleado';
                if ($m) $resumen['jornadas_con_checadas']++; else $resumen['sin_checadas']++;
                if ($r['estado']==='registros_completos') $resumen['registros_completos']++;
                if ($r['estado']==='en_curso') $resumen['en_curso']++;
                if ($r['estado']==='revision') $resumen['requieren_revision']++;
                if ($h['estado']==='sin_horario' && $m) $resumen['sin_horario']++;
                foreach(['segundos_retardo'=>'retardos','segundos_salida_anticipada'=>'salidas_anticipadas','segundos_adicionales'=>'tiempo_adicional'] as $k=>$v) if ($r[$k]>0) $resumen[$v]++;
                if ($r['segundos_adicionales_estimados']>0) $resumen['tiempo_adicional_estimado']++;
                $filas[]=['empleado_id'=>$id,'numero'=>$e->id_empleado,'nombre'=>trim(implode(' ',[$e->nombre,$e->paterno,$e->materno])),'fecha'=>$fecha,'horario'=>$h,'festivos'=>$f]+$r;
            }
        }
        return ['desde'=>$desde,'hasta'=>$hasta,'dias'=>$dias,'filas'=>$filas,'resumen'=>$resumen,'pagina'=>$empleados->currentPage(),'paginas'=>$empleados->lastPage(),'total_empleados'=>$empleados->total(),'checadas_fuera_padron'=>$fuera,'evaluacion'=>'descriptiva'];
    }
}

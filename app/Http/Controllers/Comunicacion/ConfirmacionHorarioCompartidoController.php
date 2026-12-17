<?php

namespace App\Http\Controllers\Comunicacion;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use App\Services\Auth\AdminClientScopeService;
use App\Services\Auditoria\AuditoriaService;
use App\Services\Asistencia\AsignacionHorarioInternaService;
use App\Services\Asistencia\EvaluadorJornadaInterna;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Confirmación administrativa acotada: únicamente evidencia del horario de archivos históricos. */
final class ConfirmacionHorarioCompartidoController extends Controller
{
    public function __construct(private AdminClientScopeService $scope, private AuditoriaService $audit) {}

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['historico'=>$message]);
    }

    /** La fecha de corte se deriva en el servidor en la zona del horario. */
    public static function finHistorico(string $desde, ?string $hasta, string $hoy, bool $integral): string
    {
        if ($integral) $hasta=(new \DateTimeImmutable($hoy))->modify('-1 day')->format('Y-m-d');
        if (!AsignacionHorarioInternaService::fechaValida($desde) || $hasta===null || !AsignacionHorarioInternaService::fechaValida($hasta) || $desde>$hasta || $hasta>=$hoy || (new \DateTimeImmutable($desde))->diff(new \DateTimeImmutable($hasta))->days>($integral?89:30)) self::fail($integral?'Selecciona una fecha anterior dentro de los últimos 90 días.':'Selecciona un periodo pasado de 1 a 31 días.');
        return $hasta;
    }

    public function store(Request $request, int $id)
    {
        $admin=$request->user();
        abort_unless($admin instanceof AdministradorAuth,403);
        $v=$request->validate([
            'id_cliente'=>'required|integer|min:1', 'id_horario'=>'required|integer|min:1',
            'modo'=>'sometimes|in:historica,integral',
            'desde'=>'required|date_format:Y-m-d', 'hasta'=>'required_unless:modo,integral|prohibited_if:modo,integral|date_format:Y-m-d',
            'empleados'=>'required|array|min:1|max:500', 'empleados.*'=>'required|integer|min:1|distinct',
            'confirmar_historico'=>'sometimes|boolean', 'token'=>'sometimes|required|string|regex:/^[a-f0-9]{64}$/D',
        ]);
        if (array_diff(array_keys($request->all()),['id_cliente','id_horario','modo','desde','hasta','empleados','confirmar_historico','token'])) self::fail('Campos fuera del contrato de confirmación.');
        $portal=(int)$admin->id_portal; $cliente=(int)$v['id_cliente'];
        abort_unless(in_array($cliente,array_map('intval',$this->scope->authorizeRequestedClients($admin,[$cliente])),true),403);
        $ids=array_map('intval',$v['empleados']); sort($ids);
        $desde=$v['desde']; $integral=($v['modo']??'historica')==='integral';
        $hastaSolicitada=$v['hasta']??null;
        $db=DB::connection('portal_main');
        return $db->transaction(function()use($db,$admin,$request,$id,$v,$portal,$cliente,$ids,$desde,$hastaSolicitada,$integral){
            $scoped=fn(string $t)=>$db->table($t)->where('id_portal',$portal)->where('id_cliente',$cliente);
            abort_unless($db->table('cliente')->where('id_portal',$portal)->where('id',$cliente)->lockForUpdate()->first(['id']),403);
            $p=$scoped('checador_checada_plantillas')->where('id',$id)->where('activo',1)->lockForUpdate()->first();
            $h=$scoped('checador_horario_plantillas')->where('id',(int)$v['id_horario'])->where('activo',1)->lockForUpdate()->first();
            if (!$p || !$h || !$db->table('checador_checada_plantilla_horarios')->where('id_plantilla',$id)->where('id_horario_plantilla',$h->id)->where('activo',1)->exists()) self::fail('Horario o política no disponible en la sucursal.');
            if ($db->table('checador_checada_plantilla_metodos')->where('id_plantilla',$id)->exists()) self::fail('Esta operación no modifica políticas de registro móvil.');
            $hoy=now($h->timezone)->toDateString();
            $hasta=self::finHistorico($desde,$hastaSolicitada,$hoy,$integral);
            if ($integral && collect(['checador_checada_plantilla_ubicaciones','checador_checada_plantilla_aprobadores'])->contains(fn($t)=>$db->table($t)->where('id_plantilla',$id)->exists())) self::fail('El alta histórica integral requiere una política exclusivamente laboral, sin configuración móvil.');
            $personas=$scoped('empleados')->whereIn('id',$ids)->where('eliminado',0)->where('status',1)->orderBy('id')->lockForUpdate()->get(['id','fecha_ingreso','fecha_salida']);
            if ($personas->count()!==count($ids) || $personas->contains(fn($e)=>($e->fecha_ingreso && $e->fecha_ingreso!=='0000-00-00' && $e->fecha_ingreso>$desde)||($e->fecha_salida && $e->fecha_salida!=='0000-00-00' && $e->fecha_salida<($integral?$hoy:$hasta)))) self::fail('Hay colaboradores fuera del alcance o de su vigencia laboral.');
            $actuales=$scoped('checador_asignaciones')->whereIn('id_empleado',$ids)->where('activa',1)->where('fecha_inicio','<=',$hoy)->where(fn($q)=>$q->whereNull('fecha_fin')->orWhere('fecha_fin','>=',$hoy))->orderBy('id')->lockForUpdate()->get();
            $actualPor=$actuales->groupBy('id_empleado');
            if (!$integral) {
                foreach($ids as $e){
                    $a=$actualPor->get($e,collect());
                    if($a->count()!==1 || (int)$a[0]->id_plantilla_checada!==$id || (int)$a[0]->id_plantilla_horario!==(int)$h->id) self::fail('Todos los seleccionados deben tener actualmente esta política y este horario, sin conflictos.');
                }
            } elseif ($actuales->isNotEmpty()) self::fail('El alta integral es para colaboradores sin asignación vigente. Para los ya asignados, usa Confirmar horario histórico.');
            // En el alta inicial no puede existir otra asignación desde el inicio, ni programada.
            $anteriores=$scoped('checador_asignaciones')->whereIn('id_empleado',$ids)
                ->when(!$integral,fn($q)=>$q->where('fecha_inicio','<=',$hasta))
                ->where(fn($q)=>$q->whereNull('fecha_fin')->orWhere('fecha_fin','>=',$desde))->orderBy('id')->lockForUpdate()->get();
            if ($anteriores->contains(fn($a)=>$integral || !$actuales->contains('id',$a->id))) self::fail('Existe otra asignación del checador en el periodo o una programación incompatible.');
            if ($scoped(AsignacionHorarioInternaService::TABLE)->whereIn('id_empleado',[0,...$ids])->when(!$integral,fn($q)=>$q->where('vigente_desde','<=',$hasta))->where(fn($q)=>$q->whereNull('vigente_hasta')->orWhere('vigente_hasta','>=',$desde))->exists()) self::fail('Existe una asignación administrativa o confirmación histórica incompatible. No se reemplazará.');
            if ($integral) {
                $ayer=(new \DateTimeImmutable($hoy))->modify('-1 day')->format('Y-m-d');
                if ($scoped('checadas')->whereIn('id_empleado',$ids)->where('fecha','>=',$ayer)->exists()) self::fail('Hay checadas recientes. Revisa la jornada antes de asignar.');
                if ($scoped('calendario_eventos')->whereIn('id_empleado',$ids)->where('id_tipo',9)->where('eliminado',0)->where('fin','>=',$desde)->where(fn($q)=>$q->whereNull('estado_aprobacion')->orWhereNotIn('estado_aprobacion',['cancelado','rechazado']))->exists()) self::fail('Existen horas extra registradas en el intervalo. No se sustituirán sus reglas.');
            }
            if ($db->table('pre_nomina_empleados as n')->join('periodos_nomina as p','p.id','=','n.id_periodo_nomina')->where('p.id_portal',$portal)->whereIn('n.id_empleado',$ids)->when(!$integral,fn($q)=>$q->where('p.fecha_inicio','<=',$hasta))->where('p.fecha_fin','>=',$desde)->exists()) self::fail('Existen prenóminas guardadas en el periodo.');
            if ($db->table('integration_payroll_dispatches as d')->join('periodos_nomina as p','p.id','=','d.local_period_id')->where('d.portal_id',$portal)->where('p.id_portal',$portal)->whereIn('d.local_employee_id',$ids)->when(!$integral,fn($q)=>$q->where('p.fecha_inicio','<=',$hasta))->where('p.fecha_fin','>=',$desde)->exists()) self::fail('Existe un envío de nómina en el periodo.');
            // No reinterpretar capturas móviles, referencias originales ni regularizaciones.
            $mov=$scoped('checadas')->whereIn('id_empleado',$ids)->whereBetween('fecha',[$desde,$hasta]);
            if ((clone $mov)->where(fn($q)=>$q->whereNotNull('id_asignacion')->orWhereNotNull('metodo_validacion')->orWhereNull('origen')->orWhereNotIn('origen',['csv','excel']))->exists()) self::fail('Hay checadas con evidencia de otro origen; se requiere revisión separada.');
            $conteo=(clone $mov)->count();
            $evidencia=null;
            if ($integral) {
                if ($conteo>30000) self::fail('Demasiadas checadas para una confirmación. Selecciona menos empleados.');
                $evidencia=(clone $mov)->orderBy('id')->limit(30001)->lockForUpdate()->get(['id','id_empleado','fecha','check_time','tipo','clase','origen','timezone','id_asignacion','metodo_validacion','estatus_validacion','metadata'])->map(fn($m)=>(array)$m)->all();
                if (count($evidencia)!==$conteo || !EvaluadorJornadaInterna::archivoOriginal($evidencia)) self::fail('Hay evidencia incompatible o el archivo cambió. Revisa nuevamente.');
                $evidencia=hash('sha256',json_encode($evidencia,JSON_THROW_ON_ERROR));
            }
            $detalles=$db->table('checador_horario_detalles')->where('id_plantilla',$h->id)->orderBy('dia_semana')->orderBy('orden')->orderBy('id')->lockForUpdate()->get(['dia_semana','labora','hora_entrada','hora_salida','descanso_inicio','descanso_fin','orden'])->map(fn($d)=>(array)$d)->all();
            if(count($detalles)!==7 || count(array_unique(array_column($detalles,'dia_semana')))!==7) self::fail('Solo se admiten horarios de un turno por día.');
            $snapshot=['id_horario'=>(int)$h->id,'nombre'=>$h->nombre,'timezone'=>$h->timezone,'tolerancia_entrada_min'=>(int)$h->tolerancia_entrada_min,'tolerancia_salida_min'=>(int)$h->tolerancia_salida_min,'permite_descanso'=>(bool)$h->permite_descanso,'minutos_descanso_permitidos'=>(int)$h->minutos_descanso_permitidos,'detalles'=>$detalles,'confirmacion_compartida'=>['version'=>1,'id_politica'=>$id]];
            // Validar los siete días con el mismo evaluador, aun si el intervalo es menor.
            for($d=new \DateTimeImmutable('2026-01-04'),$i=0;$i<7;$i++,$d=$d->modify('+1 day')){
                $f=$d->format('Y-m-d'); $r=EvaluadorJornadaInterna::horario([['id'=>1,'id_empleado'=>1,'id_horario'=>$h->id,'vigente_desde'=>$f,'vigente_hasta'=>$f,'horario_json'=>json_encode($snapshot,JSON_THROW_ON_ERROR)]],1,$f);
                if(!in_array($r['estado'],['diurno','descanso'],true)) self::fail('Horarios nocturnos o especiales requieren revisión separada.');
            }
            $token=hash_hmac('sha256',json_encode([(int)$admin->id,$portal,$cliente,$id,$ids,$desde,$hasta,$snapshot,$actuales->all(),$anteriores->all(),$conteo,$integral,$hoy,$evidencia,$p->id_politica_checadas,$p->codigo_politica_horas_extras],JSON_THROW_ON_ERROR),(string)config('app.key'));
            $resumen=['elegibles'=>count($ids),'altas'=>count($ids),'alta_integral'=>$integral,'vigencia_politica'=>$integral?$desde:null,'reasignaciones'=>0,'omitidos'=>0,'fecha_inicio'=>$desde,'fecha_fin'=>$hasta,'checadas'=>$conteo,'horario'=>$snapshot['nombre'],'timezone'=>$snapshot['timezone'],'tolerancia_entrada'=>$snapshot['tolerancia_entrada_min'],'tolerancia_salida'=>$snapshot['tolerancia_salida_min'],'descanso'=>$snapshot['minutos_descanso_permitidos'],'detalles'=>$detalles];
            if (!isset($v['token'])) return response()->json(['ok'=>true,'data'=>$resumen+['token'=>$token]]);
            if (!hash_equals($token,$v['token'])) return response()->json(['ok'=>false,'message'=>'La configuración cambió. Revisa el impacto nuevamente.'],409);
            if (empty($v['confirmar_historico'])) self::fail('Confirma expresamente el horario del periodo.');
            if ($integral && (new \App\Models\AuditoriaEvento())->getConnection()!==$db) throw new \RuntimeException('Auditoría fuera de la conexión de asignaciones.');
            $rows=[];
            $nuevas=[];
            foreach($ids as $e){
                if ($integral) {
                    // Vigencia declarada hoy por el administrador; nunca retrofechar created_at.
                    $stamp=now();
                    $asignacion=['id_portal'=>$portal,'id_cliente'=>$cliente,'id_empleado'=>$e,'id_plantilla_horario'=>(int)$h->id,'id_plantilla_checada'=>$id,'fecha_inicio'=>$desde,'fecha_fin'=>null,'prioridad'=>1,'activa'=>1,'created_at'=>$stamp,'updated_at'=>$stamp];
                    $aId=$db->table('checador_asignaciones')->insertGetId($asignacion);
                    $nuevas[]=['id'=>$aId]+$asignacion;
                }
                $row=['id_portal'=>$portal,'id_cliente'=>$cliente,'id_empleado'=>$e,'id_horario'=>(int)$h->id,'vigente_desde'=>$desde,'vigente_hasta'=>$hasta,'horario_json'=>json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),'created_at'=>now()];
                $key=$db->table(AsignacionHorarioInternaService::TABLE)->insertGetId($row);
                $this->audit->registrarObligatorio(['id_portal'=>$portal,'id_cliente'=>$cliente,'actor_tipo'=>'administrador','actor_id'=>(int)$admin->id,'modulo'=>'comunicacion','entidad_tipo'=>'asignacion_horario_interna','entidad_id'=>$key,'accion'=>'asignar_horario','resultado'=>'exitoso','descripcion'=>'Confirmación administrativa del horario histórico de archivo.','datos_nuevos'=>$row+['modo'=>$integral?'alta_integral_compartida':'historica_compartida','id_politica_compartida'=>$id]],$request);
                $rows[]=$key;
            }
            if ($integral) {
                $this->audit->registrarObligatorio(['id_portal'=>$portal,'id_cliente'=>$cliente,'actor_tipo'=>'administrador','actor_id'=>(int)$admin->id,'modulo'=>'comunicacion','entidad_tipo'=>'plantilla_checada_asignaciones','entidad_id'=>$id,'accion'=>'asignar_politica_compartida','resultado'=>'exitoso','descripcion'=>'Alta inicial con vigencia histórica declarada y horario confirmado.','datos_anteriores'=>['asignaciones'=>[]],'datos_nuevos'=>['asignaciones'=>$nuevas,'confirmaciones_historicas'=>$rows,'desde'=>$desde,'hasta'=>$hasta]],$request);
            }
            return response()->json(['ok'=>true,'data'=>$resumen+['asignados'=>count($rows),'ids'=>$rows,'asignaciones_nuevas'=>count($nuevas)]]);
        });
    }
}

<?php
namespace App\Http\Controllers\Api\Comunicacion360\Checador;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use App\Services\Auditoria\AuditoriaService;
use App\Services\Auth\AdminClientScopeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ChecadorAsignacionController extends Controller
{
    public function __construct(
        private AdminClientScopeService $clientScope,
        private AuditoriaService $auditoria
    ) {}
    public function empleadosConAcceso(Request $request)
    {
        $data = $request->validate([
            'sucursales'   => [
                'required',
                'array',
                'min:1',
            ],
            'sucursales.*' => [
                'required',
                'integer',
                'min:1',
            ],
        ]);

        $administrator = $this->administrator($request);

        $clientIds = $this->clientScope
            ->authorizeRequestedClients(
                $administrator,
                $data['sucursales']
            );

        $empleados = DB::connection('portal_main')
            ->table('empleados as e')
            ->join('cliente as c', function ($join) {
                $join
                    ->on('c.id', '=', 'e.id_cliente')
                    ->on(
                        'c.id_portal',
                        '=',
                        'e.id_portal'
                    );
            })
            ->select([
                'e.id',
                'e.id_empleado',
                'e.nombre',
                'e.paterno',
                'e.materno',
                'e.correo',
                'e.puesto',
                'e.departamento',
                'e.id_cliente',
                'e.status',
                'e.force_password_change',
                'e.last_login_at',
                'e.password_changed_at',
                'c.nombre as nombre_sucursal',
            ])
            ->where(
                'e.id_portal',
                (int) $administrator->id_portal
            )
            ->whereIn('e.id_cliente', $clientIds)
            ->where('e.status', 1)
            ->where('e.eliminado', 0)
            ->whereNotNull('e.password')
            ->where('e.password', '<>', '')
            ->orderBy('c.nombre')
            ->orderBy('e.nombre')
            ->orderBy('e.paterno')
            ->orderBy('e.materno')
            ->get();

        $result = $empleados
            ->map(function ($item) {
                $nombreCompleto = trim(collect([
                    $item->nombre,
                    $item->paterno,
                    $item->materno,
                ])->filter()->implode(' '));

                return [
                    'id'                        => (int) $item->id,
                    'id_empleado'               =>
                    $item->id_empleado,
                    'nombre'                    => $item->nombre,
                    'paterno'                   => $item->paterno,
                    'materno'                   => $item->materno,
                    'nombre_completo'           =>
                    $nombreCompleto,
                    'correo'                    => $item->correo,
                    'puesto'                    => $item->puesto,
                    'departamento'              =>
                    $item->departamento,
                    'id_cliente'                =>
                    (int) $item->id_cliente,
                    'nombre_sucursal'           =>
                    $item->nombre_sucursal,
                    'status'                    => (int) $item->status,
                    'tiene_acceso'              => true,
                    'force_password_change'     =>
                    (int) (
                        $item->force_password_change ?? 0
                    ),
                    'last_login_at'             =>
                    $item->last_login_at,
                    'ultimo_envio_credenciales' =>
                    $item->password_changed_at,
                ];
            })
            ->values();

        return response()->json([
            'ok'      => true,
            'message' =>
            'Empleados con acceso obtenidos correctamente.',
            'data'    => $result,
        ]);
    }

    /** Filtros de padrón compartido: incluyen vigencias programadas y asignaciones anteriores sin confundirlas. */
    private function filtrarCandidatos($base, string $fecha, string $filtro, string $buscar, ?int $politica = null): void
    {
        if (trim($buscar) !== '') {
            $q = trim($buscar);
            $base->where(fn($w) => $w->whereRaw('LOCATE(?, CAST(empleados.id_empleado AS CHAR)) > 0',[$q])->orWhereRaw("LOCATE(?, CONCAT_WS(' ',empleados.nombre,empleados.paterno,empleados.materno)) > 0",[$q]));
        }
        $compartida = fn($q) => $q->selectRaw('1')->from('checador_asignaciones as a')
            ->whereColumn('a.id_portal','empleados.id_portal')->whereColumn('a.id_cliente','empleados.id_cliente')->whereColumn('a.id_empleado','empleados.id')
            ->where('a.activa',1)->where(fn($w)=>$w->whereNull('a.fecha_fin')->orWhere('a.fecha_fin','>=',$fecha));
        $anterior = fn($q) => $q->selectRaw('1')->from('asignaciones_horarios_interna as a')
            ->whereColumn('a.id_portal','empleados.id_portal')->whereColumn('a.id_cliente','empleados.id_cliente')
            ->where(fn($w)=>$w->where('a.id_empleado',0)->orWhereColumn('a.id_empleado','empleados.id'))
            ->where(fn($w)=>$w->whereNull('a.vigente_hasta')->orWhere('a.vigente_hasta','>=',$fecha));
        if ($filtro==='sin_politica') $base->whereNotExists($compartida)->whereNotExists($anterior);
        elseif ($filtro==='compartida') $base->whereExists($compartida);
        elseif ($filtro==='anterior') $base->whereExists($anterior);
        elseif ($filtro==='esta_politica') $base->whereExists(function($q)use($compartida,$politica,$fecha){$compartida($q)->where('a.id_plantilla_checada',$politica)->where('a.fecha_inicio','<=',$fecha);});
        elseif ($filtro==='otra_politica') $base->whereExists(function($q)use($compartida,$politica,$fecha){$compartida($q)->where('a.id_plantilla_checada','<>',$politica)->where('a.fecha_inicio','<=',$fecha);});
    }

    public function candidatos360(Request $request, int $id)
    {
        return $this->candidatosCompartidos($request, $id, true);
    }

    public function asignar360(Request $request, int $id)
    {
        return $this->asignarCompartida($request, $id, true);
    }

    public function candidatosCompartidos(Request $request, int $id, bool $soloMiPortal = false)
    {
        $v = $request->validate(['pagina'=>'sometimes|integer|between:1,10000','q'=>'nullable|string|max:100','filtro'=>'sometimes|in:todos,sin_politica,compartida,anterior,esta_politica,otra_politica','id_horario'=>'sometimes|integer|min:1']);
        $admin = $this->administrator($request);
        $db = DB::connection('portal_main');
        $p = $this->politicaCompartida($db, $admin, $id);
        $horarios=$db->table('checador_horario_plantillas as h')->join('checador_checada_plantilla_horarios as ph','ph.id_horario_plantilla','=','h.id')->where('ph.id_plantilla',$id)->where('ph.activo',1)->where('h.id_portal',$p->id_portal)->where('h.id_cliente',$p->id_cliente)->where('h.activo',1);
        if (isset($v['id_horario'])) $horarios->where('h.id',$v['id_horario']);
        $zona=$horarios->orderBy('h.id')->value('h.timezone');
        if (isset($v['id_horario']) && !$zona) throw \Illuminate\Validation\ValidationException::withMessages(['id_horario'=>'Horario no disponible en la política.']);
        $fecha=now($zona ?: 'America/Mexico_City')->toDateString();
        $base = $db->table('empleados')->where('id_portal',$p->id_portal)->where('id_cliente',$p->id_cliente)->where('status',1)->where('eliminado',0);
        if ($soloMiPortal) $base->whereNotNull('password')->where('password','<>','');
        $this->filtrarCandidatos($base,$fecha,$v['filtro']??'todos',$v['q']??'',$id);
        $page = $base->orderBy('nombre')->orderBy('paterno')->orderBy('id')->paginate(20,['id','id_empleado','nombre','paterno','materno'],'page',(int)($v['pagina'] ?? 1));
        $rows = $page->getCollection();
        $ids = $rows->pluck('id')->map(fn($x)=>(int)$x)->all();
        $actuales=$db->table('checador_asignaciones as a')->leftJoin('checador_checada_plantillas as p',fn($j)=>$j->on('p.id','=','a.id_plantilla_checada')->on('p.id_portal','=','a.id_portal')->on('p.id_cliente','=','a.id_cliente'))
            ->where('a.id_portal',$p->id_portal)->where('a.id_cliente',$p->id_cliente)->whereIn('a.id_empleado',$ids)->where('a.activa',1)->where(fn($q)=>$q->whereNull('a.fecha_fin')->orWhere('a.fecha_fin','>=',$fecha))->get(['a.id_empleado','a.id_plantilla_checada','a.fecha_inicio','p.nombre'])->groupBy('id_empleado');
        $anteriores=$db->table('asignaciones_horarios_interna')->where('id_portal',$p->id_portal)->where('id_cliente',$p->id_cliente)->whereIn('id_empleado',[0,...$ids])->where(fn($q)=>$q->whereNull('vigente_hasta')->orWhere('vigente_hasta','>=',$fecha))->distinct()->pluck('id_empleado')->flip();
        $data=$rows->map(function($e)use($actuales,$anteriores,$fecha,$id){
            $grupo=$actuales->get($e->id,collect());
            $vigentes=$grupo->filter(fn($a)=>$a->fecha_inicio<=$fecha);
            $legacy=$anteriores->has(0)||$anteriores->has($e->id);
            return ['id'=>(int)$e->id,'numero'=>$e->id_empleado,'nombre'=>trim(implode(' ',[$e->nombre,$e->paterno,$e->materno])),
                'tiene_asignaciones'=>$grupo->isNotEmpty()||$legacy,'asignacion_anterior'=>$legacy,'programada'=>$grupo->contains(fn($a)=>$a->fecha_inicio>$fecha),
                'politicas'=>$vigentes->pluck('nombre')->filter()->unique()->values()->all(),'en_esta_politica'=>$vigentes->contains(fn($a)=>(int)$a->id_plantilla_checada===$id)];
        })->values();
        return response()->json(['ok'=>true,'data'=>$data,'pagina'=>$page->currentPage(),'paginas'=>$page->lastPage(),'total'=>$page->total(),'fecha_inicio'=>$fecha]);
    }

    private function politicaCompartida($db, AdministradorAuth $admin, int $id, bool $lock = false)
    {
        $p = $db->table('checador_checada_plantillas')->where('id',$id)->where('id_portal',(int)$admin->id_portal)->first(['id','id_portal','id_cliente','nombre','activo']);
        abort_unless($p,404);
        $this->clientScope->authorizeRequestedClients($admin,[(int)$p->id_cliente]);
        if ($lock) {
            $this->bloquearClienteAsignaciones($db,(int)$p->id_portal,(int)$p->id_cliente);
            $p = $db->table('checador_checada_plantillas')->where('id',$id)->where('id_portal',(int)$admin->id_portal)->where('id_cliente',$p->id_cliente)->lockForUpdate()->first(['id','id_portal','id_cliente','nombre','activo']);
            abort_unless($p,404);
        }
        return $p;
    }

    public function asignarCompartida(Request $request, int $id, bool $soloMiPortal = false)
    {
        $v = $request->validate([
            'alcance'=>'required|in:sucursal,empleados,filtrados',
            'empleados'=>'required_if:alcance,empleados|prohibited_unless:alcance,empleados|array|min:1|max:500',
            'filtro'=>'required_if:alcance,filtrados|prohibited_unless:alcance,filtrados|in:todos,sin_politica,compartida,anterior,esta_politica,otra_politica',
            'fecha_inicio'=>'sometimes|date_format:Y-m-d',
            'q'=>'nullable|string|max:100|prohibited_unless:alcance,filtrados',
            'migrar_interna'=>'sometimes|boolean',
            'empleados.*'=>'integer|min:1|distinct',
            'id_horario'=>'required|integer|min:1',
            'token'=>'nullable|string|regex:/^[a-f0-9]{64}$/D',
        ]);
        if (array_diff(array_keys($request->all()),['alcance','empleados','id_horario','token','filtro','q','migrar_interna','fecha_inicio'])) throw \Illuminate\Validation\ValidationException::withMessages(['politica'=>'Campos fuera del contrato de asignación.']);
        if (!empty($v['migrar_interna']) && $soloMiPortal) throw \Illuminate\Validation\ValidationException::withMessages(['migrar_interna'=>'La transición anterior corresponde a Comunicación Interna.']);
        $admin = $this->administrator($request);
        $db = DB::connection('portal_main');
        return $db->transaction(function() use($db,$admin,$id,$v,$request,$soloMiPortal) {
            $p = $this->politicaCompartida($db,$admin,$id,true);
            if (!(bool)$p->activo) throw \Illuminate\Validation\ValidationException::withMessages(['politica'=>'La política no está activa.']);
            $portal=(int)$p->id_portal; $cliente=(int)$p->id_cliente;
            $h = $db->table('checador_horario_plantillas as h')->join('checador_checada_plantilla_horarios as ph','ph.id_horario_plantilla','=','h.id')->where('ph.id_plantilla',$id)->where('ph.activo',1)->where('h.id',(int)$v['id_horario'])->where('h.id_portal',$portal)->where('h.id_cliente',$cliente)->where('h.activo',1)->lockForUpdate()->first(['h.id','h.timezone']);
            if (!$h || !$h->timezone || !in_array($h->timezone,\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC),true)) throw \Illuminate\Validation\ValidationException::withMessages(['id_horario'=>'Selecciona un horario activo vinculado con zona horaria válida.']);
            $hoy=now($h->timezone)->toDateString();
            $ayer=now($h->timezone)->subDay()->toDateString();
            if (isset($v['fecha_inicio']) && $v['fecha_inicio']!==$hoy) throw \Illuminate\Validation\ValidationException::withMessages(['fecha_inicio'=>'Por seguridad, esta operación aplica desde la fecha actual del horario. Las programaciones existentes se conservan.']);
            $roster=$db->table('empleados')->where('id_portal',$portal)->where('id_cliente',$cliente)->where('status',1)->where('eliminado',0);
            if ($soloMiPortal) $roster->whereNotNull('password')->where('password','<>','');
            if ($v['alcance']==='empleados') $roster->whereIn('id',$v['empleados']);
            if ($v['alcance']==='filtrados') $this->filtrarCandidatos($roster,$hoy,$v['filtro'],$v['q']??'',$id);
            $personas=$roster->orderBy('id')->limit(5001)->lockForUpdate()->get(['id','id_empleado','nombre','paterno','materno'])->keyBy('id');
            $ids=$personas->keys()->map(fn($x)=>(int)$x)->all();
            if (count($ids)>5000) throw \Illuminate\Validation\ValidationException::withMessages(['empleados'=>'Selecciona grupos de hasta 500 empleados.']);
            if ($v['alcance']==='empleados' && count($ids)!==count($v['empleados'])) throw \Illuminate\Validation\ValidationException::withMessages(['empleados'=>'La selección contiene empleados no autorizados o inactivos.']);
            $bloqueados=[]; $previas=[]; $cambios=[]; $internas=[]; $migraciones=[];
            $exclusivas=['checador_checada_plantilla_metodos','checador_checada_plantilla_ubicaciones','checador_checada_plantilla_aprobadores'];
            $destinoMovil=collect($exclusivas)->contains(fn($t)=>$db->table($t)->where('id_plantilla',$id)->exists());
            foreach(array_chunk($ids,500) as $lote) {
                // No borrar filas ni tocar asignaciones de registro móvil desde esta operación.
                $filas=$db->table('checador_asignaciones')->where('id_portal',$portal)->where('id_cliente',$cliente)->whereIn('id_empleado',$lote)
                    ->where('activa',1)->where(fn($q)=>$q->whereNull('fecha_fin')->orWhere('fecha_fin','>=',$ayer))
                    ->orderBy('id')->lockForUpdate()->get(['id','id_empleado','id_plantilla_checada','id_plantilla_horario','fecha_inicio','fecha_fin','prioridad','activa']);
                $plantillas=$filas->pluck('id_plantilla_checada')->filter()->unique()->values()->all();
                $conMetodos=collect();foreach($exclusivas as $t) $conMetodos=$conMetodos->merge($db->table($t)->whereIn('id_plantilla',$plantillas)->distinct()->pluck('id_plantilla'));
                $conMetodos=$conMetodos->unique()->flip();
                $zonas=$db->table('checador_horario_plantillas')->where('id_portal',$portal)->where('id_cliente',$cliente)->whereIn('id',$filas->pluck('id_plantilla_horario')->unique()->all())->pluck('timezone','id');
                foreach($filas->groupBy('id_empleado') as $e=>$grupo) {
                    $e=(int)$e;
                    // If zones differ, do not decide their effective dates using the target zone.
                    if ($grupo->contains(fn($a)=>$zonas->get($a->id_plantilla_horario)!==$h->timezone)) {$bloqueados[$e]='zona_distinta';continue;}
                    $grupo=$grupo->filter(fn($a)=>$a->fecha_fin===null || $a->fecha_fin >= $hoy)->values();
                    if ($grupo->isEmpty()) continue;
                    $previas[$e]=$grupo->map(fn($a)=>(array)$a)->all();
                    if ($grupo->contains(fn($a)=>!$a->fecha_inicio || $a->fecha_inicio>$hoy)) {$bloqueados[$e]='asignacion_programada';continue;}
                    if ($grupo->count()!==1) {$bloqueados[$e]='asignacion_multiple';continue;}
                    $a=$grupo->first();
                    if ((int)$a->id_plantilla_checada===$id && (int)$a->id_plantilla_horario===(int)$h->id) {$bloqueados[$e]='ya_asignado';continue;}
                    if (!$a->id_plantilla_checada || (!$soloMiPortal && ($destinoMovil || $conMetodos->has($a->id_plantilla_checada)))) {$bloqueados[$e]='asignacion_movil';continue;}
                    if ($zonas->get($a->id_plantilla_horario)!==$h->timezone) {$bloqueados[$e]='zona_distinta';continue;}
                    $cambios[$e]=(array)$a;
                }
                // Transición explícita de la asignación individual anterior, sin borrar su snapshot.
                $anteriores=$db->table('asignaciones_horarios_interna')->where('id_portal',$portal)->where('id_cliente',$cliente)->whereIn('id_empleado',[0,...$lote])->where(fn($q)=>$q->whereNull('vigente_hasta')->orWhere('vigente_hasta','>=',$hoy))->orderBy('id')->lockForUpdate()->get()->groupBy('id_empleado');
                foreach($lote as $e) {
                    $individuales=$anteriores->get($e,collect()); $sucursal=$anteriores->get(0,collect());
                    if ($individuales->isEmpty() && $sucursal->isEmpty()) continue;
                    $internas[$e]=$individuales->concat($sucursal)->map(fn($a)=>[(int)$a->id,$a->vigente_desde,$a->vigente_hasta,(int)$a->id_horario,$a->id_politica_asistencia,hash('sha256',(string)$a->horario_json)])->all();
                    if (empty($v['migrar_interna'])) {$bloqueados[$e]='asignacion_interna';continue;}
                    if (isset($bloqueados[$e]) || isset($cambios[$e]) || isset($previas[$e])) {$bloqueados[$e]='asignacion_interna_conflicto';continue;}
                    if ($sucursal->isNotEmpty()) {$bloqueados[$e]='asignacion_interna_sucursal';continue;}
                    if ($individuales->count()!==1) {$bloqueados[$e]='asignacion_interna_conflicto';continue;}
                    $a=$individuales->first(); $snapshot=json_decode((string)$a->horario_json,true);
                    if ($a->vigente_desde >= $hoy) {$bloqueados[$e]='asignacion_interna_fecha';continue;}
                    if ($a->id_politica_asistencia !== null) {$bloqueados[$e]='asignacion_interna_politica';continue;}
                    if ($destinoMovil) {$bloqueados[$e]='asignacion_movil';continue;}
                    if (!is_array($snapshot) || ($snapshot['timezone']??null)!==$h->timezone) {$bloqueados[$e]='zona_distinta';continue;}
                    // La transición comienza hoy; el intervalo anterior se conserva hasta ayer.
                    $migraciones[$e]=(array)$a;
                }
                $a=$db->table('checadas')->where('id_portal',$portal)->where('id_cliente',$cliente)->whereIn('id_empleado',$lote)->where('fecha','>=',$ayer)->distinct()->pluck('id_empleado');
                foreach($a as $e) if (!isset($bloqueados[(int)$e])) $bloqueados[(int)$e]='checadas_recientes';
                $revisar=array_values(array_intersect($lote,array_merge(array_keys($cambios),array_keys($migraciones))));
                if ($revisar) {
                    if ($soloMiPortal) {
                        $pendientes=$db->table('calendario_eventos')->where('id_portal',$portal)->where('id_cliente',$cliente)->whereIn('id_empleado',$revisar)->where('eliminado',0)->where('estado_aprobacion','pendiente')->distinct()->pluck('id_empleado');
                        foreach($pendientes as $e) if (!isset($bloqueados[(int)$e])) $bloqueados[(int)$e]='solicitud_pendiente';
                    }
                    $abiertos=$db->table('checadas as c')->where('c.id_portal',$portal)->where('c.id_cliente',$cliente)->whereIn('c.id_empleado',$revisar)
                        ->where(fn($q)=>$q->where('c.tipo','!=','out')->orWhere('c.clase','!=','work')->orWhereNull('c.tipo')->orWhereNull('c.clase'))
                        ->whereNotExists(function($q){$q->selectRaw('1')->from('checadas as n')->whereColumn('n.id_portal','c.id_portal')->whereColumn('n.id_cliente','c.id_cliente')->whereColumn('n.id_empleado','c.id_empleado')->where(fn($x)=>$x->whereColumn('n.check_time','>','c.check_time')->orWhere(fn($y)=>$y->whereColumn('n.check_time','c.check_time')->whereColumn('n.id','>','c.id')));})
                        ->distinct()->pluck('c.id_empleado');
                    foreach($abiertos as $e) if (!isset($bloqueados[(int)$e]) || $bloqueados[(int)$e]==='checadas_recientes') $bloqueados[(int)$e]='jornada_abierta';
                }
            }
            $elegibles=array_values(array_filter($ids,fn($e)=>!isset($bloqueados[$e])));
            ksort($bloqueados); ksort($previas);
            $cambios=array_intersect_key($cambios,array_fill_keys($elegibles,true));
            $migraciones=array_intersect_key($migraciones,array_fill_keys($elegibles,true)); ksort($internas); ksort($migraciones);
            $detalle=[];
            foreach(array_slice($bloqueados,0,100,true) as $e=>$motivo) {
                $persona=$personas->get($e);
                $detalle[]=['id'=>(int)$e,'numero'=>$persona->id_empleado,'nombre'=>trim(implode(' ',[$persona->nombre,$persona->paterno,$persona->materno])),'motivo'=>$motivo];
            }
            $resumen=['seleccionados'=>count($ids),'elegibles'=>count($elegibles),'altas'=>count($elegibles)-count($cambios)-count($migraciones),'reasignaciones'=>count($cambios)+count($migraciones),'migraciones_interna'=>count($migraciones),'destino_movil'=>$destinoMovil,'omitidos'=>count($bloqueados),'motivos'=>array_count_values($bloqueados),'detalle_revision'=>$detalle,'fecha_inicio'=>$hoy];
            $token=hash_hmac('sha256',json_encode([$admin->id,$soloMiPortal,$portal,$cliente,$id,$p->nombre,(int)$h->id,$h->timezone,$hoy,$v['alcance'],$v['filtro']??null,$v['q']??null,(bool)($v['migrar_interna']??false),$ids,$bloqueados,$previas,$internas,array_keys($migraciones),$destinoMovil],JSON_THROW_ON_ERROR),(string)config('app.key'));
            if (empty($v['token'])) return response()->json(['ok'=>true,'data'=>$resumen+['token'=>$token]]);
            if (!hash_equals($token,$v['token'])) return response()->json(['ok'=>false,'message'=>'La selección cambió. Revisa el impacto antes de confirmar.'],409);
            if (!$elegibles) return response()->json(['ok'=>true,'data'=>$resumen+['asignados'=>0]]);
            $stamp=now(); $nuevas=[]; $cerradas=[]; $internasCerradas=[];
            foreach($migraciones as $a) {
                $n=$db->table('asignaciones_horarios_interna')->where('id',$a['id'])->where('id_portal',$portal)->where('id_cliente',$cliente)->where('id_empleado',$a['id_empleado'])->update(['vigente_hasta'=>$ayer]);
                if ($n!==1) throw new \RuntimeException('La asignación anterior cambió.');
                $internasCerradas[]=['id'=>(int)$a['id'],'id_empleado'=>(int)$a['id_empleado'],'vigente_desde'=>$a['vigente_desde'],'vigente_hasta'=>$ayer];
            }
            foreach($cambios as $a) {
                // Los intervalos pasados siguen consultables. Si empezó hoy sin movimientos,
                // desactivar en lugar de generar un intervalo con fin anterior al inicio.
                $update=$a['fecha_inicio']===$hoy ? ['activa'=>0] : ['fecha_fin'=>$ayer];
                $db->table('checador_asignaciones')->where('id',$a['id'])->where('id_portal',$portal)->where('id_cliente',$cliente)->where('activa',1)->update($update+['updated_at'=>$stamp]);
                $cerradas[]=$update+$a;
            }
            foreach($elegibles as $e) $nuevas[]=['id_portal'=>$portal,'id_cliente'=>$cliente,'id_empleado'=>$e,'id_plantilla_checada'=>$id,'id_plantilla_horario'=>(int)$h->id,'fecha_inicio'=>$hoy,'fecha_fin'=>null,'prioridad'=>(int)($cambios[$e]['prioridad']??1),'activa'=>1,'created_at'=>$stamp,'updated_at'=>$stamp];
            foreach(array_chunk($nuevas,500) as $lote) $db->table('checador_asignaciones')->insert($lote);
            $rows=$db->table('checador_asignaciones')->where('id_portal',$portal)->where('id_cliente',$cliente)->where('id_plantilla_checada',$id)->whereIn('id_empleado',$elegibles)->where('activa',1)->where('fecha_inicio',$hoy)->whereNull('fecha_fin')->orderBy('id')->get(['id','id_empleado','id_plantilla_checada','id_plantilla_horario','fecha_inicio','fecha_fin','prioridad','activa'])->map(fn($r)=>(array)$r)->all();
            $this->auditoria->registrarObligatorio(['id_portal'=>$portal,'id_cliente'=>$cliente,'actor_tipo'=>'administrador','actor_id'=>(int)$admin->id,'actor_nombre'=>$this->administratorName($admin),'modulo'=>$soloMiPortal?'comunicacion360':'comunicacion','entidad_tipo'=>'plantilla_checada_asignaciones','entidad_id'=>$id,'accion'=>'asignar_politica_compartida','resultado'=>'exitoso','descripcion'=>'Asignaciones de política de asistencia actualizadas.','datos_anteriores'=>['asignaciones'=>array_values($cambios),'asignaciones_interna'=>array_values($migraciones)],'datos_nuevos'=>['asignaciones'=>$rows,'intervalos_cerrados'=>$cerradas,'intervalos_interna_cerrados'=>$internasCerradas]],$request);
            return response()->json(['ok'=>true,'data'=>$resumen+['asignados'=>count($nuevas)]]);
        });
    }

    public function index(Request $request, int $id)
    {
        $administrator = $this->administrator($request);

        $plantilla = DB::connection('portal_main')
            ->table('checador_checada_plantillas')
            ->select([
                'id',
                'id_portal',
                'id_cliente',
            ])
            ->where('id', $id)
            ->where(
                'id_portal',
                (int) $administrator->id_portal
            )
            ->first();

        if (! $plantilla) {
            return response()->json([
                'ok'      => false,
                'message' => 'La plantilla no fue encontrada.',
                'data'    => [],
            ], 404);
        }

        $this->clientScope->authorizeRequestedClients(
            $administrator,
            [(int) $plantilla->id_cliente]
        );

        $asignaciones = DB::connection('portal_main')
            ->table('checador_asignaciones')
            ->where(
                'id_portal',
                (int) $administrator->id_portal
            )
            ->where(
                'id_cliente',
                (int) $plantilla->id_cliente
            )
            ->where(
                'id_plantilla_checada',
                (int) $plantilla->id
            )
            ->where('activa', 1);
        $asignaciones=$this->noFinalizadas($asignaciones, DB::connection('portal_main'), (int)$administrator->id_portal, (int)$plantilla->id_cliente)->get();

        return response()->json([
            'ok'      => true,
            'message' => 'Asignaciones obtenidas correctamente.',
            'data'    => $asignaciones,
        ]);
    }

    /** Retirar el reemplazo global: una selección parcial no autoriza quitar empleados. */
    public function store(Request $request, int $id)
    {
        $this->politicaCompartida(DB::connection('portal_main'), $this->administrator($request), $id);
        return response()->json(['ok'=>false,'message'=>'Actualiza Comunicación 360 y utiliza la revisión de asignaciones antes de guardar.','code'=>'ASSIGNMENT_PREVIEW_REQUIRED'],409);
    }

    public function plantillaEmpleado(
        Request $request,
        int $idEmpleado
    ) {
        $administrator = $this->administrator($request);
        $idPortal      = (int) $administrator->id_portal;

        $empleado = DB::connection('portal_main')
            ->table('empleados')
            ->where('id', $idEmpleado)
            ->where('id_portal', $idPortal)
            ->where('status', 1)
            ->where('eliminado', 0)
            ->first([
                'id',
                'id_cliente',
            ]);

        if (! $empleado) {
            return response()->json([
                'ok'      => false,
                'message' => 'El colaborador no existe o no está activo.',
                'data'    => null,
            ], 404);
        }

        $this->clientScope->authorizeRequestedClients(
            $administrator,
            [(int) $empleado->id_cliente]
        );

        $asignacion = app(\App\Services\Checador\ChecadorHorarioResolverService::class)->asignacionVigenteAhora($idPortal, (int) $empleado->id_cliente, (int) $empleado->id);

        return response()->json([
            'ok'      => true,
            'message' =>
            'Plantilla del colaborador obtenida correctamente.',
            'data'    => [
                'id_empleado'          => (int) $empleado->id,
                'id_plantilla_checada' => $asignacion
                    ? (int) $asignacion->id_plantilla_checada
                    : null,
                'asignacion'           => $asignacion,
            ],
        ]);
    }

    public function guardarPlantillaEmpleado(
        Request $request,
        int $idEmpleado
    ) {
        $validator = Validator::make($request->all(), [
            'id_plantilla_checada' => [
                'required',
                'integer',
                'min:1',
            ],
            'fecha_inicio'         => [
                'required',
                'date_format:Y-m-d',
            ],
            'fecha_fin'            => [
                'nullable',
                'date_format:Y-m-d',
                'after_or_equal:fecha_inicio',
            ],
            'prioridad'            => [
                'nullable',
                'integer',
                'min:1',
            ],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'ok'      => false,
                'message' => 'Datos inválidos.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();

        $administrator = $this->administrator($request);
        $idPortal      = (int) $administrator->id_portal;

        $empleado = DB::connection('portal_main')
            ->table('empleados')
            ->where('id', $idEmpleado)
            ->where('id_portal', $idPortal)
            ->where('status', 1)
            ->where('eliminado', 0)
            ->first([
                'id',
                'id_cliente',
                'nombre',
                'paterno',
                'materno',
            ]);

        if (! $empleado) {
            return response()->json([
                'ok'      => false,
                'message' =>
                'El colaborador no existe o no está activo.',
            ], 404);
        }

        $idCliente = (int) $empleado->id_cliente;

        $this->clientScope->authorizeRequestedClients(
            $administrator,
            [$idCliente]
        );

        $plantilla = DB::connection('portal_main')
            ->table('checador_checada_plantillas')
            ->where(
                'id',
                (int) $data['id_plantilla_checada']
            )
            ->where('id_portal', $idPortal)
            ->where('id_cliente', $idCliente)
            ->where('activo', 1)
            ->first([
                'id',
                'nombre',
            ]);

        if (! $plantilla) {
            return response()->json([
                'ok'      => false,
                'message' =>
                'La plantilla no existe o no pertenece a la sucursal autorizada.',
                'errors'  => [
                    'id_plantilla_checada' => [
                        'La plantilla seleccionada no está autorizada.',
                    ],
                ],
            ], 422);
        }

        $horarios = DB::connection('portal_main')
            ->table(
                'checador_checada_plantilla_horarios as relacion'
            )
            ->join(
                'checador_horario_plantillas as horario',
                'horario.id',
                '=',
                'relacion.id_horario_plantilla'
            )
            ->where(
                'relacion.id_plantilla',
                (int) $plantilla->id
            )
            ->where('relacion.activo', 1)
            ->where('horario.id_portal', $idPortal)
            ->where('horario.id_cliente', $idCliente)
            ->where('horario.activo', 1)
            ->pluck('horario.id')
            ->map(fn($id) => (int) $id)
            ->filter(fn($id) => $id > 0)
            ->unique()
            ->values();

        if ($horarios->isEmpty()) {
            return response()->json([
                'ok'      => false,
                'message' =>
                'La plantilla seleccionada no tiene horarios activos asignados.',
                'code'    => 'TEMPLATE_WITHOUT_SCHEDULES',
            ], 422);
        }

        $fechaInicio = $data['fecha_inicio'];
        $fechaFin    = $data['fecha_fin'] ?? null;
        $prioridad   = (int) ($data['prioridad'] ?? 1);
        $conexion    = DB::connection('portal_main');

        $nuevasAsignaciones = $horarios
            ->map(fn($idHorario) => [
                'id_plantilla_checada' =>
                (int) $plantilla->id,
                'id_plantilla_horario' =>
                (int) $idHorario,
                'fecha_inicio'         => $fechaInicio,
                'fecha_fin'            => $fechaFin,
                'prioridad'            => $prioridad,
            ])
            ->values()
            ->all();

        $conexion->transaction(function () use (
            $conexion,
            $idPortal,
            $idCliente,
            $empleado,
            $nuevasAsignaciones,
            $request,
            $administrator,
            $plantilla
        ) {
            $this->bloquearClienteAsignaciones($conexion, $idPortal, $idCliente);
            if (!$conexion->table('empleados')->where('id',$empleado->id)->where('id_portal',$idPortal)->where('id_cliente',$idCliente)->where('status',1)->where('eliminado',0)->whereNotNull('password')->where('password','<>','')->lockForUpdate()->first(['id'])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['id_empleado'=>'El empleado no tiene acceso activo a MiPortal.']);
            }
            $activas = $conexion->table('checador_asignaciones')
                ->where('id_portal', $idPortal)
                ->where('id_cliente', $idCliente)
                ->where('id_empleado', (int) $empleado->id)
                ->where('activa', 1);
            $activas=$this->noFinalizadas($activas,$conexion,$idPortal,$idCliente);
            $asignacionesAnteriores = $this->snapshotAsignaciones($activas);
            if ($asignacionesAnteriores !== []) {
                $normalizar = static function(array $rows): array {
                    $result=array_map(static fn($a)=>[(int)$a['id_plantilla_checada'],(int)$a['id_plantilla_horario'],$a['fecha_inicio'],$a['fecha_fin'],(int)$a['prioridad']],$rows);
                    sort($result); return $result;
                };
                if ($normalizar($asignacionesAnteriores)===$normalizar($nuevasAsignaciones)) return;
                throw \Illuminate\Validation\ValidationException::withMessages(['id_plantilla_checada'=>'Para cambiar una política existente utiliza Asignar empleados en Políticas de asistencia. Se conservarán las vigencias anteriores.']);
            }
            if ($conexion->table('asignaciones_horarios_interna')->where('id_portal',$idPortal)->where('id_cliente',$idCliente)->whereIn('id_empleado',[0,(int)$empleado->id])->where(fn($q)=>$q->whereNull('vigente_hasta')->orWhere('vigente_hasta','>=',now('America/Mexico_City')->toDateString()))->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['id_plantilla_checada'=>'Existe una asignación anterior de Interna. Revisa su transición antes de asignar.']);
            }

            $createdAt = now();

            $rows = collect($nuevasAsignaciones)
                ->map(function ($asignacion) use (
                    $idPortal,
                    $idCliente,
                    $empleado,
                    $createdAt
                ) {
                    return array_merge($asignacion, [
                        'id_portal'   => $idPortal,
                        'id_cliente'  => $idCliente,
                        'id_empleado' =>
                        (int) $empleado->id,
                        'activa'      => 1,
                        'created_at'  => $createdAt,
                        'updated_at'  => $createdAt,
                    ]);
                })
                ->all();

            $conexion
                ->table('checador_asignaciones')
                ->insert($rows);

            $asignacionesNuevas = $this->snapshotAsignaciones($activas);

            $nombreEmpleado = trim(collect([
                $empleado->nombre,
                $empleado->paterno,
                $empleado->materno,
            ])->filter()->implode(' '));

            $this->auditoria->registrarObligatorio([
                'id_portal'        => $idPortal,
                'id_cliente'       => $idCliente,
                'actor_tipo'       => 'administrador',
                'actor_id'         => (int) $administrator->id,
                'actor_nombre'     =>
                $this->administratorName($administrator),
                'modulo'           => 'comunicacion360',
                'entidad_tipo'     =>
                'plantilla_checada_asignaciones',
                'entidad_id'       => (int) $plantilla->id,
                'accion'           => 'actualizar_asignaciones',
                'resultado'        => 'exitoso',
                'descripcion'      =>
                'Plantilla de checada asignada al colaborador.',
                'datos_anteriores' => [
                    'id_empleado'  => (int) $empleado->id,
                    'empleado'     => $nombreEmpleado,
                    'asignaciones' => $asignacionesAnteriores,
                ],
                'datos_nuevos'     => [
                    'id_empleado'  => (int) $empleado->id,
                    'empleado'     => $nombreEmpleado,
                    'plantilla'    => $plantilla->nombre,
                    'asignaciones' => $asignacionesNuevas,
                ],
            ], $request);
        });

        return response()->json([
            'ok'      => true,
            'message' =>
            'Plantilla asignada correctamente al colaborador.',
        ]);
    }

    public function aprobadoresDisponibles(Request $request)
    {
        $administrator = $this->administrator($request);

        $idPortal = (int) $administrator->id_portal;

        $clientIds = $this->clientScope
            ->permittedClientIds($administrator);

        if ($clientIds === []) {
            return response()->json([
                'ok'   => true,
                'data' => [],
            ]);
        }

        $data = DB::connection('portal_main')
            ->table('empleados as e')
            ->join('cliente as c', function ($join) {
                $join->on('c.id', '=', 'e.id_cliente')
                    ->on('c.id_portal', '=', 'e.id_portal');
            })
            ->select([
                'e.id',
                'e.id_portal',
                'e.id_cliente',
                'e.nombre',
                'e.paterno',
                'e.materno',
                'e.puesto',
                'e.departamento',
                'c.nombre as nombre_sucursal',
            ])
            ->where('e.id_portal', $idPortal)
            ->whereIn('e.id_cliente', $clientIds)
            ->where('e.status', 1)
            ->where('e.eliminado', 0)
            ->orderBy('c.nombre')
            ->orderBy('e.nombre')
            ->orderBy('e.paterno')
            ->get()
            ->map(function ($empleado) {
                return [
                    'id'              => (int) $empleado->id,
                    'id_cliente'      => (int) $empleado->id_cliente,
                    'nombre_sucursal' => $empleado->nombre_sucursal,
                    'nombre_completo' => trim(collect([
                        $empleado->nombre,
                        $empleado->paterno,
                        $empleado->materno,
                    ])->filter()->implode(' ')),
                    'puesto'          => $empleado->puesto,
                    'departamento'    => $empleado->departamento,
                ];
            })
            ->values();

        return response()->json([
            'ok'   => true,
            'data' => $data,
        ]);
    }
    public function tiposEventoDisponibles(Request $request)
    {
        $administrator = $this->administrator($request);
        $idPortal      = (int) $administrator->id_portal;

        $data = DB::connection('portal_main')
            ->table('eventos_option')
            ->where(function ($query) use ($idPortal) {
                $query->whereNull('id_portal')
                    ->orWhere('id_portal', $idPortal);
            })
            ->select([
                'id',
                'name',
                'color',
            ])

            ->orderByRaw('id_portal IS NULL DESC')
            ->orderBy('name')
            ->get()
            ->map(function ($evento) {
                return [
                    'id'    => (int) $evento->id,
                    'name'  => $evento->name,
                    'color' => $evento->color,
                ];
            })
            ->values();

        return response()->json($data);
    }

    private function noFinalizadas($query, $db, int $portal, int $cliente)
    {
        $instante=now('UTC');
        $grupos=$db->table('checador_horario_plantillas')->where('id_portal',$portal)->where('id_cliente',$cliente)->get(['id','timezone'])->groupBy('timezone');
        return $query->where(function($w) use($grupos,$instante) {
            $w->whereNull('fecha_fin');
            foreach($grupos as $zona=>$horarios) {
                try {$hoy=$instante->copy()->setTimezone($zona ?: config('app.timezone','UTC'))->toDateString();}
                catch (\Exception $e) {continue;}
                $w->orWhere(fn($q)=>$q->whereIn('id_plantilla_horario',$horarios->pluck('id')->all())->where('fecha_fin','>=',$hoy));
            }
        });
    }

    // Ambas escrituras usan el mismo bloqueo, incluso si no hay asignaciones previas.
    private function bloquearClienteAsignaciones($conexion, int $idPortal, int $idCliente): void
    {
        if (! $conexion->table('cliente')
            ->where('id', $idCliente)
            ->where('id_portal', $idPortal)
            ->lockForUpdate()->first(['id'])) {
            throw new AuthorizationException('Sucursal no disponible.');
        }
    }

    private function snapshotAsignaciones($query): array
    {
        return (clone $query)->orderBy('id')->lockForUpdate()->get([
            'id', 'id_empleado', 'id_plantilla_checada', 'id_plantilla_horario',
            'fecha_inicio', 'fecha_fin', 'prioridad', 'activa',
        ])->map(fn ($item) => [
            'id' => (int) $item->id,
            'id_empleado' => (int) $item->id_empleado,
            'id_plantilla_checada' => (int) $item->id_plantilla_checada,
            'id_plantilla_horario' => (int) $item->id_plantilla_horario,
            'fecha_inicio' => $item->fecha_inicio,
            'fecha_fin' => $item->fecha_fin,
            'prioridad' => (int) $item->prioridad,
            'activa' => (int) $item->activa,
        ])->all();
    }

    private function administratorName(
        AdministradorAuth $administrator
    ): string {
        return trim(collect([
            $administrator->nombre ?? null,
            $administrator->paterno ?? null,
            $administrator->materno ?? null,
        ])->filter()->implode(' '));
    }

    private function administrator(Request $request): AdministradorAuth
    {
        $administrator = $request->user();

        if (! $administrator instanceof AdministradorAuth) {
            throw new AuthorizationException(
                'Token administrativo no válido.'
            );
        }

        return $administrator;
    }
}

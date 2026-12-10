<?php
namespace App\Services\Asistencia;

use App\Models\Auth\AdministradorAuth;
use App\Services\Auth\AdminClientScopeService;
use App\Services\Auditoria\AuditoriaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Solo asignaciones administrativas: no escribe en checadas ni en asignaciones 360. */
final class AsignacionHorarioInternaService
{
    public const TABLE = 'asignaciones_horarios_interna';
    public function __construct(private AdminClientScopeService $scope, private AuditoriaService $audit) {}

    public static function fechaValida(string $fecha): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$fecha) || $fecha<'1900-01-01') return false;
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $fecha);
        return $d && $d->format('Y-m-d') === $fecha;
    }

    public static function intervalo(string $modo, string $hoy, ?string $desde, ?string $hasta): array
    {
        if ($modo === 'normal') {
            if ($desde !== null || $hasta !== null) self::error('vigente_desde','No envíes fechas en la asignación normal.');
            return [(new \DateTimeImmutable($hoy))->modify('+1 day')->format('Y-m-d'), null];
        }
        if (!$desde || !self::fechaValida($desde)) self::error('vigente_desde','Fecha inicial inválida.');
        if ($modo === 'programada' && $desde > $hoy && $hasta === null) return [$desde,null];
        if ($modo === 'historica' && $hasta && self::fechaValida($hasta) && $desde <= $hasta && $hasta < $hoy) return [$desde,$hasta];
        self::error('vigente_desde','La asignación programada debe ser futura; la histórica debe terminar antes de hoy.');
    }

    private static function error(string $key, string $message): never
    { throw ValidationException::withMessages([$key=>$message]); }

    private function cliente(AdministradorAuth $admin,int $cliente): void
    {
        $this->scope->authorizeRequestedClients($admin,[$cliente]);
        abort_unless(DB::connection('portal_main')->table('cliente')->where('id_portal',(int)$admin->id_portal)->where('id',$cliente)->exists(),403);
    }

    private static function base(string $conn,int $portal,int $cliente)
    { return DB::connection($conn)->table(self::TABLE)->where('id_portal',$portal)->where('id_cliente',$cliente); }

    private static function intersecta($q,string $desde,?string $hasta)
    {
        return $q->when($hasta !== null,fn($w)=>$w->where('vigente_desde','<=',$hasta))
            ->where(fn($w)=>$w->whereNull('vigente_hasta')->orWhere('vigente_hasta','>=',$desde));
    }

    /** La excepción individual gana; nunca usa el horario actual para un hueco histórico. */
    public static function resolver(string $conn,int $portal,int $cliente,int $empleado,string $fecha): ?array
    {
        if (!self::fechaValida($fecha) || $empleado<=0) return null;
        if (!DB::connection($conn)->table('empleados')->where('id_portal',$portal)->where('id_cliente',$cliente)->where('id',$empleado)->exists()) return null;
        $r = self::intersecta(self::base($conn,$portal,$cliente)->whereIn('id_empleado',[0,$empleado]),$fecha,$fecha)
            ->orderByDesc('id_empleado')->orderByDesc('vigente_desde')->first();
        if (!$r) return null;
        return ['id'=>(int)$r->id,'origen'=>(int)$r->id_empleado===0?'sucursal':'individual',
            'vigente_desde'=>$r->vigente_desde,'vigente_hasta'=>$r->vigente_hasta,'horario'=>json_decode($r->horario_json,true,512,JSON_THROW_ON_ERROR)];
    }

    /** Prefiltro por día para no ejecutar el evaluador legado sobre estas jornadas. */
    public static function cubiertos(string $conn,int $portal,int $cliente,array $ids,string $fecha): array
    {
        if (!$ids) return [];
        $q=self::intersecta(self::base($conn,$portal,$cliente)->whereIn('id_empleado',[0,...$ids]),$fecha,$fecha);
        $found=$q->distinct()->pluck('id_empleado')->map(fn($x)=>(int)$x)->all();
        return array_fill_keys(in_array(0,$found,true)?$ids:$found,true);
    }

    public static function bloqueaPeriodo(string $conn,int $portal,array $clientes,array $empleados,string $desde,string $hasta): bool
    {
        if (!$clientes || !$empleados) return false;
        $q=DB::connection($conn)->table(self::TABLE)->where('id_portal',$portal)->whereIn('id_cliente',$clientes)->whereIn('id_empleado',[0,...$empleados]);
        if (self::fechaValida($desde)&&self::fechaValida($hasta)&&$desde<=$hasta) self::intersecta($q,$desde,$hasta);
        return $q->exists();
    }

    public function consultar(AdministradorAuth $admin,int $cliente,string $fecha,int $pagina=1,string $q=''): array
    {
        $this->cliente($admin,$cliente);
        $db=DB::connection('portal_main');$portal=(int)$admin->id_portal;
        $rows=$db->table('empleados')->where('id_portal',$portal)->where('id_cliente',$cliente)->where('eliminado',0)
            ->when($q!=='',fn($w)=>$w->where(fn($z)=>$z->where('id_empleado','like','%'.addcslashes($q,'%_\\').'%')->orWhereRaw("CONCAT_WS(' ',nombre,paterno,materno) LIKE ?",['%'.addcslashes($q,'%_\\').'%'])))
            ->orderBy('nombre')->orderBy('id')->paginate(50,['id','id_empleado','nombre','paterno','materno'],'page',$pagina);
        // Una consulta de intervalos por página, no una por empleado.
        $ids=$rows->getCollection()->pluck('id')->map(fn($x)=>(int)$x)->all();
        $intervalos=self::intersecta(self::base('portal_main',$portal,$cliente)->whereIn('id_empleado',[0,...$ids]),$fecha,$fecha)->get()->keyBy('id_empleado');
        $resumen=static fn($r)=>$r?['id'=>(int)$r->id,'nombre'=>json_decode($r->horario_json,true,512,JSON_THROW_ON_ERROR)['nombre'],'desde'=>$r->vigente_desde,'hasta'=>$r->vigente_hasta]:null;
        $default=$intervalos->get(0);
        return ['predeterminado'=>$resumen($default),'empleados'=>$rows->getCollection()->map(fn($e)=>['id'=>(int)$e->id,'numero'=>$e->id_empleado,'nombre'=>trim(implode(' ',[$e->nombre,$e->paterno,$e->materno])),'individual'=>$intervalos->has($e->id),'horario'=>$resumen($intervalos->get($e->id)??$default)])->values()->all(),'pagina'=>$rows->currentPage(),'paginas'=>$rows->lastPage(),'total'=>$rows->total()];
    }

    /** Historial real de intervalos, incluidos los ya terminados; sin modificar datos. */
    public function historial(AdministradorAuth $admin,int $cliente,?string $desde,?string $hasta,int $pagina=1,string $q=''): array
    {
        $this->cliente($admin,$cliente);
        if (($desde !== null && !self::fechaValida($desde)) || ($hasta !== null && !self::fechaValida($hasta)) || ($desde !== null && $hasta !== null && $desde > $hasta)) self::error('desde','Intervalo de consulta inválido.');
        $db=DB::connection('portal_main');$portal=(int)$admin->id_portal;
        $rows=$db->table(self::TABLE.' as a')->leftJoin('empleados as e',function($join){
            $join->on('e.id','=','a.id_empleado')->on('e.id_portal','=','a.id_portal')->on('e.id_cliente','=','a.id_cliente');
        })->where('a.id_portal',$portal)->where('a.id_cliente',$cliente)
            ->when($desde!==null,fn($w)=>$w->where(fn($z)=>$z->whereNull('a.vigente_hasta')->orWhere('a.vigente_hasta','>=',$desde)))
            ->when($hasta!==null,fn($w)=>$w->where('a.vigente_desde','<=',$hasta))
            ->when($q!=='',fn($w)=>$w->where(fn($z)=>$z->where('e.id_empleado','like','%'.addcslashes($q,'%_\\').'%')->orWhereRaw("CONCAT_WS(' ',e.nombre,e.paterno,e.materno) LIKE ?",['%'.addcslashes($q,'%_\\').'%'])))
            ->orderByDesc('a.vigente_desde')->orderByDesc('a.id')->paginate(50,['a.id','a.id_empleado','a.id_horario','a.vigente_desde','a.vigente_hasta','a.horario_json','e.id_empleado as numero','e.nombre','e.paterno','e.materno'],'page',$pagina);
        return ['intervalos'=>$rows->getCollection()->map(function($r){
            $h=json_decode($r->horario_json,true,512,JSON_THROW_ON_ERROR);
            return ['id'=>(int)$r->id,'id_empleado'=>(int)$r->id_empleado,'numero'=>$r->numero,'empleado'=>trim(implode(' ',[$r->nombre,$r->paterno,$r->materno])),
                'desde'=>$r->vigente_desde,'hasta'=>$r->vigente_hasta,'horario'=>$h];
        })->values()->all(),'pagina'=>$rows->currentPage(),'paginas'=>$rows->lastPage(),'total'=>$rows->total()];
    }

    public function asignar(AdministradorAuth $admin,array $data,Request $request): array
    {
        $cliente=(int)$data['id_cliente'];$portal=(int)$admin->id_portal;$this->cliente($admin,$cliente);
        $db=DB::connection('portal_main');
        return $db->transaction(function()use($db,$admin,$data,$request,$cliente,$portal){
            abort_unless($db->table('cliente')->where('id_portal',$portal)->where('id',$cliente)->lockForUpdate()->first(),403);
            $h=$db->table('checador_horario_plantillas')->where('id_portal',$portal)->where('id_cliente',$cliente)->where('id',(int)$data['id_horario'])->where('activo',1)->lockForUpdate()->first();
            if (!$h) self::error('id_horario','Horario no disponible en esta sucursal.');
            [$desde,$hasta]=self::intervalo($data['modo'],now($h->timezone)->toDateString(),$data['vigente_desde']??null,$data['vigente_hasta']??null);
            $historica=$data['modo']==='historica';
            $ids=array_values(array_unique(array_map('intval',$data['empleados']??[])));sort($ids);
            if ($data['alcance']==='sucursal') { if ($ids) self::error('empleados','No envíes empleados para toda la sucursal.'); $ids=[0]; }
            elseif ($data['alcance']!=='empleados'||!$ids||count($ids)>500||min($ids)<=0) self::error('empleados','Selecciona empleados válidos.');
            if ($ids!==[0]) {
                $validos=$db->table('empleados')->where('id_portal',$portal)->where('id_cliente',$cliente)->where('eliminado',0)->whereIn('id',$ids)->lockForUpdate()->get(['id']);
                if ($validos->count()!==count($ids)) self::error('empleados','Uno o más empleados no pertenecen al alcance.');
            }
            $detalles=$db->table('checador_horario_detalles')->where('id_plantilla',$h->id)->orderBy('dia_semana')->orderBy('orden')->orderBy('id')->lockForUpdate()->get(['dia_semana','labora','hora_entrada','hora_salida','descanso_inicio','descanso_fin','orden'])->map(fn($d)=>(array)$d)->all();
            if (count(array_unique(array_column($detalles,'dia_semana')))!==7) self::error('id_horario','El horario debe contener los siete días.');
            $snapshot=['id_horario'=>(int)$h->id,'nombre'=>$h->nombre,'timezone'=>$h->timezone,'tolerancia_entrada_min'=>(int)$h->tolerancia_entrada_min,'tolerancia_salida_min'=>(int)$h->tolerancia_salida_min,'permite_descanso'=>(bool)$h->permite_descanso,'minutos_descanso_permitidos'=>(int)$h->minutos_descanso_permitidos,'detalles'=>$detalles];
            if ($historica) {
                if (empty($data['confirmar_historico'])) self::error('confirmar_historico','Confirma que el horario corresponde realmente al periodo.');
                // Los históricos solo cubren huecos del registro nuevo, incluso entre ámbitos.
                $conflicto=self::base('portal_main',$portal,$cliente);
                if ($ids!==[0]) $conflicto->whereIn('id_empleado',[0,...$ids]);
                if (self::intersecta($conflicto,$desde,$hasta)->exists()) self::error('vigente_desde','Ya existe una asignación en el intervalo histórico; revisa su alcance.');
                // Conservador: incluso una prenómina guardada sin timbrar impide modificar el contexto histórico.
                $periodos=$db->table('pre_nomina_empleados as n')->join('periodos_nomina as p','p.id','=','n.id_periodo_nomina')->where('p.id_portal',$portal)->where('p.fecha_inicio','<=',$hasta)->where('p.fecha_fin','>=',$desde);
                if ($ids===[0]) $periodos->where(fn($w)=>$w->where('p.id_cliente',$cliente)->orWhereNull('p.id_cliente'));
                else $periodos->whereIn('n.id_empleado',$ids);
                if ($periodos->exists()) self::error('vigente_desde','Existen prenóminas guardadas en el intervalo. No se modificará el contexto histórico.');
                $crol=$db->table('integration_payroll_dispatches as d')->join('periodos_nomina as p','p.id','=','d.local_period_id')->where('d.portal_id',$portal)->where('p.id_portal',$portal)->where('p.fecha_inicio','<=',$hasta)->where('p.fecha_fin','>=',$desde);
                if ($ids===[0]) $crol->where('d.client_id',$cliente); else $crol->whereIn('d.local_employee_id',$ids);
                if ($crol->exists()) self::error('vigente_desde','Existe un envío de nómina en el intervalo.');
            }
            $result=[];
            foreach($ids as $id){
                $base=self::base('portal_main',$portal,$cliente)->where('id_empleado',$id);
                $overlaps=self::intersecta(clone $base,$desde,$hasta)->lockForUpdate()->get();
                $prev=null;
                if ($overlaps->isNotEmpty()) {
                    if ($historica || $overlaps->count()!==1 || $overlaps[0]->vigente_hasta!==null || $overlaps[0]->vigente_desde >= $desde) self::error('vigente_desde','La asignación se solapa con otra existente. No se reemplazará.');
                    $prev=(array)$overlaps[0];
                    // Solo cerrar una asignación anterior abierta, nunca un intervalo histórico.
                    $db->table(self::TABLE)->where('id',$prev['id'])->update(['vigente_hasta'=>(new \DateTimeImmutable($desde))->modify('-1 day')->format('Y-m-d')]);
                }
                $row=['id_portal'=>$portal,'id_cliente'=>$cliente,'id_empleado'=>$id,'id_horario'=>(int)$h->id,'vigente_desde'=>$desde,'vigente_hasta'=>$hasta,'horario_json'=>json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),'created_at'=>now()];
                $key=$db->table(self::TABLE)->insertGetId($row);
                $this->audit->registrarObligatorio(['id_portal'=>$portal,'id_cliente'=>$cliente,'actor_tipo'=>'administrador','actor_id'=>(int)$admin->id,'modulo'=>'comunicacion','entidad_tipo'=>'asignacion_horario_interna','entidad_id'=>$key,'accion'=>'asignar_horario','datos_anteriores'=>$prev,'datos_nuevos'=>$row+['modo'=>$data['modo']]],$request);
                $result[]=$key;
            }
            return ['ids'=>$result,'vigente_desde'=>$desde,'vigente_hasta'=>$hasta,'evaluacion_pendiente'=>true];
        });
    }
}

<?php

namespace App\Http\Controllers\Comunicacion;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use App\Services\Auth\AdminClientScopeService;
use App\Services\Auditoria\AuditoriaService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Configuración laboral compartida; no modifica métodos ni flujos de MiPortal. */
final class ReglasCompartidasController extends Controller
{
    public function __construct(private AdminClientScopeService $scope, private AuditoriaService $audit) {}

    private function contexto(Request $request, int $id): array
    {
        $admin = $request->user();
        if (!$admin instanceof AdministradorAuth) throw new AuthorizationException('Token administrativo no válido.');
        $data = $request->validate(['id_cliente'=>'required|integer|min:1']);
        $portal = (int)$admin->id_portal;
        $cliente = (int)$data['id_cliente'];
        if (!in_array($cliente, array_map('intval', $this->scope->authorizeRequestedClients($admin, [$cliente])), true)) {
            throw new AuthorizationException('Sucursal no autorizada.');
        }
        $db = DB::connection('portal_main');
        $query = $db->table('checador_checada_plantillas')->where('id_portal',$portal)->where('id_cliente',$cliente)->where('id',$id);
        return [$admin,$portal,$cliente,$db,$query];
    }

    private function token(object $p): string
    {
        return hash('sha256', json_encode([(int)$p->id,(int)$p->activo,$p->id_politica_checadas,$p->codigo_politica_horas_extras], JSON_THROW_ON_ERROR));
    }

    private function ventanas($db, int $portal, int $cliente)
    {
        return $db->table('checador_politicas_checadas')->where('id_portal',$portal)->where('id_cliente',$cliente);
    }

    /** Sólo se interpreta el contrato explícito de este bloque. No transformar JSON legacy. */
    public static function configuracion(mixed $raw): ?array
    {
        return \App\Services\Checador\ReglasLaboralesService::configuracion($raw);
    }

    private function extras($db, int $portal, int $cliente)
    {
        $q = $db->table('politicas_horas_extras')->where('id_portal',$portal)->where('id_cliente',$cliente);
        $latest = (clone $q)->where('vigente_desde','<=',now('America/Mexico_City')->toDateString())->selectRaw('codigo, MAX(vigente_desde) as fecha')->groupBy('codigo');
        return $q->joinSub($latest,'v',function($j){$j->on('politicas_horas_extras.codigo','=','v.codigo')->on('politicas_horas_extras.vigente_desde','=','v.fecha');})->select('politicas_horas_extras.*');
    }

    private static function extraCompatible(object $p): bool
    {
        return in_array($p->modo,['manual','no_permitir'],true) && (int)$p->requiere_autorizacion===1;
    }

    public function show(Request $request, int $id)
    {
        [$admin,$portal,$cliente,$db,$q]=$this->contexto($request,$id);
        $p=$q->first(); abort_unless($p,404);
        $ventanas=$this->ventanas($db,$portal,$cliente)->orderBy('nombre')->get()->map(fn($r)=>[
            'id'=>(int)$r->id,'nombre'=>$r->nombre,'activo'=>(bool)$r->activo,'configuracion'=>self::configuracion($r->configuracion),
            'compatible'=>self::configuracion($r->configuracion)!==null && (bool)$r->activo,
        ])->values();
        $extras=$this->extras($db,$portal,$cliente)->orderBy('nombre')->get()->map(fn($r)=>[
            'codigo'=>$r->codigo,'nombre'=>$r->nombre,'modo'=>$r->modo,'compatible'=>self::extraCompatible($r),
            'max_minutos_dia'=>$r->max_minutos_dia,'max_minutos_semana'=>$r->max_minutos_semana,'max_minutos_mes'=>$r->max_minutos_mes,'max_dias_semana'=>$r->max_dias_semana,
        ])->values();
        return response()->json(['ok'=>true,'data'=>['id'=>(int)$p->id,'id_politica_checadas'=>$p->id_politica_checadas===null?null:(int)$p->id_politica_checadas,'codigo_politica_horas_extras'=>$p->codigo_politica_horas_extras,'token'=>$this->token($p),'ventanas'=>$ventanas,'horas_extras'=>$extras]]);
    }

    public function update(Request $request, int $id)
    {
        [$admin,$portal,$cliente,$db,$q]=$this->contexto($request,$id);
        $v=$request->validate([
            'token'=>'required|string|regex:/^[a-f0-9]{64}$/D',
            'id_politica_checadas'=>'present|nullable|integer|min:1',
            'codigo_politica_horas_extras'=>'present|nullable|uuid',
            'nueva_ventana'=>'sometimes|required|array:nombre,control_ventana_checadas,ventana_entrada_antes_min,ventana_salida_despues_min',
            'nueva_ventana.nombre'=>'required_with:nueva_ventana|string|max:150',
            'nueva_ventana.control_ventana_checadas'=>'required_with:nueva_ventana|boolean',
            'nueva_ventana.ventana_entrada_antes_min'=>'required_with:nueva_ventana|integer|between:0,1440',
            'nueva_ventana.ventana_salida_despues_min'=>'required_with:nueva_ventana|integer|between:0,1440',
        ]);
        if (array_diff(array_keys($request->all()),['id_cliente','token','id_politica_checadas','codigo_politica_horas_extras','nueva_ventana'])) throw ValidationException::withMessages(['reglas'=>'Campos fuera del contrato laboral.']);
        if (isset($v['nueva_ventana']) && $v['id_politica_checadas']!==null) throw ValidationException::withMessages(['nueva_ventana'=>'Selecciona una configuración existente o crea una nueva.']);
        return $db->transaction(function()use($admin,$portal,$cliente,$db,$q,$v,$request,$id){
            if (!$db->table('cliente')->where('id_portal',$portal)->where('id',$cliente)->lockForUpdate()->first(['id'])) throw new AuthorizationException('Sucursal no disponible.');
            $p=$q->lockForUpdate()->first();abort_unless($p,404);
            if (!hash_equals($this->token($p),$v['token'])) return response()->json(['ok'=>false,'message'=>'Las reglas cambiaron. Actualiza antes de guardar.'],409);
            $window=$v['id_politica_checadas'];$code=$v['codigo_politica_horas_extras'];
            if ($code!==null && $code!==$p->codigo_politica_horas_extras) {
                $extra=$this->extras($db,$portal,$cliente)->where('politicas_horas_extras.codigo',$code)->first();
                if (!$extra || !self::extraCompatible($extra)) throw ValidationException::withMessages(['codigo_politica_horas_extras'=>'Selecciona una política vigente y compatible de esta sucursal.']);
            }
            if (isset($v['nueva_ventana'])) {
                $n=$v['nueva_ventana'];$name=trim($n['nombre']);
                if ($name==='' || $this->ventanas($db,$portal,$cliente)->where('nombre',$name)->exists()) throw ValidationException::withMessages(['nueva_ventana.nombre'=>'Indica un nombre nuevo y único.']);
                $config=['control_ventana_checadas'=>(bool)$n['control_ventana_checadas'],'ventana_entrada_antes_min'=>(int)$n['ventana_entrada_antes_min'],'ventana_salida_despues_min'=>(int)$n['ventana_salida_despues_min']];
                $row=['id_portal'=>$portal,'id_cliente'=>$cliente,'nombre'=>$name,'configuracion'=>json_encode($config,JSON_THROW_ON_ERROR),'version'=>1,'activo'=>1,'created_at'=>now(),'updated_at'=>now()];
                $window=$db->table('checador_politicas_checadas')->insertGetId($row);
                $this->auditar($request,$admin,$portal,$cliente,'politica_checadas',(int)$window,'crear',null,['id'=>$window]+$row);
            } elseif ($window!==null && (int)$window!==(int)$p->id_politica_checadas) {
                $r=$this->ventanas($db,$portal,$cliente)->where('id',$window)->where('activo',1)->lockForUpdate()->first();
                if (!$r || self::configuracion($r->configuracion)===null) throw ValidationException::withMessages(['id_politica_checadas'=>'Configuración de checadas no disponible o incompatible.']);
            }
            $before=['id_politica_checadas'=>$p->id_politica_checadas===null?null:(int)$p->id_politica_checadas,'codigo_politica_horas_extras'=>$p->codigo_politica_horas_extras];
            $after=['id_politica_checadas'=>$window===null?null:(int)$window,'codigo_politica_horas_extras'=>$code];
            if ($before!==$after) {
                $q->update($after+['updated_at'=>now()]);
                $this->auditar($request,$admin,$portal,$cliente,'plantilla_checada',$id,'vincular_reglas_laborales',$before,$after);
            }
            return response()->json(['ok'=>true,'data'=>$after]);
        });
    }

    private function auditar(Request $r, AdministradorAuth $a,int $portal,int $cliente,string $entity,int $id,string $action,?array $before,array $after):void
    {
        $this->audit->registrarObligatorio(['id_portal'=>$portal,'id_cliente'=>$cliente,'actor_tipo'=>'administrador','actor_id'=>(int)$a->id,'actor_nombre'=>trim(implode(' ',[$a->nombre??'',$a->paterno??'',$a->materno??''])),'modulo'=>'asistencia','entidad_tipo'=>$entity,'entidad_id'=>$id,'accion'=>$action,'resultado'=>'exitoso','descripcion'=>'Configuración laboral compartida.','datos_anteriores'=>$before,'datos_nuevos'=>$after],$r);
    }
}

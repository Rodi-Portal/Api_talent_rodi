<?php
namespace App\Services\Empleados\Configuracion;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Asignaciones versionadas. No modifica checadas ni calcula remuneraciones. */
class AsignacionesHorasExtrasService
{
    public function __construct(private ContextoConfiguracionService $context) {}

    private function rows(array $ctx)
    {
        return DB::connection('portal_main')->table('asignaciones_horas_extras')
            ->where('id_portal', $ctx['portal'])->where('id_cliente', $ctx['client']);
    }

    private function employees(array $ctx)
    {
        return DB::connection('portal_main')->table('empleados')
            ->where('id_portal', $ctx['portal'])->where('id_cliente', $ctx['client']);
    }

    private function politicaEnFecha(array $ctx, string $code, string $day, bool $bloquear = false)
    {
        $query = DB::connection('portal_main')->table('politicas_horas_extras')
            ->where('id_portal', $ctx['portal'])->where('id_cliente', $ctx['client'])
            ->where('codigo', $code)->where('vigente_desde', '<=', $day)
            ->orderByDesc('vigente_desde');
        return ($bloquear ? $query->sharedLock() : $query)->first();
    }

    private function compatible($policy): bool
    {
        return $policy !== null && in_array($policy->modo, ['manual', 'no_permitir'], true)
            && (int) $policy->requiere_autorizacion === 1;
    }

    public function asignar(Request $request): array
    {
        $ctx = $this->context->resolve($request);
        $data = $request->validate([
            'alcance' => 'required|in:sucursal,empleados',
            'empleados' => 'required_if:alcance,empleados|array|max:500',
            'empleados.*' => 'required|integer|min:1|distinct',
            'codigo_politica' => 'present|nullable|uuid',
            'vigente_desde' => 'required|date_format:Y-m-d',
        ]);
        $day = $data['vigente_desde'];
        if ($day < Carbon::now('America/Mexico_City')->addDay()->toDateString()) {
            throw ValidationException::withMessages(['vigente_desde' => 'La asignacion debe comenzar desde manana.']);
        }
        $ids = array_map('intval', $data['empleados'] ?? []);
        if (($data['alcance'] === 'sucursal' && $ids) || ($data['alcance'] === 'empleados' && !$ids)) {
            throw ValidationException::withMessages(['empleados' => 'Seleccion incompatible con el alcance.']);
        }
        if ($data['alcance'] === 'sucursal') $ids = [0];
        sort($ids, SORT_NUMERIC);
        $code = $data['codigo_politica'];
        $db = DB::connection('portal_main');
        return $db->transaction(function () use ($db, $ctx, $request, $ids, $day, $code) {
            $this->context->lockClient($ctx);
            if ($ids !== [0]) {
                $valid = $this->employees($ctx)->whereIn('id', $ids)->where('status', 1)->where('eliminado', 0)
                    ->orderBy('id')->lockForUpdate()->pluck('id')->map(fn($id) => (int)$id)->all();
                if ($valid !== $ids) throw ValidationException::withMessages(['empleados' => 'Hay empleados no disponibles en esta sucursal.']);
            }
            if ($code !== null && !$this->compatible($this->politicaEnFecha($ctx, $code, $day))) {
                throw ValidationException::withMessages(['codigo_politica' => 'Politica no disponible o incompatible con la autorizacion obligatoria para esa fecha y sucursal.']);
            }
            $new = $unchanged = 0;
            foreach ($ids as $id) {
                $prev = $this->rows($ctx)->where('id_empleado', $id)->orderByDesc('vigente_desde')->lockForUpdate()->first();
                if ($prev && $prev->vigente_desde > $day) {
                    throw ValidationException::withMessages(['vigente_desde' => 'Existe una asignacion posterior.']);
                }
                if ($prev && $prev->vigente_desde === $day && $prev->codigo_politica !== $code) {
                    throw ValidationException::withMessages(['vigente_desde' => 'Ya existe otra asignacion para esa fecha.']);
                }
                if (($prev->codigo_politica ?? null) === $code) { ++$unchanged; continue; }
                $row = ['id_portal'=>$ctx['portal'], 'id_cliente'=>$ctx['client'], 'id_empleado'=>$id,
                    'codigo_politica'=>$code, 'vigente_desde'=>$day, 'created_at'=>$this->context->now()];
                $pk = $db->table('asignaciones_horas_extras')->insertGetId($row);
                $this->context->audit($request, $ctx, 'empleados', 'asignaciones_horas_extras', (int)$pk,
                    'asignar', $prev ? (array)$prev : null, ['id'=>$pk]+$row, true);
                ++$new;
            }
            return ['asignadas'=>$new, 'sin_cambios'=>$unchanged];
        });
    }

    /** Paginated preview for administration; never used by mobile capture. */
    public function listado(Request $request): array
    {
        $ctx = $this->context->resolve($request);
        $data = $request->validate([
            'fecha'=>'required|date_format:Y-m-d', 'buscar'=>'nullable|string|max:120',
            'pagina'=>'sometimes|integer|min:1|max:100000',
        ]);
        $day = $data['fecha'];
        $query = $this->employees($ctx)->where('status', 1)->where('eliminado', 0);
        $term = trim($data['buscar'] ?? '');
        if ($term !== '') {
            // Bound values and literal substring search (no wildcard injection).
            $query->where(function ($q) use ($term) {
                $q->whereRaw("LOCATE(?, CONCAT_WS(' ', nombre, paterno, materno)) > 0", [$term])
                    ->orWhereRaw('LOCATE(?, CAST(id_empleado AS CHAR)) > 0', [$term]);
            });
        }
        $page = $query->orderBy('id')->paginate(50, ['id','id_empleado','nombre','paterno','materno'], 'pagina', (int)($data['pagina'] ?? 1));
        $ids = $page->getCollection()->pluck('id')->map(fn($id)=>(int)$id)->all();
        $ids[] = 0;
        // Two bounded set queries, no per-employee resolution queries.
        $latestDates = $this->rows($ctx)->whereIn('id_empleado',$ids)
            ->selectRaw('id_empleado, MAX(vigente_desde) AS fecha')->groupBy('id_empleado')->pluck('fecha','id_empleado');
        $effectiveDates = $this->rows($ctx)->whereIn('id_empleado',$ids)->where('vigente_desde','<=',$day)
            ->selectRaw('id_empleado, MAX(vigente_desde) AS fecha')->groupBy('id_empleado');
        $effective = $this->rows($ctx)->joinSub($effectiveDates,'ef',function($join){
            $join->on('asignaciones_horas_extras.id_empleado','=','ef.id_empleado')
                ->on('asignaciones_horas_extras.vigente_desde','=','ef.fecha');
        })->select('asignaciones_horas_extras.*')->get()->keyBy('id_empleado');
        $policies = DB::connection('portal_main')->table('politicas_horas_extras')
            ->where('id_portal',$ctx['portal'])->where('id_cliente',$ctx['client']);
        $versions = (clone $policies)->where('vigente_desde','<=',$day)
            ->selectRaw('codigo, MAX(vigente_desde) AS fecha')->groupBy('codigo');
        $byCode = $policies->joinSub($versions,'pv',function($join){
            $join->on('politicas_horas_extras.codigo','=','pv.codigo')
                ->on('politicas_horas_extras.vigente_desde','=','pv.fecha');
        })->select('politicas_horas_extras.*')->get()->keyBy('codigo');
        $default = $effective->get(0);
        $resolve = function(int $id) use ($effective,$latestDates,$default,$byCode) {
            $individual = $id ? $effective->get($id) : null;
            $chosen = ($individual->codigo_politica ?? null) !== null ? $individual : $default;
            $code = $chosen->codigo_politica ?? null;
            $policy = $code !== null ? $byCode->get($code) : null;
            $conflict = $code !== null && !$this->compatible($policy);
            return ['politica'=>$conflict ? null : $policy,
                'origen'=>$conflict ? 'conflicto' : ($policy ? ((int)$chosen->id_empleado === 0 ? 'sucursal' : 'individual') : 'sin_configurar'),
                'ultima_fecha'=>$latestDates->get($id), 'vigente_desde'=>$chosen->vigente_desde ?? null];
        };
        return ['fecha'=>$day, 'sucursal'=>$resolve(0),
            'politicas'=>$byCode->filter(fn($p)=>$this->compatible($p))->sortBy('nombre')->values()->all(),
            'empleados'=>$page->getCollection()->map(fn($e)=>[
                'id'=>(int)$e->id, 'numero'=>$e->id_empleado,
                'nombre'=>trim(implode(' ',array_filter([$e->nombre,$e->paterno,$e->materno]))),
            ]+$resolve((int)$e->id))->values()->all(),
            'pagina'=>$page->currentPage(),'paginas'=>$page->lastPage(),'total'=>$page->total()];
    }

    public function vigente(Request $request): array
    {
        $ctx = $this->context->resolve($request);
        $data = $request->validate(['fecha'=>'required|date_format:Y-m-d','id_empleado'=>'sometimes|integer|min:1']);
        $id = (int)($data['id_empleado'] ?? 0);
        if ($id && !$this->employees($ctx)->where('id', $id)->exists()) {
            throw ValidationException::withMessages(['id_empleado'=>'Empleado no disponible en esta sucursal.']);
        }
        return $this->resolverEnFecha($ctx['portal'], $ctx['client'], $id, $data['fecha']);
    }

    /** Asistencia consolidada: no heredar una asignación independiente si existe política laboral. */
    public function resolverDesdeAsistencia(int $portal, int $client, int $id, string $day, bool $bloquear = false): array
    {
        $db = DB::connection('portal_main');
        $q = $db->table('checador_asignaciones')->where('id_portal',$portal)->where('id_cliente',$client)
            ->where('id_empleado',$id)->where('activa',1)->where('fecha_inicio','<=',$day)
            ->where(fn($q)=>$q->whereNull('fecha_fin')->orWhere('fecha_fin','>=',$day))
            ->orderByDesc('prioridad')->orderByDesc('id');
        $rows = ($bloquear ? $q->sharedLock() : $q)->limit(2)->get();
        if ($rows->isEmpty()) return $this->resolverEnFecha($portal,$client,$id,$day,$bloquear);
        $a = $rows->first();
        $base = ['individual'=>$a,'sucursal'=>null,'politica'=>null,'origen'=>'politica_asistencia','conflicto'=>false];
        // No elegir por ID entre dos políticas/horarios de igual prioridad.
        if ($rows->count()>1 && (int)$rows[1]->prioridad===(int)$a->prioridad) return array_replace($base,['conflicto'=>true]);
        $p = $db->table('checador_checada_plantillas')->where('id',$a->id_plantilla_checada)
            ->where('id_portal',$portal)->where('id_cliente',$client)->where('activo',1);
        $plantilla = ($bloquear ? $p->sharedLock() : $p)->first(['codigo_politica_horas_extras']);
        if (!$plantilla) return array_replace($base,['conflicto'=>true]);
        if ($plantilla->codigo_politica_horas_extras===null) return $base;
        $policy=$this->politicaEnFecha(['portal'=>$portal,'client'=>$client],$plantilla->codigo_politica_horas_extras,$day,$bloquear);
        if (!$this->compatible($policy)) return array_replace($base,['conflicto'=>true]);
        return array_replace($base,['politica'=>$policy]);
    }

    /** Uso interno: el llamador debe haber validado el alcance del empleado.
     *  Con bloqueo, debe ejecutarse dentro de una transaccion portal_main.
     */
    public function resolverEnFecha(int $portal, int $client, int $id, string $day, bool $bloquear = false): array
    {
        $ctx = ['portal' => $portal, 'client' => $client];
        $assignment = function (int $employeeId) use ($ctx, $day, $bloquear) {
            $query = $this->rows($ctx)->where('id_empleado', $employeeId)
                ->where('vigente_desde', '<=', $day)->orderByDesc('vigente_desde');
            return ($bloquear ? $query->sharedLock() : $query)->first();
        };
        $default = $assignment(0);
        $employee = $id ? $assignment($id) : null;
        $selected = ($employee->codigo_politica ?? null) !== null ? $employee : $default;
        $code = $selected->codigo_politica ?? null;
        $policy = $code !== null ? $this->politicaEnFecha($ctx, $code, $day, $bloquear) : null;
        $conflict = $code !== null && !$this->compatible($policy);
        // No heredar silenciosamente otra politica ni exponer una regla automatica como aplicable.
        if ($conflict) $policy = null;
        return ['individual'=>$employee,'sucursal'=>$default,'politica'=>$policy,
            'origen'=>$conflict ? 'conflicto' : ($policy ? ((int)$selected->id_empleado === 0 ? 'sucursal' : 'individual') : 'sin_configurar'),
            'conflicto'=>$conflict];
    }
}

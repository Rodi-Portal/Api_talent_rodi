<?php
namespace App\Services\Empleados\Configuracion;

use App\Models\VacacionesPolitica;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SincronizacionVacacionesService
{
    public function __construct(private ContextoConfiguracionService $context, private CalculoVacacionesService $calculo) {}

    private function db() { return DB::connection('portal_main'); }
    private function policy(array $ctx, bool $lock = false): ?VacacionesPolitica
    {
        $q = VacacionesPolitica::query()->where('id_portal', $ctx['portal'])->where('id_cliente', $ctx['client']);
        return ($lock ? $q->lockForUpdate() : $q)->first();
    }
    private function enabled(?VacacionesPolitica $p): bool
    {
        return $p && $p->pais === 'MX' && $p->auto_renewal_enabled && $p->getRawOriginal('auto_renewal_activated_at') !== null;
    }
    private function employees(array $ctx)
    {
        return $this->db()->table('empleados')->where('id_portal', $ctx['portal'])->where('id_cliente', $ctx['client'])
            ->where('status', 1)->where(function ($q) { $q->where('eliminado', 0)->orWhereNull('eliminado'); });
    }
    private function columns(): array
    {
        return ['id','id_empleado','vacaciones_disponibles','last_vacation_update','last_vacation_update_at','vacation_sync_completed_at'];
    }
    private function row(object $e, $laborRows, VacacionesPolitica $p, string $today, $histories): array
    {
        $count = $laborRows->count();
        $l = $count === 1 ? $laborRows->first() : null;
        // Compatibilidad legacy: priorizar ingreso sobre creacion.
        $legacyHire = $e->fecha_ingreso === null;
        $hire = $legacyHire
            ? substr((string) ($e->creacion ?? ''), 0, 10)
            : (string) $e->fecha_ingreso;
        $hireSource = $hire === ''
            ? null
            : ($legacyHire ? 'creacion' : 'fecha_ingreso');
        $calc = $this->calculo->calcular($hire, $today, (int) $p->dias_adicionales);
        $balance = $l && $l->vacaciones_disponibles !== null ? (int) $l->vacaciones_disponibles : null;
        $last = $l && $l->last_vacation_update !== null ? (int) $l->last_vacation_update : null;
        $target = $calc['periodo'] ?? null;
        $hasHistory = $histories->contains(fn($h) => $h->periodo !== null && (int)$h->periodo === $target);
        $completed = $l?->vacation_sync_completed_at !== null;
        $block = match (true) {
            $count === 0 => 'missing_labor', $count > 1 => 'duplicate_labor',
            !$calc => 'invalid_hire',
            $completed => 'completed',
            $last !== null && ($target === null || $last > $target) => 'invalid_period',
            $hasHistory || $histories->contains(fn($h) => in_array($h->tipo_movimiento, ['sincronizacion','reconocimiento'], true)) => 'existing_history',
            default => null,
        };
        $grant = $calc['dias_referencia'] ?? null;
        // Reference for a pending anniversary, never an accumulation of earlier balances.
        // Do not suggest another grant when the period is already recognized or not yet due.
        $suggested = $block === null && $target !== null && ($last === null || $last < $target) ? $grant : null;
        if ($suggested !== null && ($suggested > 2147483647 || $suggested < 0)) $suggested = null;
        $snapshot = hash('sha256', json_encode(['sync60-confirmed-hire', $e->id, $e->id_portal, $e->id_cliente, $hire, $hireSource, $today, $p->id, $p->version, $count, $l, $block], JSON_THROW_ON_ERROR));
        return ['id_empleado' => (int)$e->id, 'id_laboral' => $l ? (int)$l->id : null,
            'nombre' => trim(implode(' ', array_filter([$e->nombre,$e->paterno,$e->materno]))), 'fecha_ingreso' => $hire ?: null, 'origen_fecha_ingreso' => $hireSource,
            'antiguedad' => $calc['antiguedad'] ?? null, 'periodo' => $target, 'aniversario' => $calc['aniversario'] ?? null,
            'dias_base' => $calc['dias_base'] ?? null, 'dias_adicionales' => $calc['dias_adicionales'] ?? null,
            'dias_referencia' => $grant, 'saldo_actual' => $balance, 'saldo_sugerido' => $suggested,
            'ultimo_periodo' => $last, 'ultima_renovacion' => $l?->last_vacation_update_at,
            'sincronizado_en' => $l?->vacation_sync_completed_at, 'bloqueo' => $block, 'snapshot' => $snapshot];
    }
    public function index(array $ctx): array
    {
        $p = $this->policy($ctx);
        $today = substr($this->context->now(), 0, 10);
        if (!$this->enabled($p)) return ['habilitada'=>false,'fecha_corte'=>$today,'version'=> $p?->version ?? 0,'rows'=>[]];
        $employees = $this->employees($ctx)->orderBy('nombre')->orderBy('id')->get();
        $labor = collect(); $history = collect();
        foreach ($employees->pluck('id')->chunk(500) as $ids) {
            $labor = $labor->concat($this->db()->table('laborales_empleado')->whereIn('id_empleado',$ids)->orderBy('id')->get($this->columns()));
            $history = $history->concat($this->db()->table('vacaciones_historial')->where('id_portal',$ctx['portal'])->whereIn('id_empleado',$ids)->get(['id_empleado','periodo','tipo_movimiento']));
        }
        $labor = $labor->groupBy('id_empleado'); $history = $history->groupBy('id_empleado');
        return ['habilitada'=>true,'fecha_corte'=>$today,'version'=>$p->version,'rows'=>$employees->map(fn($e) => $this->row($e, $labor->get($e->id,collect()),$p,$today,$history->get($e->id,collect())))->values()->all()];
    }
    public function approve(Request $request, array $ctx, array $data): array
    {
        return $this->db()->transaction(function () use ($request,$ctx,$data) {
            $this->context->lockClient($ctx);
            $p = $this->policy($ctx,true);
            abort_unless($this->enabled($p) && (int)$p->version === (int)$data['version'],409,'La política cambió o no está activa.');
            $now = $this->context->now(); $today = substr($now,0,10);
            $items = collect($data['items'])->sortBy('id_empleado');
            $approved = [];
            foreach ($items as $item) {
                $eid = (int)$item['id_empleado'];
                $e = $this->employees($ctx)->where('id',$eid)->lockForUpdate()->first();
                abort_unless($e,409,'El colaborador ya no está activo en esta sucursal.');
                $labor = $this->db()->table('laborales_empleado')->where('id_empleado',$eid)->orderBy('id')->lockForUpdate()->get($this->columns());
                $histories = $this->db()->table('vacaciones_historial')->where('id_portal',$ctx['portal'])->where('id_empleado',$eid)->lockForUpdate()->get(['periodo','tipo_movimiento']);
                $r = $this->row($e,$labor,$p,$today,$histories);
                abort_unless($r['bloqueo'] === null && hash_equals($r['snapshot'],$item['snapshot']),409,'El colaborador '.$eid.' cambió o está bloqueado. Recarga la lista.');
                if (
                    $r['origen_fecha_ingreso'] === 'creacion'
                    && !in_array($item['fecha_legacy_guardar_confirmada'] ?? false, [true, 1, '1'], true)
                ) {
                    throw ValidationException::withMessages([
                        'items' => 'Confirma el uso de la fecha de creacion del colaborador '.$eid.' como fecha real de ingreso para guardarla en el expediente.',
                    ]);
                }

                $before = $r['saldo_actual']; $adjust = $item['decision'] === 'adjust';
                $reason = trim((string)($item['motivo'] ?? ''));
                if ($adjust && ($reason === '' || !isset($item['saldo_final']))) throw ValidationException::withMessages(['items'=>'El ajuste requiere saldo final entero y motivo.']);
                if (!$adjust && $before === null) throw ValidationException::withMessages(['items'=>'No se puede reconocer un saldo desconocido. Autoriza explícitamente el saldo final.']);
                $final = $adjust ? (int)$item['saldo_final'] : $before;
                $net = $before !== null ? $final - $before : null;
                if ($net !== null && ($net < -2147483648 || $net > 2147483647)) throw ValidationException::withMessages(['items'=>'Movimiento fuera de rango.']);
                $knownDate = $item['fecha_renovacion'] ?? null;
                if ($knownDate !== null && ($r['periodo'] === null || !$this->calculo->fecha($knownDate) || $knownDate < $r['fecha_ingreso'] || $knownDate > $today)) throw ValidationException::withMessages(['items'=>'Fecha de renovación inválida.']);
                $renewal = $knownDate !== null ? $knownDate.' 00:00:00' : ($r['ultimo_periodo'] === $r['periodo'] ? $r['ultima_renovacion'] : null);
                // Regularizar exclusivamente la fecha de ingreso legacy
                // confirmada durante esta sincronizacion.
                if ($r['origen_fecha_ingreso'] === 'creacion') {
                    $updated = $this->employees($ctx)
                        ->where('id', $eid)
                        ->whereNull('fecha_ingreso')
                        ->update([
                            'fecha_ingreso' => $r['fecha_ingreso'],
                        ]);

                    abort_unless(
                        $updated === 1,
                        409,
                        'La fecha de ingreso cambio. Recarga la lista.'
                    );
                }

                $changes = ['last_vacation_update'=>$r['periodo'],'last_vacation_update_at'=>$renewal,'vacation_sync_completed_at'=>$now];
                if ($adjust) $changes['vacaciones_disponibles'] = $final;
                $this->db()->table('laborales_empleado')->where('id',$r['id_laboral'])->where('id_empleado',$eid)->update($changes);
                $history = ['id_portal'=>$ctx['portal'],'id_cliente'=>$ctx['client'],'id_empleado'=>$eid,'id_laboral'=>$r['id_laboral'],'id_politica'=>$p->id,'version_politica'=>$p->version,
                    'periodo'=>$r['periodo'],'fecha_aniversario'=>$r['aniversario'],'antiguedad_anios'=>$r['antiguedad'],'tipo_movimiento'=>$adjust?'sincronizacion':'reconocimiento',
                    'dias_base'=>$r['dias_base'],'dias_adicionales'=>$r['dias_adicionales'],'saldo_anterior'=>$before,'saldo_sugerido'=>$r['saldo_sugerido'],'saldo_final'=>$final,'movimiento_neto'=>$net,
                    'ultimo_periodo_anterior'=>$r['ultimo_periodo'],'fecha_renovacion'=>$renewal,'motivo'=>$reason !== ''?$reason:null,'id_usuario'=>$ctx['actor'],'created_at'=>$now];
                $hid = $this->db()->table('vacaciones_historial')->insertGetId($history);
                $auditData = $history + [
                    'fecha_ingreso' => $r['fecha_ingreso'],
                    'fecha_ingreso_actualizada' => $r['origen_fecha_ingreso'] === 'creacion',
                    'fecha_ingreso_utilizada' => $r['fecha_ingreso'],
                    'origen_fecha_ingreso' => $r['origen_fecha_ingreso'],
                    'fecha_legacy_confirmada' => $r['origen_fecha_ingreso'] === 'creacion',
                ];

                $this->context->audit($request,$ctx,'vacaciones','vacaciones_historial',(int)$hid,'sincronizacion_aprobada', ['vacaciones_disponibles'=>$before,'last_vacation_update'=>$r['ultimo_periodo'],'last_vacation_update_at'=>$r['ultima_renovacion'],'fecha_ingreso'=>$e->fecha_ingreso],$auditData,$r['origen_fecha_ingreso'] === 'creacion');
                $approved[] = ['id_empleado'=>$eid,'id_historial'=>$hid,'saldo_final'=>$final];
            }
            return ['aprobados'=>$approved,'total'=>count($approved)];
        }, 3);
    }
    public function history(array $ctx, int $page): array
    {
        $p = $this->db()->table('vacaciones_historial as h')->leftJoin('empleados as e',function($join){$join->on('e.id','=','h.id_empleado')->on('e.id_portal','=','h.id_portal')->on('e.id_cliente','=','h.id_cliente');})
            ->where('h.id_portal',$ctx['portal'])->where('h.id_cliente',$ctx['client'])->orderByDesc('h.id')
            ->paginate(50,['h.*','e.nombre','e.paterno','e.materno'],'page',$page);
        return ['rows'=>$p->items(),'page'=>$p->currentPage(),'last_page'=>$p->lastPage(),'total'=>$p->total()];
    }
}

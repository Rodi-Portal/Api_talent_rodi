<?php

namespace App\Services\Checador;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Reglas compartidas de captura; no altera intervalos de consulta ni autoriza pagos. */
final class ReglasLaboralesService
{
    public static function configuracion(mixed $raw): ?array
    {
        $v = is_string($raw) ? json_decode($raw,true) : $raw;
        if (!is_array($v)) return null;
        $keys = array_keys($v); sort($keys);
        if ($keys !== ['control_ventana_checadas','ventana_entrada_antes_min','ventana_salida_despues_min']) return null;
        if (!in_array($v['control_ventana_checadas'],[true,false,0,1],true)) return null;
        foreach (['ventana_entrada_antes_min','ventana_salida_despues_min'] as $key) {
            if (!is_int($v[$key]) || $v[$key]<0 || $v[$key]>1440) return null;
        }
        return ['control_ventana_checadas'=>(bool)$v['control_ventana_checadas'], 'ventana_entrada_antes_min'=>$v['ventana_entrada_antes_min'],'ventana_salida_despues_min'=>$v['ventana_salida_despues_min']];
    }

    /** Una referencia explícita en la política de asistencia es la única fuente nueva. */
    public function ventanas(object $asignacion): array
    {
        $row=DB::connection('portal_main')->table('checador_checada_plantillas as p')
            ->leftJoin('checador_politicas_checadas as v', function ($j) {
                $j->on('v.id','=','p.id_politica_checadas')->on('v.id_portal','=','p.id_portal')->on('v.id_cliente','=','p.id_cliente');
            })
            ->where('p.id',(int)$asignacion->id_plantilla_checada)
            ->where('p.id_portal',(int)$asignacion->id_portal)->where('p.id_cliente',(int)$asignacion->id_cliente)
            ->where('p.activo',1)->first(['p.id_politica_checadas','v.activo','v.configuracion']);
        if (!$row || $row->id_politica_checadas===null) return ['estado'=>'sin_configurar','configuracion'=>null,'id'=>null];
        $config=(int)$row->activo===1?self::configuracion($row->configuracion):null;
        return ['estado'=>$config===null?'incompatible':'configurada','configuracion'=>$config,'id'=>(int)$row->id_politica_checadas];
    }

    /** Solo clasifica primera entrada laboral y salida laboral; nunca acorta la evidencia. */
    public static function evaluar(array $regla, object $horario, Carbon $fechaJornada, Carbon $checkTime, string $tipo, string $clase, bool $primeraEntrada): ?array
    {
        if ($clase!=='work' || !in_array($tipo,['in','out'],true) || ($tipo==='in' && !$primeraEntrada)) return null;
        if ($regla['estado']==='incompatible') return ['codigo'=>'attendance_window_configuration_invalid','id_politica'=>$regla['id']];
        $c=$regla['configuracion'];
        if (!$c || !$c['control_ventana_checadas']) return null;
        $tz=$checkTime->getTimezone(); $dia=$fechaJornada->toDateString();
        $entrada=Carbon::parse($dia.' '.$horario->hora_entrada,$tz);
        $salida=Carbon::parse($dia.' '.$horario->hora_salida,$tz);
        if ($salida->lessThanOrEqualTo($entrada)) $salida->addDay();
        $limite=$tipo==='in'?$entrada->copy()->subMinutes($c['ventana_entrada_antes_min']):$salida->copy()->addMinutes($c['ventana_salida_despues_min']);
        if ($tipo==='in'?!$checkTime->lt($limite):!$checkTime->gt($limite)) return null;
        return ['codigo'=>$tipo==='in'?'attendance_entry_before_window':'attendance_exit_after_window',
            'id_politica'=>$regla['id'],'fecha_jornada'=>$dia,'limite'=>$limite->toDateTimeString(),
            'hora_real'=>$checkTime->toDateTimeString(),'minutos_fuera'=>(int)abs($limite->diffInMinutes($checkTime,false)),
            'horas_extra_autorizadas'=>false];
    }

    /** Contrato de rechazo de captura. Una configuracion incompatible conserva el aviso anterior. */
    public static function rechazo(?array $excepcion, int $asignacion): ?array
    {
        $codigo = $excepcion['codigo'] ?? null;
        if (!in_array($codigo, ['attendance_entry_before_window', 'attendance_exit_after_window'], true)) {
            return null;
        }
        return [
            'ok' => false,
            'code' => $codigo,
            'motivo' => $codigo,
            'estatus_validacion' => 'rechazada',
            'id_asignacion' => $asignacion,
            'extra' => [
                'ventana_checadas' => $excepcion,
                'admin_review_required' => $codigo === 'attendance_exit_after_window',
            ],
        ];
    }
}

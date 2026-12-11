<?php

namespace App\Services\Asistencia;

/** Sólo lectura: localizar el horario del checador y verificar su versión mediante auditoría. */
final class HorarioMiPortalReferencia
{
    public static function resolver(array $interno,array $referencia,array $asignaciones,array $snapshots,int $empleado,string $fecha,array $versiones=[],array $movimientos=[],string $zonaAudit="UTC"): array
    {
        $estado=$referencia['estado'];
        $referenciada=$referencia['asignacion']??null;
        $tieneReferencias=!empty($referencia['referencias']);
        $ambiguo=['estado'=>'horario_ambiguo','historico_confirmado'=>false,'origen'=>'miportal_referencia'];
        if ($interno['estado']!=='sin_horario') {
            // Una asignación administrativa confirmada no debe contradecir una referencia original.
            if ($tieneReferencias && ($estado!=='referencia_unica' || !$referenciada ||
                !self::vigente($referenciada,$fecha) || (int)($interno['id_horario']??0)!==(int)$referenciada->id_plantilla_horario)) {
                return $ambiguo;
            }
            // Si existe una versión auditada, el mismo ID no basta para probar
            // que la copia administrativa coincide con el horario original.
            if ($tieneReferencias && $referenciada && $estado==='referencia_unica') {
                $audit=self::auditada($referenciada,$referencia,$versiones,$movimientos,$fecha,$zonaAudit);
                if ($audit) {
                    $comparar=self::adaptar($audit['snapshot'],$referenciada,$empleado,$fecha);
                    foreach (['estado','timezone','entrada','salida','tolerancia_entrada','tolerancia_salida','segundos_descanso_configurado'] as $k) {
                        if (($interno[$k]??null)!==($comparar[$k]??null)) return $ambiguo;
                    }
                }
            }
            return $interno;
        }
        if ($tieneReferencias) {
            // No elegir por prioridad ni por el último ID si la evidencia es contradictoria.
            if ($estado!=='referencia_unica' || !$referenciada || !self::vigente($referenciada,$fecha)) return $ambiguo;
            $a=$referenciada;
            $origen='miportal_referencia';
        } else {
            if (!in_array($estado,['sin_referencia','sin_registros'],true)) return $ambiguo;
            $candidatas=array_values(array_filter($asignaciones,static fn($a)=>(int)$a->id_empleado===$empleado && (bool)$a->activa && self::vigente($a,$fecha)));
            if (!$candidatas) return $interno;
            if (count($candidatas)!==1) return array_replace($ambiguo,['origen'=>'miportal_vigente']);
            $a=$candidatas[0];
            $origen='miportal_vigente';
        }
        $id=(int)$a->id_plantilla_horario;
        if ((int)$a->id_empleado!==$empleado || !isset($snapshots[$id])) return $ambiguo;
        $audit=$origen==='miportal_referencia'?self::auditada($a,$referencia,$versiones,$movimientos,$fecha,$zonaAudit):null;
        $snapshot=$audit['snapshot']??$snapshots[$id];
        $h=self::adaptar($snapshot,$a,$empleado,$fecha);
        $h['origen']=$origen;
        $h['historico_confirmado']=$audit!==null && in_array($h['estado'],['diurno','descanso'],true);
        if ($h['historico_confirmado']) $h['auditoria_id']=$audit['auditoria_id'];
        return $h;
    }

    private static function auditada(object $a,array $referencia,array $versiones,array $movimientos,string $fecha,string $zonaAudit): ?array
    {
        if (!$movimientos || ($referencia['checadas_sin_referencia']??1)!==0) return null;
        // El origen de captura no certifica ni invalida la versión del horario.
        // Sólo admitir archivos validados, vinculados y con zona explícita.
        // No mezclar una captura directa con una importación en esta recuperación.
        $familia=null;
        foreach ($movimientos as $m) {
            if ((int)($m['id_asignacion']??0)!==(int)$a->id || ($m['fecha']??null)!==$fecha || substr((string)($m['check_time']??''),0,10)!==$fecha || !is_string($m['timezone']??null) || trim($m['timezone'])==='') return null;
            $origen=$m['origen']??null;
            $estatus=$m['estatus_validacion']??null;
            if (in_array($origen,['geoloc','biometrico'],true) && in_array($estatus,['valida','advertida'],true)) $tipo='directa';
            elseif (in_array($origen,['excel','csv'],true) && $estatus==='valida') $tipo='archivo';
            else return null;
            if ($familia!==null && $familia!==$tipo) return null;
            $familia=$tipo;
        }
        $v=HorarioHistoricoService::resolver($versiones[(int)$a->id_plantilla_horario]??[],$fecha);
        if (!$v) return null;
        // El controlador conserva IDs antiguos y crea otros nuevos al reasignar.
        // Exigir que la asignación existiera durante toda la fecha, sin proyectar
        // hacia atrás una asignación creada posteriormente.
        try {
            $tz=new \DateTimeZone($zonaAudit);
            $inicio=new \DateTimeImmutable($fecha.' 00:00:00',new \DateTimeZone($v['snapshot']['timezone']));
            if (empty($a->created_at) || new \DateTimeImmutable($a->created_at,$tz)>=$inicio) return null;
            if (!(bool)$a->activa && (empty($a->updated_at) || new \DateTimeImmutable($a->updated_at,$tz)<$inicio->modify('+1 day'))) return null;
        } catch (\Exception) { return null; }
        return $v;
    }

    private static function adaptar(array $snapshot,object $a,int $empleado,string $fecha): array
    {
        $id=(int)$a->id_plantilla_horario;
        // Adaptar en memoria al evaluador. No insertar asignaciones ni snapshots ficticios.
        return EvaluadorJornadaInterna::horario([[
            'id'=>(int)$a->id,'id_empleado'=>$empleado,'id_horario'=>$id,
            'vigente_desde'=>$fecha,'vigente_hasta'=>$fecha,
            'horario_json'=>json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
        ]],$empleado,$fecha);
    }

    private static function vigente(object $a,string $fecha): bool
    {
        $desde=(string)($a->fecha_inicio??'');
        $hasta=$a->fecha_fin===null?null:(string)$a->fecha_fin;
        return AsignacionHorarioInternaService::fechaValida($desde) && $desde<=$fecha
            && ($hasta===null || (AsignacionHorarioInternaService::fechaValida($hasta) && $hasta>=$fecha));
    }
}

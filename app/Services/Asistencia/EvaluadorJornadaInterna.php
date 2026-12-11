<?php

namespace App\Services\Asistencia;

/** Evaluación descriptiva, sin efectos laborales ni escrituras. */
final class EvaluadorJornadaInterna
{
    /** Una excepción individual prevalece. Un solapamiento no se resuelve arbitrariamente. */
    public static function horario(array $intervalos, int $id, string $fecha): array
    {
        $validos = array_values(array_filter($intervalos, static fn($a) =>
            in_array((int)$a['id_empleado'], [0, $id], true) && $a['vigente_desde'] <= $fecha &&
            ($a['vigente_hasta'] === null || $a['vigente_hasta'] >= $fecha)));
        $individual = array_values(array_filter($validos, static fn($a) => (int)$a['id_empleado'] === $id));
        $validos = $individual ?: $validos;
        if (!$validos) return ['estado'=>'sin_horario'];
        if (count($validos) !== 1) return ['estado'=>'horario_ambiguo'];
        $a = $validos[0];
        $h = json_decode($a['horario_json'], true);
        if (!is_array($h) || !is_array($h['detalles'] ?? null) || !is_string($h['timezone'] ?? null)) return ['estado'=>'horario_ambiguo'];
        try { $tz = new \DateTimeZone($h['timezone']); } catch (\Exception) { return ['estado'=>'horario_ambiguo']; }
        $dia = (int)(new \DateTimeImmutable($fecha))->format('w');
        $ds = array_values(array_filter($h['detalles'], static fn($d) => is_array($d) && isset($d['dia_semana']) && (int)$d['dia_semana'] === $dia));
        $base = ['nombre'=>(string)($h['nombre'] ?? ''), 'timezone'=>$tz->getName(), 'asignacion'=>(int)$a['id'], 'origen'=>$individual?'individual':'sucursal'];
        if (count($ds)!==1 || !in_array($ds[0]['labora'] ?? null,[0,1,'0','1',false,true],true)) return ['estado'=>'horario_ambiguo']+$base;
        $d=$ds[0];
        if (!(bool)$d['labora']) return ['estado'=>'descanso']+$base;
        $entrada=self::hora($d['hora_entrada'] ?? null); $salida=self::hora($d['hora_salida'] ?? null);
        if ($entrada===null || $salida===null || $entrada===$salida) return ['estado'=>'horario_ambiguo']+$base;
        $te=filter_var($h['tolerancia_entrada_min']??null,FILTER_VALIDATE_INT); $ts=filter_var($h['tolerancia_salida_min']??null,FILTER_VALIDATE_INT);
        if ($te===false || $ts===false || min($te,$ts)<0 || max($te,$ts)>1440) return ['estado'=>'horario_ambiguo']+$base;
        // Horarios nocturnos y descansos especiales requieren reconstrucción de jornada, no recorte por fecha.
        $estado=$salida<$entrada?'nocturno':((!empty($d['descanso_inicio']) || !empty($d['descanso_fin']))?'horario_especial':'diurno');
        $inicio=new \DateTimeImmutable($fecha.' 00:00:00',$tz); $fin=$inicio->modify('+1 day');
        if ($fin->getTimestamp()-$inicio->getTimestamp()!==86400) $estado='cambio_horario';
        return ['estado'=>$estado,'entrada'=>$entrada,'salida'=>$salida,'tolerancia_entrada'=>$te,'tolerancia_salida'=>$ts]+$base;
    }

    private static function hora(mixed $v): ?string
    {
        if (!is_string($v) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D',$v)) return null;
        return strlen($v)===5?$v.':00':$v;
    }

    private static function segundos(string $v): int
    { return (int)substr($v,0,2)*3600+(int)substr($v,3,2)*60+(int)substr($v,6,2); }

    /** La duración es evidencia de intervalos, no tiempo efectivo ni base de pago. */
    public static function evaluar(string $fecha, array $horario, array $movs, array $festivos=[], bool $limiteAmbiguo=false): array
    {
        usort($movs,static fn($a,$b)=>[$a['check_time'],$a['id']]<=>[$b['check_time'],$b['id']]);
        $flags=[]; $intervalos=[]; $pausas=[]; $entrada=null; $salida=null; $inicio=null; $pausa=null; $ultimo=null; $seg=0; $consistente=true;
        $hs=$horario['estado'];
        if ($hs==='sin_horario') $flags[]='sin_horario';
        elseif (!in_array($hs,['diurno','descanso'],true)) $flags[]=$hs;
        if ($limiteAmbiguo) $flags[]='limite_jornada';
        if ($festivos) $flags[]='festivo_configurado';
        if (!$movs) {
            $flags[]='sin_checadas';
            return ['estado'=>$hs==='descanso'&&!$limiteAmbiguo?'descanso':'sin_checadas','avisos'=>$flags,'entrada'=>null,'salida'=>null,'segundos_registrados'=>null,'segundos_retardo'=>null,'segundos_salida_anticipada'=>null,'segundos_adicionales'=>null,'intervalos'=>[],'pausas'=>[],'movimientos'=>[]];
        }
        $zonas=[]; $sinZona=false; $observadaEntrada=null; $observadaSalida=null;
        foreach ($movs as $m) {
            if ($m['clase']==='work' && $m['tipo']==='in') $observadaEntrada??=substr($m['check_time'],11);
            if ($m['clase']==='work' && $m['tipo']==='out') $observadaSalida=substr($m['check_time'],11);
        }
        foreach ($movs as $m) {
            $hora=substr($m['check_time'],11);
            if (substr($m['check_time'],0,10)!==$fecha || self::hora($hora)===null || (string)$m['fecha']!==$fecha || $ultimo===$m['check_time']) { $flags[]='secuencia_ambigua'; $consistente=false; break; }
            $ultimo=$m['check_time'];
            if (!empty($m['timezone'])) $zonas[$m['timezone']]=true; else $sinZona=true;
            $pendienteArchivo=($m['estatus_validacion']??null)==='pendiente' && in_array($m['origen']??null,['excel','csv'],true);
            if ($pendienteArchivo) $flags[]='archivo_sin_validacion_captura';
            if (($m['estatus_validacion']??null)==='rechazada' || (($m['estatus_validacion']??null)==='pendiente' && !$pendienteArchivo)) { $flags[]='validacion_pendiente'; $consistente=false; break; }
            if (($m['estatus_validacion']??null)==='advertida') $flags[]='validacion_advertida';
            $tipo=$m['tipo']; $clase=$m['clase'];
            if ($tipo==='in' && $clase==='work' && $inicio===null && $pausa===null) {
                $inicio=$hora; $entrada??=$hora;
            } elseif ($tipo==='out' && $inicio!==null && in_array($clase,['work','meal','break','personal','transfer'],true)) {
                $intervalos[]=['desde'=>$inicio,'hasta'=>$hora]; $seg+=self::segundos($hora)-self::segundos($inicio); $inicio=null;
                if ($clase==='work') $salida=$hora; else $pausa=['clase'=>$clase,'desde'=>$hora];
            } elseif ($tipo==='in' && $inicio===null && $pausa!==null && $clase===$pausa['clase']) {
                $pausas[]=$pausa+['hasta'=>$hora]; $pausa=null; $inicio=$hora;
            } else { $flags[]='secuencia_ambigua'; $consistente=false; break; }
        }
        if ($inicio!==null || $pausa!==null || !$entrada || !$salida) { $flags[]='incompleta'; $consistente=false; }
        // No unir horas de distintas zonas. Los archivos sin zona conservan la hora de origen.
        if (count($zonas)>1 || (isset($horario['timezone']) && $zonas && !isset($zonas[$horario['timezone']]))) { $flags[]='zona_incompatible'; $consistente=false; }
        if ($sinZona && $zonas) { $flags[]='zona_no_confirmada'; $consistente=false; }
        if (!$zonas && $sinZona) $flags[]='hora_reportada';
        foreach (array_keys($zonas) as $zona) {
            try { $tz=new \DateTimeZone($zona); $d=new \DateTimeImmutable($fecha.' 00:00:00',$tz); if ($d->modify('+1 day')->getTimestamp()-$d->getTimestamp()!==86400) { $flags[]='cambio_horario'; $consistente=false; } }
            catch (\Exception) { $flags[]='zona_incompatible'; $consistente=false; }
        }
        if ($hs==='descanso') $flags[]='movimientos_en_descanso';
        $segundos=$consistente && !$limiteAmbiguo && in_array($hs,['diurno','descanso','sin_horario'],true)?$seg:null;
        $retardo=$temprana=$adicional=null;
        if ($segundos!==null && $hs==='diurno' && !$festivos && !in_array('validacion_advertida',$flags,true)) {
            $delta=self::segundos($entrada)-self::segundos($horario['entrada']);
            $retardo=$delta>$horario['tolerancia_entrada']*60?$delta:0;
            $delta=self::segundos($horario['salida'])-self::segundos($salida);
            $temprana=$delta>$horario['tolerancia_salida']*60?$delta:0;
            $adicional=0;
            foreach ($intervalos as $i) $adicional+=max(0,self::segundos($i['hasta'])-max(self::segundos($i['desde']),self::segundos($horario['salida'])));
            if ($retardo) $flags[]='retardo';
            if ($temprana) $flags[]='salida_anticipada';
            if ($adicional) $flags[]='tiempo_adicional';
        }
        // No publicar intervalos parciales como totales. Mostrar siempre la evidencia original.
        $alertas=array_diff($flags,['archivo_sin_validacion_captura','hora_reportada']);
        $estado=$segundos===null?'revision':($hs==='sin_horario'?'sin_horario':($alertas?'revision':'registros_completos'));
        return ['estado'=>$estado,'avisos'=>array_values(array_unique($flags)),'entrada'=>$observadaEntrada,'salida'=>$observadaSalida,'segundos_registrados'=>$segundos,'segundos_retardo'=>$retardo,'segundos_salida_anticipada'=>$temprana,'segundos_adicionales'=>$adicional,'intervalos'=>$segundos===null?[]:$intervalos,'pausas'=>$segundos===null?[]:$pausas,'movimientos'=>$movs];
    }
}

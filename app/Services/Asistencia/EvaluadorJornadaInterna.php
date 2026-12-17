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
        $base = ['nombre'=>(string)($h['nombre'] ?? ''), 'timezone'=>$tz->getName(), 'asignacion'=>(int)$a['id'], 'id_horario'=>(int)($h['id_horario']??$a['id_horario']??0), 'origen'=>$individual?'individual':'sucursal'];
        if (($h['confirmacion_compartida']['version']??null)===1 && (int)($h['confirmacion_compartida']['id_politica']??0)>0) {
            $base['confirmacion_historica_compartida']=true;
            $base['historico_confirmado']=true;
        }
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
        // Exponer el descanso de la misma versión que aportó la entrada/salida.
        $permite=$h['permite_descanso']??null;
        $minutos=filter_var($h['minutos_descanso_permitidos']??null,FILTER_VALIDATE_INT);
        $descanso=null;
        if (in_array($permite,[0,1,'0','1',false,true],true)) {
            if (!(bool)$permite) $descanso=0;
            elseif ($minutos!==false && $minutos>=0 && $minutos<=1440) $descanso=$minutos*60;
        }
        return ['estado'=>$estado,'entrada'=>$entrada,'salida'=>$salida,'tolerancia_entrada'=>$te,'tolerancia_salida'=>$ts,'segundos_descanso_configurado'=>$descanso]+$base;
    }

    private static function hora(mixed $v): ?string
    {
        if (!is_string($v) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D',$v)) return null;
        return strlen($v)===5?$v.':00':$v;
    }

    private static function segundos(string $v): int
    { return (int)substr($v,0,2)*3600+(int)substr($v,3,2)*60+(int)substr($v,6,2); }

    /** Offset constante durante toda la fecha local; null si hay transicion. */
    private static function offsetDiario(string $fecha,string $zona): ?int
    {
        $tz=new \DateTimeZone($zona);
        $inicio=new \DateTimeImmutable($fecha.' 00:00:00',$tz);
        $fin=$inicio->modify('+1 day');
        $a=$inicio->getTimestamp(); $b=$fin->getTimestamp();
        if ($inicio->format('Y-m-d H:i:s')!==$fecha.' 00:00:00' ||
            $fin->format('H:i:s')!=='00:00:00' || $b-$a!==86400) return null;
        $offset=$inicio->getOffset();
        if ($fin->modify('-1 second')->getOffset()!==$offset) return null;
        foreach ($tz->getTransitions($a,$b) ?: [] as $transicion) {
            if ($transicion['ts']<$b && $transicion['offset']!==$offset) return null;
        }
        return $offset;
    }

    /** Solo registros originales de archivo sin referencias ni validaciones de otro canal. */
    public static function archivoOriginal(array $movimientos): bool
    {
        foreach ($movimientos as $m) {
            if (!in_array($m['origen']??null,['csv','excel'],true) || ($m['id_asignacion']??null)!==null ||
                ($m['metodo_validacion']??null)!==null || !in_array($m['estatus_validacion']??null,['pendiente','valida'],true) ||
                ($m['clase']??null)!=='work' || !in_array($m['tipo']??null,['in','out'],true)) return false;
            $meta=$m['metadata']??null;
            if (is_string($meta)) { $meta=json_decode($meta,true); if (!is_array($meta)) return false; }
            if ($meta!==null && !is_array($meta)) return false;
            if (!empty($meta['admin_audit_history']) || !empty($meta['regularization'])) return false;
        }
        return true;
    }

    /** Descriptivo: conservar la evidencia y separar el descanso supuesto del real. */
    private static function descanso(array $horario, ?int $segundos, array $intervalos, array $pausas, ?string $entrada, ?string $salida, array $flags, bool $archivoConfirmado=false): array
    {
        $config=$horario['segundos_descanso_configurado']??null;
        $r=['segundos_configurados'=>$config,'historico_confirmado'=>($horario['historico_confirmado']??true) && ($horario['estado']??null)==='diurno',
            'segundos_presencia'=>null,'segundos_operativos'=>null,'segundos_comida'=>null,'segundos_descanso'=>null,
            'segundos_personal'=>null,'segundos_traslado'=>null,'segundos_sin_clasificar'=>null,
            'segundos_intermedios_en_horario'=>null,'segundos_estimados_adicionales_descanso'=>null,'segundos_netos_estimados'=>null,
            'segundos_ordinarios_estimados'=>null,'segundos_operativos_fuera_horario'=>null,
            'origen'=>'no_evaluable'];
        if ($segundos===null || !$entrada || !$salida) return $r;
        $presencia=self::segundos($salida)-self::segundos($entrada);
        $totales=['meal'=>0,'break'=>0,'personal'=>0,'transfer'=>0];
        foreach ($pausas as $p) $totales[$p['clase']]+=self::segundos($p['hasta'])-self::segundos($p['desde']);
        $r['segundos_presencia']=$presencia;
        $r['segundos_operativos']=$segundos+$totales['transfer'];
        $r['segundos_comida']=$totales['meal'];
        $r['segundos_descanso']=$totales['break'];
        $r['segundos_personal']=$totales['personal'];
        $r['segundos_traslado']=$totales['transfer'];
        $r['segundos_sin_clasificar']=max(0,$presencia-$segundos-array_sum($totales));
        // No descontar por segunda vez pausas ni huecos no clasificados. No hacer
        // estimaciones sobre capturas advertidas, pendientes o días especiales.
        if (($horario['estado']??null)!=='diurno' || !is_int($config) || $config<0 ||
            array_intersect($flags,$archivoConfirmado?['validacion_advertida','festivo_configurado']:['validacion_advertida','archivo_sin_validacion_captura','hora_reportada','festivo_configurado'])) return $r;
        $inicio=self::segundos($horario['entrada']); $fin=self::segundos($horario['salida']);
        if ($fin<=$inicio || $config>=$fin-$inicio) return $r;
        $interseccion=static fn($p)=>max(0,min($fin,self::segundos($p['hasta']))-max($inicio,self::segundos($p['desde'])));
        $intermedios=0;
        foreach ($pausas as $p) if (in_array($p['clase'],['meal','break','personal'],true)) $intermedios+=$interseccion($p);
        $r['segundos_intermedios_en_horario']=$intermedios;
        $faltante=max(0,$config-$intermedios);
        // Un hueco entre pares work puede representar comida, pero no conocemos su clase.
        if ($faltante>0 && $r['segundos_sin_clasificar']>0) {
            if (!$archivoConfirmado) { $r['origen']='huecos_sin_clasificar'; return $r; }
            // SW/EW delimita intervalos, no el motivo de la pausa. No deducir otra hora.
            $faltante=0;
        }
        $trabajoNormal=0;
        foreach ($intervalos as $i) $trabajoNormal+=$interseccion($i);
        // Una pausa presunta nunca consume traslado ni tiempo fuera de jornada.
        $estimado=min($faltante,$trabajoNormal);
        $r['segundos_estimados_adicionales_descanso']=$estimado;
        $r['segundos_netos_estimados']=$r['segundos_operativos']-$estimado;
        // Mantener el neto descriptivo original como evidencia. Las horas ordinarias
        // sólo incluyen intervalos de trabajo y traslado dentro del horario.
        $trasladoNormal=0;
        foreach ($pausas as $p) if ($p['clase']==='transfer') $trasladoNormal+=$interseccion($p);
        $r['segundos_ordinarios_estimados']=$trabajoNormal+$trasladoNormal-$estimado;
        $r['segundos_operativos_fuera_horario']=$r['segundos_netos_estimados']-$r['segundos_ordinarios_estimados'];
        $r['origen']=$archivoConfirmado && $r['segundos_sin_clasificar']>0?'huecos_sin_clasificar':($estimado>0?($intermedios>0?'mixto':'configurado'):($intermedios>0?'registrado':'sin_descuento'));
        return $r;
    }

    /** Interpretar únicamente motivos generados por MiPortal; jamás cambiar la captura. */
    private static function retardoMiPortal(array $m, bool $primeraEntrada): array
    {
        $r=['segundos'=>null,'solo_retardo'=>false];
        if (!$primeraEntrada || ($m['origen']??null)!=='geoloc' ||
            ($m['estatus_validacion']??null)!=='advertida' ||
            ($m['tipo']??null)!=='in' || ($m['clase']??null)!=='work' ||
            !is_string($m['observacion']??null)) return $r;
        $partes=array_map('trim',explode('|',$m['observacion']));
        // La observación del servidor contiene el motivo original y el evento.
        // Motivos desconocidos o adicionales conservan la revisión de captura.
        if (!in_array($partes[0]??null,['late_checkin_registered','valid_qr_for_employee'],true)) return $r;
        $eventos=[];
        foreach (array_slice($partes,1) as $parte) {
            if (preg_match('/^Retardo de ([1-9][0-9]{0,3}) minutos\. Evento calendario #[1-9][0-9]*$/D',$parte,$match)
                && (int)$match[1]<=1440) $eventos[]=(int)$match[1];
        }
        if (count($eventos)!==1) return $r;
        return ['segundos'=>$eventos[0]*60,'solo_retardo'=>count($partes)===2];
    }

    /** Identificar la regularización por evidencia estructurada, no sólo por origen api. */
    private static function origenes(array $movs,string $fecha,string $zonaAudit,int $ahora): array
    {
        $porId=[]; foreach ($movs as $m) $porId[(int)$m['id']]=$m;
        $result=[];
        foreach ($movs as $m) {
            $meta=$m['metadata']??null;
            if (is_string($meta)) $meta=json_decode($meta,true);
            if (!is_array($meta)) $meta=[];
            $id=(int)$m['id']; $tipo='original'; $futura=false; $anticipada=false; $administrativa=false;
            $audit=$meta['admin_audit_history']??[];
            if (is_array($audit)) foreach ($audit as $a) {
                if (!is_array($a) || ($a['source']??null)!=='comunicacion360_admin' || (int)($a['admin_user_id']??0)<=0) continue;
                $administrativa=true;
                if (($a['new']['check_time']??null)!==($m['check_time']??null)) continue;
                try {
                    if (!empty($a['changed_at']) && !empty($m['timezone']) &&
                        new \DateTimeImmutable($a['changed_at'],new \DateTimeZone($zonaAudit)) < new \DateTimeImmutable($m['check_time'],new \DateTimeZone($m['timezone']))) $anticipada=true;
                } catch (\Exception) { $anticipada=true; }
            }
            if ($administrativa || (($m['origen']??null)==='manual' && ($m['metodo_validacion']??null)==='admin')) $tipo='administrativa';
            try {
                if (!empty($m['timezone']) && self::hora(substr($m['check_time'],11))!==null)
                    $futura=(new \DateTimeImmutable($m['check_time'],new \DateTimeZone($m['timezone'])))->getTimestamp()>$ahora;
            } catch (\Exception) { /* El evaluador verifica la zona. */ }
            $reg=$meta['regularization']??null;
            if (($m['origen']??null)==='api' && ($m['metodo_validacion']??null)==='regularizacion_colaborador' && !($administrativa && ($m['estatus_validacion']??null)==='valida')) {
                $tipo='regularizada_sin_verificar';
                if (!$administrativa && is_array($reg) && ($reg['version']??null)===1 &&
                    ($reg['source']['channel']??null)==='miportal' && ($reg['source']['performed_by']['type']??null)==='employee' &&
                    (int)($m['id_empleado']??0)>0 && (int)($reg['source']['performed_by']['id']??0)===(int)$m['id_empleado'] &&
                    ($m['estatus_validacion']??null)==='advertida' && ($m['tipo']??null)==='out' && ($m['clase']??null)==='work' &&
                    in_array($m['observacion']??null,['regularized_movement_by_employee','regularized_checkout_by_employee'],true) &&
                    ($reg['resolution']['reason']??null)==='scheduled_checkout_time' && ($reg['resolution']['overtime_authorized']??null)===false &&
                    ($reg['resolution']['effective_at']??$reg['resolution']['effective_checkout_at']??null)===$m['check_time'] &&
                    ($reg['resolution']['timezone']??null)===($m['timezone']??null) && !empty($m['timezone'])) {
                    $o=$reg['original']??[]; $original=$porId[(int)($o['movement_id']??$o['checkin_id']??0)]??null;
                    if ($original && ($original['tipo']??null)==='in' && ($original['clase']??null)==='work' &&
                        in_array($original['origen']??null,['geoloc','biometrico'],true) &&
                        ($o['movement_tipo']??$o['checkin_tipo']??null)==='in' && ($o['movement_clase']??$o['checkin_clase']??null)==='work' &&
                        ($o['movement_at']??$o['checkin_at']??null)===$original['check_time'] &&
                        ($o['movement_fecha']??$o['checkin_fecha']??null)===$fecha && ($original['fecha']??null)===$fecha &&
                        $original['check_time']<$m['check_time'] && (int)($original['id_asignacion']??0)>0 &&
                        (int)$original['id_asignacion']===(int)($m['id_asignacion']??0) &&
                        (int)($original['id_empleado']??0)===(int)$m['id_empleado'] &&
                        (int)($original['id_portal']??0)===(int)($m['id_portal']??0) && (int)($original['id_cliente']??0)===(int)($m['id_cliente']??0) &&
                        $id===(int)end($movs)['id']) {
                        try {
                            $confirm=$reg['resolution']['confirmed_at']??null;
                            if (is_string($confirm) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$confirm) && $confirm>=$m['check_time'] &&
                                (new \DateTimeImmutable($confirm,new \DateTimeZone($m['timezone'])))->getTimestamp()<=$ahora) $tipo='regularizada_colaborador';
                        } catch (\Exception) { /* Mantener revisión. */ }
                    }
                }
            }
            $result[$id]=['tipo'=>$tipo,'futura'=>$futura,'anticipada'=>$anticipada,'administrativa'=>$administrativa];
        }
        return $result;
    }

    /** La duración es evidencia de intervalos, no tiempo efectivo ni base de pago. */
    public static function evaluar(string $fecha, array $horario, array $movs, array $festivos=[], bool $limiteAmbiguo=false,string $zonaAudit="America/Mexico_City",?int $ahora=null): array
    {
        $ahora??=time();
        usort($movs,static fn($a,$b)=>[$a['check_time'],$a['id']]<=>[$b['check_time'],$b['id']]);
        $flags=[]; $intervalos=[]; $pausas=[]; $entrada=null; $salida=null; $inicio=null; $pausa=null; $ultimo=null; $seg=0; $consistente=true;
        $hs=$horario['estado'];
        $archivoConfirmado=($horario['confirmacion_historica_compartida']??false)===true && self::archivoOriginal($movs);
        if (($horario['confirmacion_historica_compartida']??false)===true && !$archivoConfirmado) $horario['historico_confirmado']=false;
        $origenes=self::origenes($movs,$fecha,$zonaAudit,$ahora); $regularizada=false; $admin=false;
        if ($hs==='sin_horario') $flags[]='sin_horario';
        elseif (!in_array($hs,['diurno','descanso'],true)) $flags[]=$hs;
        // El estado de captura y el contexto historico son independientes.
        // Solo registros directos con la misma referencia original son informativos.
        // No habilita comparaciones de horario ni modifica la validacion original.
        $miPortalVinculada=$hs==='diurno' && $movs && ($horario['origen']??null)==='miportal_referencia'
            && (int)($horario['asignacion']??0)>0;
        if ($miPortalVinculada) {
            foreach ($movs as $m) {
                if ((!in_array($m['origen']??null,['geoloc','biometrico'],true) && $origenes[(int)$m['id']]['tipo']!=='regularizada_colaborador')
                    || !in_array($m['estatus_validacion']??null,['valida','advertida'],true)
                    || (int)($m['id_asignacion']??0)!==(int)$horario['asignacion']) {
                    $miPortalVinculada=false;
                    break;
                }
            }
        }
        if (($horario['historico_confirmado']??true)===false) {
            $flags[]=$miPortalVinculada?'horario_miportal_referencia':'horario_no_confirmado';
        }
        if ($limiteAmbiguo) $flags[]='limite_jornada';
        if ($festivos) $flags[]='festivo_configurado';
        if (!$movs) {
            $flags[]='sin_checadas';
            return ['estado'=>$hs==='descanso'&&!$limiteAmbiguo&&($horario['historico_confirmado']??true)?'descanso':'sin_checadas','avisos'=>$flags,'entrada'=>null,'salida'=>null,'segundos_registrados'=>null,'segundos_retardo'=>null,'retardo_origen'=>null,'segundos_salida_anticipada'=>null,'segundos_adicionales'=>null,'segundos_adicionales_estimados'=>null,'segundos_posteriores_registrados'=>null,'intervalos'=>[],'pausas'=>[],'movimientos'=>[],'descanso'=>self::descanso($horario,null,[],[],null,null,$flags)];
        }
        $zonas=[]; $sinZona=false; $observadaEntrada=null; $observadaSalida=null;
        $retardoRegistrado=null; $primeraEntrada=true;
        foreach ($movs as &$m) {
            $o=$origenes[(int)$m['id']]; $m['origen_detalle']=$o['tipo'];
            unset($m['metadata']);
            if ($o['futura']) $flags[]='checada_futura';
            if ($o['anticipada']) $flags[]='captura_administrativa_anticipada';
            if ($o['administrativa'] || $o['tipo']==='administrativa') $admin=true;
            if ($o['tipo']==='regularizada_colaborador') { $regularizada=true; $flags[]='regularizada_colaborador'; }
            if ($o['tipo']==='regularizada_sin_verificar') $flags[]='validacion_advertida';
            $esEntrada=$m['clase']==='work' && $m['tipo']==='in';
            if ($esEntrada) $observadaEntrada??=substr($m['check_time'],11);
            if (($m['estatus_validacion']??null)==='advertida' && $o['tipo']!=='regularizada_colaborador') {
                $incidencia=self::retardoMiPortal($m,$primeraEntrada && $esEntrada);
                if ($incidencia['segundos']!==null && (string)($m['fecha']??'')===$fecha && substr($m['check_time'],0,10)===$fecha && self::hora(substr($m['check_time'],11))!==null) {
                    $retardoRegistrado=$incidencia['segundos'];
                    if (!$incidencia['solo_retardo']) $flags[]='validacion_advertida';
                } else $flags[]='validacion_advertida';
            }
            if ($esEntrada) $primeraEntrada=false;
            if ($m['clase']==='work' && $m['tipo']==='out') $observadaSalida=substr($m['check_time'],11);
        }
        unset($m);
        foreach ($movs as $m) {
            $hora=substr($m['check_time'],11);
            if (substr($m['check_time'],0,10)!==$fecha || self::hora($hora)===null || (string)$m['fecha']!==$fecha || $ultimo===$m['check_time']) { $flags[]='secuencia_ambigua'; $consistente=false; break; }
            $ultimo=$m['check_time'];
            if (!empty($m['timezone'])) $zonas[$m['timezone']]=true; else $sinZona=true;
            $pendienteArchivo=($m['estatus_validacion']??null)==='pendiente' && in_array($m['origen']??null,['excel','csv'],true);
            if ($pendienteArchivo) $flags[]='archivo_sin_validacion_captura';
            if (($m['estatus_validacion']??null)==='rechazada' || (($m['estatus_validacion']??null)==='pendiente' && !$pendienteArchivo)) { $flags[]='validacion_pendiente'; $consistente=false; break; }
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
        // Una jornada abierta puede ser normal mientras no llegue su cierre programado.
        $abierta=$consistente && $entrada!==null && $salida===null && ($inicio!==null || $pausa!==null);
        if ($inicio!==null || $pausa!==null || !$entrada || !$salida) { $flags[]='incompleta'; $consistente=false; }
        // Comparar desplazamientos efectivos en la fecha, no nombres de zona.
        // El calculo por hora local exige un dia completo sin cambios de offset.
        if ($sinZona && $zonas) { $flags[]='zona_no_confirmada'; $consistente=false; }
        if (!$zonas && $sinZona) $flags[]='hora_reportada';
        $offsets=[];
        foreach (array_keys($zonas) as $zona) {
            try {
                $offset=self::offsetDiario($fecha,(string)$zona);
                if ($offset===null) { $flags[]='cambio_horario'; $consistente=false; }
                else $offsets[$offset]=true;
            } catch (\Exception) { $flags[]='zona_incompatible'; $consistente=false; }
        }
        if (count($offsets)>1) { $flags[]='zona_incompatible'; $consistente=false; }
        if (isset($horario['timezone']) && $zonas && count($offsets)===1) {
            try {
                $offsetHorario=self::offsetDiario($fecha,$horario['timezone']);
                if ($offsetHorario===null || !isset($offsets[$offsetHorario])) {
                    $flags[]='zona_incompatible'; $consistente=false;
                }
            } catch (\Exception) { $flags[]='zona_incompatible'; $consistente=false; }
        }
        if ($hs==='descanso' && ($horario['historico_confirmado']??true)) $flags[]='movimientos_en_descanso';
        $segundos=$consistente && !$limiteAmbiguo && !array_intersect($flags,['checada_futura','captura_administrativa_anticipada']) && in_array($hs,['diurno','descanso','sin_horario'],true)?$seg:null;
        $retardo=$retardoRegistrado; $temprana=$adicional=$adicionalEstimado=$posteriorRegistrado=null;
        $retardoOrigen=$retardoRegistrado!==null?'miportal_registrado':null;
        if ($segundos!==null && $hs==='diurno' && ($horario['historico_confirmado']??true) && !$festivos && !in_array('validacion_advertida',$flags,true)) {
            $delta=self::segundos($entrada)-self::segundos($horario['entrada']);
            // MiPortal registra minutos completos por encima de la tolerancia.
            if ($retardoRegistrado===null) {
                $retardo=intdiv(max(0,$delta-$horario['tolerancia_entrada']*60),60)*60;
                $retardoOrigen='horario_confirmado';
            }
            if (!$regularizada && !$admin) {
                $delta=self::segundos($horario['salida'])-self::segundos($salida);
                $temprana=$delta>$horario['tolerancia_salida']*60?$delta:0;
                $posteriorRegistrado=self::adicional($intervalos,$horario);
                // La tolerancia determina el aviso, no recorta el tiempo registrado.
                $adicional=self::superaToleranciaSalida($salida,$horario)?$posteriorRegistrado:0;
                if ($temprana) $flags[]='salida_anticipada';
                if ($adicional) $flags[]='tiempo_adicional';
            }
        }
        if ($segundos!==null && $hs==='diurno' && !$festivos && !$regularizada && !$admin && $miPortalVinculada &&
            ($horario['historico_confirmado']??true)===false && !array_intersect($flags,['validacion_advertida','hora_reportada','archivo_sin_validacion_captura'])) {
            $posteriorRegistrado=self::adicional($intervalos,$horario);
            $adicionalEstimado=self::superaToleranciaSalida($salida,$horario)?$posteriorRegistrado:0;
            if ($adicionalEstimado>0) $flags[]='tiempo_adicional_estimado';
        }
        if ($retardo>0) $flags[]='retardo';
        // Las incidencias descriptivas no son problemas de integridad.
        // No publicar intervalos parciales como totales. Mostrar siempre la evidencia original.
        $alertas=array_diff($flags,['archivo_sin_validacion_captura','hora_reportada','horario_miportal_referencia','retardo','salida_anticipada','tiempo_adicional','regularizada_colaborador','tiempo_adicional_estimado']);
        $enCurso=$abierta && $hs==='diurno' && !$admin && !$regularizada && !$festivos && !$limiteAmbiguo
            && !$sinZona && count($offsets)===1
            && !array_diff($flags,['incompleta','horario_miportal_referencia','retardo'])
            && self::antesDelCierre($fecha,$horario,$ahora);
        if ($enCurso) $flags=array_values(array_diff($flags,['incompleta']));
        $estado=$enCurso?'en_curso':($segundos===null?'revision':($hs==='sin_horario'?'sin_horario':($alertas?'revision':'registros_completos')));
        return ['estado'=>$estado,'avisos'=>array_values(array_unique($flags)),'entrada'=>$observadaEntrada,'salida'=>$observadaSalida,'segundos_registrados'=>$segundos,'segundos_retardo'=>$retardo,'retardo_origen'=>$retardoOrigen,'segundos_salida_anticipada'=>$temprana,'segundos_adicionales'=>$adicional,'segundos_adicionales_estimados'=>$adicionalEstimado,'segundos_posteriores_registrados'=>$posteriorRegistrado,'intervalos'=>$segundos===null?[]:$intervalos,'pausas'=>$segundos===null?[]:$pausas,'movimientos'=>$movs,'descanso'=>self::descanso($horario,$segundos,$intervalos,$pausas,$entrada,$salida,$flags,$archivoConfirmado)];
    }
    private static function antesDelCierre(string $fecha,array $horario,int $ahora): bool
    {
        try {
            $tz=new \DateTimeZone($horario['timezone']);
            $local=(new \DateTimeImmutable('@'.$ahora))->setTimezone($tz);
            return $local->format('Y-m-d')===$fecha
                && $local->format('H:i:s')<$horario['salida'];
        } catch (\Exception) { return false; }
    }

    private static function superaToleranciaSalida(string $salida,array $horario): bool
    {
        return self::segundos($salida)-self::segundos($horario['salida']) > $horario['tolerancia_salida']*60;
    }

    private static function adicional(array $intervalos,array $horario): int
    {
        $total=0;
        foreach ($intervalos as $i) $total+=max(0,self::segundos($i['hasta'])-max(self::segundos($i['desde']),self::segundos($horario['salida'])));
        return $total;
    }
}

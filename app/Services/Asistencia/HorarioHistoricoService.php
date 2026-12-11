<?php

namespace App\Services\Asistencia;

/** Reconstrucción conservadora de versiones auditadas. Sin escrituras. */
final class HorarioHistoricoService
{
    private static function objeto(mixed $value): ?array
    {
        if (is_string($value)) $value=json_decode($value,true);
        return is_array($value)?$value:null;
    }

    /** Identidad y contenido operativo; IDs de detalles detectan recreaciones no auditadas. */
    private static function normalizar(mixed $value,int $portal,int $cliente,int $id): ?array
    {
        $h=self::objeto($value);
        if (!$h || (int)($h['id']??0)!==$id || (int)($h['id_portal']??0)!==$portal || (int)($h['id_cliente']??0)!==$cliente) return null;
        foreach (['nombre','timezone','tolerancia_entrada_min','tolerancia_salida_min','permite_descanso','minutos_descanso_permitidos','activo','detalles'] as $k) if (!array_key_exists($k,$h)) return null;
        if (!is_string($h['nombre']) || !is_string($h['timezone']) || !is_array($h['detalles']) || count($h['detalles'])!==7) return null;
        try { new \DateTimeZone($h['timezone']); } catch (\Exception) { return null; }
        $r=array_intersect_key($h,array_flip(['nombre','timezone']));
        foreach (['tolerancia_entrada_min','tolerancia_salida_min','minutos_descanso_permitidos'] as $k) {
            $n=filter_var($h[$k],FILTER_VALIDATE_INT);
            if ($n===false || $n<0 || $n>1440) return null;
            $r[$k]=$n;
        }
        foreach (['permite_descanso','activo'] as $k) {
            if (!in_array($h[$k],[0,1,'0','1',false,true],true)) return null;
            $r[$k]=(bool)$h[$k];
        }
        $r['id']=$id; $r['id_portal']=$portal; $r['id_cliente']=$cliente;
        $ds=[];
        foreach ($h['detalles'] as $d) {
            if (!is_array($d) || (int)($d['id_plantilla']??0)!==$id || (int)($d['id']??0)<=0) return null;
            $dia=filter_var($d['dia_semana']??null,FILTER_VALIDATE_INT);
            if ($dia===false || $dia<0 || $dia>6 || isset($ds[$dia]) || !in_array($d['labora']??null,[0,1,'0','1',false,true],true)) return null;
            $row=['id'=>(int)$d['id'],'id_plantilla'=>$id,'dia_semana'=>$dia,'labora'=>(bool)$d['labora']];
            foreach (['hora_entrada','hora_salida','descanso_inicio','descanso_fin'] as $k) {
                if (!array_key_exists($k,$d)) return null;
                $v=$d[$k];
                if ($v!==null && (!is_string($v)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D',$v))) return null;
                $row[$k]=$v!==null&&strlen($v)===5?$v.':00':$v;
            }
            if ($row['labora'] && (!$row['hora_entrada'] || !$row['hora_salida'] || $row['hora_entrada']===$row['hora_salida'])) return null;
            $ds[$dia]=$row;
        }
        ksort($ds); $r['detalles']=array_values($ds);
        // Orden fijo, independiente del orden de claves JSON en MariaDB/MySQL.
        ksort($r);
        return $r;
    }

    private static function instante(string $fecha,\DateTimeZone $tz): ?int
    {
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$fecha,$tz);
        return $d && $d->format('Y-m-d H:i:s')===$fecha ? $d->getTimestamp():null;
    }

    /** Recorre hacia atrás desde el estado actual. Un salto rompe la cadena. */
    public static function versiones(array $actual,array $eventos,int $portal,int $cliente,int $id,string $zonaAuditoria,int $ahora): array
    {
        $estado=self::normalizar($actual,$portal,$cliente,$id);
        if (!$estado) return [];
        $tz=new \DateTimeZone($zonaAuditoria);
        $fin=$ahora; $versiones=[]; $pendientes=[];
        usort($eventos,static fn($a,$b)=>[$b['created_at'],$b['id']]<=>[$a['created_at'],$a['id']]);
        // Dos cambios a la misma hora no prueban un intervalo entre ellos.
        foreach ($eventos as $e) {
            if ((int)($e['id_portal']??0)!==$portal || (int)($e['id_cliente']??0)!==$cliente || (int)($e['entidad_id']??0)!==$id || ($e['entidad_tipo']??null)!=='horario_checada' || ($e['resultado']??null)!=='exitoso') break;
            $t=self::instante((string)($e['created_at']??''),$tz);
            if ($t===null || $t>$fin) break;
            $accion=$e['accion']??'';
            if ($accion==='versionar_horario') {
                // Evento de linaje: el store ya escribió la creación del nuevo ID.
                if (self::normalizar($e['datos_nuevos']??null,$portal,$cliente,$id)!==$estado) break;
                continue;
            }
            if ($accion==='cambiar_estado') {
                $antes=self::objeto($e['datos_anteriores']??null); $despues=self::objeto($e['datos_nuevos']??null);
                if (!$antes || !$despues || !in_array($antes['activo']??null,[0,1,'0','1',false,true],true) || !in_array($despues['activo']??null,[0,1,'0','1',false,true],true) || (bool)$despues['activo']!==$estado['activo']) break;
                // No usar un evento parcial para certificar una versión por sí solo.
                if ($t<$fin) $pendientes[]=['desde'=>$t,'hasta'=>$fin,'snapshot'=>$estado];
                $estado['activo']=(bool)$antes['activo'];
                $fin=$t;
                continue;
            }
            if (!in_array($accion,['crear','actualizar','base_historica'],true)) break;
            $nuevo=self::normalizar($e['datos_nuevos']??null,$portal,$cliente,$id);
            if ($nuevo!==$estado) break;
            if ($t<$fin) $pendientes[]=['desde'=>$t,'hasta'=>$fin,'snapshot'=>$estado];
            foreach ($pendientes as $p) $versiones[]=$p+['auditoria_id'=>(int)$e['id']];
            $pendientes=[];
            if ($accion!=='actualizar') break;
            $estado=self::normalizar($e['datos_anteriores']??null,$portal,$cliente,$id);
            if (!$estado) break;
            $fin=$t;
        }
        return $versiones;
    }

    /** Sólo fechas completas posteriores a la evidencia; cambios intradía quedan pendientes. */
    public static function resolver(array $versiones,string $fecha): ?array
    {
        if (!AsignacionHorarioInternaService::fechaValida($fecha)) return null;
        $encontradas=[];
        foreach ($versiones as $v) {
            $tz=new \DateTimeZone($v['snapshot']['timezone']);
            $inicio=new \DateTimeImmutable($fecha.' 00:00:00',$tz);
            $a=$inicio->getTimestamp(); $b=$inicio->modify('+1 day')->getTimestamp();
            if ($v['snapshot']['activo'] && $a>$v['desde'] && $b<=$v['hasta'] && $b-$a===86400) $encontradas[]=$v;
        }
        return count($encontradas)===1?$encontradas[0]:null;
    }

    /** Preparación explícita por sucursal. Preview por defecto; jamás retrofecha. */
    public static function bases(int $portal,int $cliente,bool $aplicar=false): array
    {
        if (min($portal,$cliente)<=0) throw new \InvalidArgumentException('Alcance inválido.');
        $db=\Illuminate\Support\Facades\DB::connection('portal_main');
        if ((new \App\Models\AuditoriaEvento())->getConnection()!==$db) throw new \RuntimeException('Auditoría fuera de la conexión de horarios.');
        return $db->transaction(function () use ($db,$portal,$cliente,$aplicar) {
            if (!$db->table('cliente')->where('id_portal',$portal)->where('id',$cliente)->exists()) throw new \RuntimeException('Sucursal inexistente.');
            $q=$db->table('checador_horario_plantillas')->where('id_portal',$portal)->where('id_cliente',$cliente)->orderBy('id')->limit(501);
            $hs=($aplicar?$q->lockForUpdate():$q)->get(['id','id_portal','id_cliente','nombre','timezone','tolerancia_entrada_min','tolerancia_salida_min','permite_descanso','minutos_descanso_permitidos','activo']);
            if ($hs->count()>500) throw new \RuntimeException('Demasiados horarios para una operación de base.');
            $ids=$hs->pluck('id')->all();
            $q=$db->table('checador_horario_detalles')->whereIntegerInRaw('id_plantilla',$ids)->orderBy('id_plantilla')->orderBy('id')->limit(10001);
            $ds=($aplicar?$q->lockForUpdate():$q)->get(['id','id_plantilla','dia_semana','labora','hora_entrada','hora_salida','descanso_inicio','descanso_fin']);
            if ($ds->count()>10000) throw new \RuntimeException('Demasiados detalles de horario.');
            $ds=$ds->groupBy('id_plantilla');
            $q=$db->table('auditoria_eventos')->where('id_portal',$portal)->where('id_cliente',$cliente)->where('entidad_tipo','horario_checada')->where('resultado','exitoso')->whereIntegerInRaw('entidad_id',$ids)->orderBy('created_at')->orderBy('id')->limit(10001);
            $es=($aplicar?$q->lockForUpdate():$q)->get(['id','id_portal','id_cliente','entidad_tipo','entidad_id','accion','resultado','created_at','datos_anteriores','datos_nuevos']);
            if ($es->count()>10000) throw new \RuntimeException('Demasiadas auditorías para una operación de base.');
            $es=$es->groupBy('entidad_id');
            $ahora=time(); $tz=config('app.timezone','UTC'); $resultado=[];
            foreach ($hs as $h) {
                $id=(int)$h->id;
                $snapshot=self::normalizar((array)$h+['detalles'=>$ds->get($id,collect())->map(fn($d)=>(array)$d)->all()],$portal,$cliente,$id);
                if (!$snapshot) { $resultado[]=['id_horario'=>$id,'estado'=>'estructura_no_verificable']; continue; }
                $eventos=$es->get($id,collect())->map(fn($e)=>(array)$e)->all();
                // +1 se utiliza sólo para reconocer una base escrita en este mismo segundo.
                $vs=self::versiones($snapshot,$eventos,$portal,$cliente,$id,$tz,$ahora+1);
                if ($vs && $vs[0]['hasta']===$ahora+1 && $vs[0]['snapshot']===$snapshot) {
                    $resultado[]=['id_horario'=>$id,'estado'=>'ya_documentado']; continue;
                }
                $r=['id_horario'=>$id,'estado'=>$aplicar?'base_registrada':'base_necesaria'];
                if ($aplicar) {
                    $evento=app(\App\Services\Auditoria\AuditoriaService::class)->registrarObligatorio([
                        'id_portal'=>$portal,'id_cliente'=>$cliente,'actor_tipo'=>'sistema','modulo'=>'comunicacion',
                        'entidad_tipo'=>'horario_checada','entidad_id'=>$id,'accion'=>'base_historica','resultado'=>'exitoso',
                        'descripcion'=>'Registro inicial de la versión actual; sin efecto retroactivo.',
                        'datos_nuevos'=>$snapshot,'metadatos'=>['origen'=>'inicializacion_historica','retroactivo'=>false],
                    ]);
                    $r['auditoria_id']=(int)$evento->id;
                }
                $resultado[]=$r;
            }
            return ['portal'=>$portal,'cliente'=>$cliente,'aplicado'=>$aplicar,'horarios'=>$resultado];
        });
    }

}

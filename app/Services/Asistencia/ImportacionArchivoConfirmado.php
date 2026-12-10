<?php
namespace App\Services\Asistencia;

use DomainException;

/** La vista previa y la escritura usan el mismo archivo y las mismas identidades. */
final class ImportacionArchivoConfirmado
{
    public const MAX_MOVIMIENTOS = 10000;

    public static function preparar(array $conciliado): array
    {
        $movs = $conciliado['movimientos_validados'];
        if (count($movs)>self::MAX_MOVIMIENTOS) throw new DomainException('Divida el reporte: máximo 10000 movimientos validados por importación.');
        $keys=[]; $conflictos=[];
        foreach ($movs as $m) {
            $k=$m['id_empleado'].'|'.$m['datetime'];
            $tipo=$m['tipo'].'|'.$m['clase'];
            if (isset($keys[$k]) && $keys[$k]!==$tipo) $conflictos[$k]=true;
            $keys[$k]=$tipo;
        }
        $validos=[]; $revisiones=[]; $omitidos=0;
        foreach ($movs as $m) {
            if (isset($conflictos[$m['id_empleado'].'|'.$m['datetime']])) {
                $omitidos++;
                $revisiones[]=['fila'=>$m['fila'],'fecha_hora'=>$m['datetime'],'numero'=>$m['numero'],'nombre'=>$m['nombre']??null,'tipo'=>$m['tipo'],'columna'=>$m['columna']??null,'par'=>$m['par']??null,'motivo'=>'conflicto_en_archivo'];
                continue;
            }
            $validos[]=$m;
        }
        return ['movimientos'=>$validos,'conflictos_archivo'=>$omitidos,'revisiones'=>$revisiones];
    }

    public static function firma(string $secret,string $sha,int $portal,int $cliente,int $admin,int $vence,array $conciliado): string
    {
        if ($secret==='') throw new \LogicException('APP_KEY no configurada');
        return hash_hmac('sha256',json_encode(['v1',$sha,$portal,$cliente,$admin,$vence,$conciliado],JSON_THROW_ON_ERROR),$secret);
    }

    public static function verificar(string $secret,string $sha,int $portal,int $cliente,int $admin,int $vence,array $conciliado,string $firma,int $ahora): bool
    {
        return $vence >= $ahora && $vence <= $ahora+1800 && hash_equals(self::firma($secret,$sha,$portal,$cliente,$admin,$vence,$conciliado),$firma);
    }

    /** Solo presentación: la referencia identifica una checada del archivo, no un día completo. */
    private static function referencia(array $m): string
    {
        return json_encode([$m['fila'], $m['columna']??null, $m['par']??null, $m['datetime']??$m['fecha_hora']??null], JSON_THROW_ON_ERROR);
    }

    public static function referenciasAvisos(array $avisos): array
    {
        $refs=[];
        foreach ($avisos as $a) if (in_array($a['motivo'],['par_incompleto','fecha_jornada_distinta_de_checada'],true) && isset($a['fecha_hora'])) $refs[self::referencia($a)]=true;
        return $refs;
    }

    public static function avisosConEstado(array $avisos,array $plan,?array $estados=null,array $conciliado=[]): array
    {
        $refs=self::referenciasAvisos($avisos); $elegibles=[]; $conflictos=[]; $rechazados=[];
        foreach ($conciliado['empleados']??[] as $e) if ($e['estado']!=='validado') {
            $k=json_encode([$e['numero'],DetectorArchivoChecadas::normalizar(str_replace(',',' ',$e['nombre']))],JSON_THROW_ON_ERROR);
            $rechazados[$k]=$e['estado'];
        }
        foreach ($plan['movimientos'] as $m) { $k=self::referencia($m); if(isset($refs[$k])) $elegibles[$k]=$m['tipo']; }
        foreach ($plan['revisiones'] as $m) { $k=self::referencia($m); if(isset($refs[$k])) $conflictos[$k]=true; }
        foreach ($avisos as &$a) {
            if (!in_array($a['motivo'],['par_incompleto','fecha_jornada_distinta_de_checada'],true) || !isset($a['fecha_hora'])) continue;
            $k=self::referencia($a);
            if (isset($elegibles[$k])) {
                $a['tipo']=$a['tipo']??$elegibles[$k];
                $a['estado_movimiento']=$estados===null?'elegible':($estados[$k]??'sin_resultado');
             } else {
                $identidad=json_encode([$a['numero']??'',DetectorArchivoChecadas::normalizar(str_replace(',',' ',$a['nombre']??''))],JSON_THROW_ON_ERROR);
                $a['estado_movimiento']=isset($conflictos[$k])?'conflicto_archivo':(isset($rechazados[$identidad])?'identidad_rechazada':'no_elegible');
                if ($a['estado_movimiento']==='identidad_rechazada') $a['motivo_identidad']=$rechazados[$identidad];
            }
        }
        unset($a);
        return $avisos;
    }

    /** La conciliación no cambia: solo se separan las identidades sin movimientos. */
    public static function detalleIdentidades(array $conciliado): array
    {
        $detalles=[]; $sin=0; $total=0;
        foreach ($conciliado['empleados'] as $e) {
            if (!$e['movimientos']) { $sin++; continue; }
            if ($e['estado']==='validado' && !$e['inactivo']) continue;
            $total++;
            if(count($detalles)<1000) $detalles[]=array_intersect_key($e,array_flip(['numero','nombre','estado','inactivo','movimientos']));
        }
        return ['identidades_sin_movimientos'=>$sin,'identidades_revision_total'=>$total,'identidades_revision'=>$detalles];
    }

    /** El llamador mantiene una transacción y las identidades bloqueadas. No ejecuta el evaluador anterior. */
    public function guardar(ImportacionChecadasSegura $proteccion,string $conn,int $portal,int $cliente,array $plan,string $origen,array $referenciasAvisos=[]): array
    {
        $asignados=$proteccion->empleadosConAsignacion($conn,$portal,$cliente);
        $stats=['insertados'=>0,'actualizados'=>0,'existentes'=>0,'conflictos'=>0,'aplazadas'=>0,'errores'=>0,'pendientes'=>0,'evaluadas'=>0,'evaluacionFallida'=>false,'conflictos_archivo'=>$plan['conflictos_archivo']];
        $dias=[]; $revisiones=$plan['revisiones']; $estadosAvisos=[];
        foreach ($plan['movimientos'] as $m) {
            $id=(int)$m['id_empleado']; $dt=$m['datetime']; $fecha=substr($dt,0,10);
            $clave=['id_portal'=>$portal,'id_cliente'=>$cliente,'id_empleado'=>$id,'check_time'=>$dt];
            $estado=$proteccion->registrar($conn,$clave,['fecha'=>$fecha,'tipo'=>$m['tipo'],'clase'=>$m['clase'],'dispositivo'=>$m['dispositivo'],'origen'=>$origen,'observacion'=>null,'hash'=>sha1(implode('|',$clave)),'creado_en'=>now()],isset($asignados[$id]));
            switch($estado){
                case 'insertado': $stats['insertados']++; $dias[$id.'|'.$fecha]=true; break;
                case 'existente': $stats['existentes']++; break;
                case 'conflicto': $stats['conflictos']++; break;
                case 'aplazada': $stats['aplazadas']++; break;
                default: throw new \LogicException('Resultado de registro desconocido');
            }
            if ($referenciasAvisos) { $ref=self::referencia($m); if(isset($referenciasAvisos[$ref])) $estadosAvisos[$ref]=$estado; }
            if(in_array($estado,['conflicto','aplazada'],true)) $revisiones[]=['fila'=>$m['fila'],'numero'=>$m['numero'],'nombre'=>$m['nombre']??null,'tipo'=>$m['tipo'],'columna'=>$m['columna']??null,'par'=>$m['par']??null,'fecha_hora'=>$dt,'motivo'=>$estado==='conflicto'?'movimiento_existente_no_coincide':'jornada_360_reciente_reimportar'];
        }
        $stats['pendientes']=count($dias);
        return compact('stats','revisiones','estadosAvisos');
    }
}

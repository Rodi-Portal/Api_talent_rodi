<?php

namespace App\Services\Asistencia;

use Illuminate\Support\Facades\DB;

/** Número externo + nombre completo; nunca intenta resolver por PK o nombre solo. */
final class ConciliarEmpleadosChecador
{
    public function consultar(array $archivo,int $portal,int $cliente,bool $bloquear=false): array
    {
        // Inactivos no eliminados pueden tener asistencia histórica. Los eliminados
        // participan en la detección de duplicados, pero nunca son seleccionables.
        $query=DB::connection('portal_main')->table('empleados')
            ->where('id_portal',$portal)->where('id_cliente',$cliente)->orderBy('id');
        if ($bloquear) $query->lockForUpdate();
        $empleados=$query->get(['id','id_empleado','nombre','paterno','materno','status','eliminado']);
        return $this->conciliar($archivo,$empleados);
    }

    private static function clave(string $numero): string { return 'n:'.$numero; }
    private static function nombre(string $s): string
    {
        return DetectorArchivoChecadas::normalizar(str_replace(',',' ',$s));
    }

    private static function variantes(object $e): array
    {
        $p=[];
        foreach (['nombre','paterno','materno'] as $key) {
            $s=trim((string)($e->$key??''));
            $p[$key]=in_array($s,['.','-','_'],true)?'':$s;
        }
        if ($p['nombre']==='' || ($p['paterno']==='' && $p['materno']==='')) return [];
        return array_unique([self::nombre(implode(' ',$p)),self::nombre($p['paterno'].' '.$p['materno'].' '.$p['nombre'])]);
    }

    public function conciliar(array $archivo,iterable $empleados): array
    {
        $index=[]; foreach ($empleados as $e) {
            $e=(object)$e; $numero=trim((string)($e->id_empleado??''));
            if ($numero!=='') $index[self::clave($numero)][]=$e;
        }
        $porNumero=[]; $resultados=[]; $rejected=[];
        foreach ($archivo['personas'] as $p) {
            $num=$p['numero']; $nombre=self::nombre($p['nombre']); $k=self::clave($num); $c=$index[$k]??[];
            $estado='validado'; $id=null; $inactivo=false;
            if ($num==='' || $nombre==='') $estado='identidad_incompleta';
            elseif (count($c)===0) $estado='numero_no_encontrado';
            elseif (count($c)!==1) $estado='numero_duplicado';
            elseif ((int)($c[0]->eliminado??1)!==0) $estado='empleado_eliminado';
            elseif (!in_array($nombre,self::variantes($c[0]),true)) $estado='nombre_no_coincide';
            else { $id=(int)$c[0]->id; $inactivo=(int)($c[0]->status??0)!==1; }
            if ($estado!=='validado') $rejected[$k]=true;
            $resultados[]=$p+['estado'=>$estado,'pk_empleado'=>$id,'inactivo'=>$inactivo,'movimientos'=>0];
        }
        // Si un número figura con un nombre contradictorio, suspender todo ese número.
        foreach ($resultados as $i=>&$p) {
            $k=self::clave($p['numero']);
            if (isset($rejected[$k]) && $p['estado']==='validado') { $p['estado']='identidad_contradictoria_en_archivo'; $p['pk_empleado']=null; }
            $porNumero[$k][self::nombre($p['nombre'])]=$i;
        }
        unset($p);
        $validos=[]; $omitidos=0;
        foreach ($archivo['movimientos'] as $m) {
            $i=$porNumero[self::clave($m['numero'])][self::nombre($m['nombre'])]??null;
            if ($i===null) { $omitidos++; continue; }
            $resultados[$i]['movimientos']++;
            if ($resultados[$i]['estado']!=='validado') { $omitidos++; continue; }
            $validos[]=$m+['id_empleado'=>$resultados[$i]['pk_empleado']];
        }
        $validosNum=[]; $noValidosNum=[]; foreach ($resultados as $p) {
            if ($p['estado']==='validado') $validosNum[self::clave($p['numero'])]=true;
            else $noValidosNum[self::clave($p['numero'])]=true;
        }
        return ['empleados'=>$resultados,'movimientos_validados'=>$validos,'resumen'=>[
            'empleados_detectados'=>count($validosNum)+count($noValidosNum), 'empleados_validados'=>count($validosNum),
            'empleados_no_vinculados'=>count($noValidosNum),'movimientos_validados'=>count($validos),'movimientos_no_vinculados'=>$omitidos,
        ]];
    }
}

<?php

declare(strict_types=1);
namespace App\Services\Integrations\Crol;

use Throwable;

/** Runs only in the originating authorized HTTP request. No queued work. */
final class CrolLoteSincrono
{
    public const PRESUPUESTO_SEGUNDOS = 45;
    public function __construct(private CrolLotePersistencia $store, private CrolLoteOperaciones $ops) {}

    public function ejecutar(object $row): object
    {
        $id=$row->id;
        $inicio=hrtime(true);
        $activo=null;
        // Best effort on fatal PHP shutdown. A hard process kill cannot run this handler.
        register_shutdown_function(function () use (&$activo,$id) {
            if ($activo===null) return;
            try { $this->store->fallar($id,$activo[0],$activo[1],$activo[2]); } catch (Throwable) {}
        });
        try {
            while (true) {
                $row=$this->store->buscar($id);
                $fase=match($row->state) {'clasificando'=>'clasificar','revisando'=>'revision','procesando'=>'ejecucion',default=>null};
                if ($fase===null) return $row;
                $i=(int)$row->cursor;
                // Soft budget: never interrupt an in-flight CROL operation. A single slow call may exceed it.
                if ((hrtime(true)-$inicio)/1e9 >= self::PRESUPUESTO_SEGUNDOS || connection_aborted()) {
                    $this->store->fallar($id,$fase,$i,false);
                    return $this->store->buscar($id);
                }
                $claim=$this->store->reclamar($id,$fase,$i);
                if (!$claim) return $this->store->buscar($id);
                $activo=[$fase,$i,false];
                [$row,$doc]=$claim;
                $actor=$this->ops->actor($row);
                if ($fase==='clasificar') $res=$this->ops->clasificar($actor,(int)$row->client_id,$doc);
                elseif ($fase==='revision') $res=$this->ops->preparar($actor,(int)$row->client_id,$doc['filas'][$i],$doc['config']);
                else {
                    $activo[2]=true;
                    $res=$this->ops->ejecutar($actor,(int)$row->client_id,$doc['filas'][$i],$doc['config'],$row);
                }
                $this->store->terminar($id,$fase,$i,$res);
                $activo=null;
            }
        } catch (Throwable $e) {
            logger()->warning('CROL lote sincrono interrumpido',['lote'=>$id,'tipo'=>get_class($e)]);
            if ($activo!==null) {
                $this->store->fallar($id,$activo[0],$activo[1],$activo[2]);
                $activo=null;
            } else throw $e;
            return $this->store->buscar($id);
        }
    }
}

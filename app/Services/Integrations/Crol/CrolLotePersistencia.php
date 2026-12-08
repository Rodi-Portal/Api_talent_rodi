<?php

declare(strict_types=1);
namespace App\Services\Integrations\Crol;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Database\QueryException;

/** Persistent checkpoints. No queue or HTTP calls inside database transactions. */
final class CrolLotePersistencia
{
    private const TABLE = 'integration_employee_batches';
    public function buscar(string $id, bool $lock = false): ?object
    {
        $q = DB::table(self::TABLE)->where('id',$id);
        return ($lock ? $q->lockForUpdate() : $q)->first();
    }
    public function documento(object $row): array
    {
        return json_decode(Crypt::decryptString($row->document),true,512,JSON_THROW_ON_ERROR);
    }
    private function guardar(object $row, array $doc, array $extra = []): void
    {
        DB::table(self::TABLE)->where('id',$row->id)->update($extra + ['document'=>Crypt::encryptString(json_encode($doc,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)),'updated_at'=>now()]);
    }
    public function crear(int $portal, int $cliente, int $admin, int $token, array $filas, array $cfg): object
    {
        $key = "$portal:$cliente";
        try {
            return DB::transaction(function () use ($key,$portal,$cliente,$admin,$token,$filas,$cfg) {
                $activo = DB::table(self::TABLE)->where('active_key',$key)->lockForUpdate()->first();
                if ($activo) {
                    // An expired or replaced preview cannot have sent writes.
                    if ($activo->state === 'listo' && ((int)$activo->admin_id === $admin || now()->gte($activo->expires_at))) {
                        $this->guardar($activo,$this->documento($activo),['state'=>'vencido','active_key'=>null]);
                    } else abort(409,'Ya existe un lote pendiente para esta empresa. Consulta su resultado.');
                }
                $id = (string)Str::uuid();
                $doc = ['filas'=>$filas,'config'=>$cfg];
                DB::table(self::TABLE)->insert(['id'=>$id,'portal_id'=>$portal,'client_id'=>$cliente,'admin_id'=>$admin,'token_id'=>$token,'active_key'=>$key,'state'=>'clasificando','cursor'=>0,'document'=>Crypt::encryptString(json_encode($doc,JSON_THROW_ON_ERROR)),'created_at'=>now(),'updated_at'=>now()]);
                return $this->buscar($id);
            });
        } catch (QueryException $e) {
            // Concurrent creation; unique key enforces one active batch per client.
            if (($e->errorInfo[0]??null)==='23000' && DB::table(self::TABLE)->where('active_key',$key)->exists()) abort(409,'Ya existe un lote pendiente para esta empresa.');
            throw $e;
        }
    }
    public function confirmar(string $id, int $portal, int $cliente, int $admin, int $token): object
    {
        return DB::transaction(function () use ($id,$portal,$cliente,$admin,$token) {
            $row = $this->buscar($id,true);
            $this->propietario($row,$portal,$cliente,$admin);
            // Repeated confirmation is idempotent, including a lost browser response.
            if (in_array($row->state,['procesando','finalizado','detenido'],true)) return $row;
            abort_unless($row->state==='listo' && $row->active_key && $row->expires_at && now()->lt($row->expires_at),409,'La revisión no está disponible o venció.');
            $doc=$this->documento($row);
            $i=CrolLoteReglas::siguiente($doc['filas'],'ejecucion',0);
            abort_if($i===null,409,'No hay empleados listos para procesar.');
            $this->guardar($row,$doc,['state'=>'procesando','cursor'=>$i,'token_id'=>$token]);
            $nuevo=$this->buscar($id);
            $nuevo->iniciar=true; // Only the request that committed the transition may execute.
            return $nuevo;
        });
    }
    public function propietario(?object $row,int $portal,int $cliente,int $admin): void
    {
        abort_unless($row && (int)$row->portal_id===$portal && (int)$row->client_id===$cliente && (int)$row->admin_id===$admin,404);
    }
    public function actual(int $portal,int $cliente,int $admin): ?object
    {
        return DB::table(self::TABLE)->where('portal_id',$portal)->where('client_id',$cliente)->where('admin_id',$admin)->orderByRaw('CASE WHEN active_key IS NULL THEN 1 ELSE 0 END')->orderByDesc('created_at')->orderByDesc('id')->first();
    }
    public function publico(object $row): array
    {
        $doc=$this->documento($row);
        $estado=$row->state==='listo' && $row->expires_at && now()->gte($row->expires_at)?'vencido':$row->state;
        return ['id'=>$row->id,'estado'=>$estado,'total'=>count($doc['filas']),'vence'=>$row->expires_at,'filas'=>array_map([CrolLoteReglas::class,'publico'],$doc['filas'])];
    }
    private function esperado(?object $row,string $fase,int $i): bool
    {
        return $row && (int)$row->cursor===$i && $row->state===match($fase){'clasificar'=>'clasificando','revision'=>'revisando','ejecucion'=>'procesando',default=>'invalido'};
    }
    public function reclamar(string $id,string $fase,int $i): ?array
    {
        return DB::transaction(function () use ($id,$fase,$i) {
            $row=$this->buscar($id,true);
            if (!$this->esperado($row,$fase,$i)) return null;
            $doc=$this->documento($row);
            if ($fase==='clasificar') {
                if (!empty($doc['clasificando'])) return null;
                $doc['clasificando']=true;
            } else {
                if (!isset($doc['filas'][$i]) || !CrolLoteReglas::pendiente($fase,$doc['filas'][$i])) return null;
                $doc['filas'][$i]['estado']=$fase==='revision'?'revisando':'enviando';
            }
            $this->guardar($row,$doc);
            return [$row,$doc];
        });
    }
    public function terminar(string $id,string $fase,int $i,array $resultado): void
    {
        DB::transaction(function () use ($id,$fase,$i,$resultado) {
            $row=$this->buscar($id,true);
            if (!$this->esperado($row,$fase,$i)) return;
            $doc=$this->documento($row);
            if ($fase==='clasificar') {
                if (empty($doc['clasificando'])) return;
                $doc=$resultado; unset($doc['clasificando']); $siguienteFase='revision'; $desde=0;
            } else {
                if (($doc['filas'][$i]['estado']??null)!==($fase==='revision'?'revisando':'enviando')) return;
                $doc['filas'][$i]=$resultado;
                if ($resultado['estado']==='incierto') {
                    $doc['filas']=CrolLoteReglas::detener($doc['filas'],$i,true);
                    // Keep active key until the uncertain operation is reconciled; never silently release it.
                    $this->guardar($row,$doc,['state'=>'detenido']); return;
                }
                $siguienteFase=$fase; $desde=$i+1;
            }
            $n=CrolLoteReglas::siguiente($doc['filas'],$siguienteFase,$desde);
            if ($n===null) {
                $listo=$siguienteFase==='revision' && CrolLoteReglas::siguiente($doc['filas'],'ejecucion',0)!==null;
                $this->guardar($row,$doc,$listo?['state'=>'listo','expires_at'=>now()->addMinutes(10)]:['state'=>'finalizado','active_key'=>null]);
                return;
            }
            $this->guardar($row,$doc,['state'=>$siguienteFase==='revision'?'revisando':'procesando','cursor'=>$n]);
        });
    }
    public function fallar(string $id,string $fase,int $i,bool $puedeHaberEscrito): void
    {
        DB::transaction(function () use ($id,$fase,$i,$puedeHaberEscrito) {
            $row=$this->buscar($id,true);
            if (!$this->esperado($row,$fase,$i)) return;
            $doc=$this->documento($row);
            $incierto=$fase==='ejecucion' && $puedeHaberEscrito && ($doc['filas'][$i]['estado']??null)==='enviando';
            $doc['filas']=CrolLoteReglas::detener($doc['filas'],$i,$incierto);
            if (isset($doc['filas'][$i])) $doc['filas'][$i]['mensajes'][]=$incierto?'Resultado pendiente de verificación. No se reenviará.':'El proceso se interrumpió antes de confirmar este empleado.';
            $this->guardar($row,$doc,['state'=>'detenido','active_key'=>$incierto?$row->active_key:null]);
        });
    }
}

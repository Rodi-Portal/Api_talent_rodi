<?php

declare(strict_types=1);
namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use App\Models\ClienteTalent;
use App\Services\Integrations\Crol\CrolLoteOperaciones;
use App\Services\Integrations\Crol\CrolLotePersistencia;
use App\Services\Integrations\Crol\CrolLoteSincrono;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

final class CrolEmpleadosLoteController extends Controller
{
    public function __construct(private CrolLotePersistencia $store,private CrolLoteOperaciones $ops,private CrolLoteSincrono $runner) {}
    private function admin(Request $r,int $cliente): AdministradorAuth
    {
        $a=$r->user();
        abort_unless($a instanceof AdministradorAuth && $a->tokenCan('admin:session') && (int)($a->currentAccessToken()?->id??0)>0,403);
        $this->ops->autorizar($a,$cliente);
        return $a;
    }
    private function salida(?object $row,int $status=200): JsonResponse
    {
        return response()->json(['status'=>true,'data'=>$row?$this->store->publico($row):null],$status)->header('Cache-Control','private, no-store');
    }
    public function vistaPrevia(Request $r): JsonResponse
    {
        $v=$r->validate(['id_cliente'=>'required|integer|min:1','empleados'=>'required|array|min:1|max:20','empleados.*.empleado_id'=>'required|integer|min:1|distinct','empleados.*.tipo'=>'required|in:alta,sync','empleados.*.crol_id'=>'nullable|integer|min:1','grupo_nomina_id'=>'nullable|integer|min:1','metodo_pago_id'=>'nullable|integer|min:1']);
        $c=(int)$v['id_cliente'];$a=$this->admin($r,$c);
        abort_unless(array_is_list($v['empleados']),422);
        $filas=[];$altas=false;
        foreach($v['empleados'] as $e) {
            $sync=$e['tipo']==='sync';
            abort_if($sync && empty($e['crol_id']),422,'Falta la vinculación del empleado.');
            $altas=$altas||!$sync;
            $filas[]=['id'=>(int)$e['empleado_id'],'tipo'=>$e['tipo'],'crol_id'=>$sync?(int)$e['crol_id']:null,'estado'=>'pendiente','mensajes'=>[]];
        }
        $cfg=[];
        if($altas) {
            // Incomplete selections can still be reviewed. Missing configuration blocks any eligible alta, never creates one.
            $sucursal=(int)ClienteTalent::query()->where('id',$c)->where('id_portal',(int)$a->id_portal)->value('crol_sucursal_nomina_id');
            $cfg=['grupo_nomina_id'=>(int)($v['grupo_nomina_id']??0),'metodo_pago_id'=>(int)($v['metodo_pago_id']??0),'sucursal_nomina_id'=>$sucursal];
        }
        $row=$this->store->crear((int)$a->id_portal,$c,(int)$a->id,(int)$a->currentAccessToken()->id,$filas,$cfg);
        return $this->salida($this->runner->ejecutar($row));
    }
    public function procesar(Request $r): JsonResponse
    {
        $v=$r->validate(['id_cliente'=>'required|integer|min:1','lote_id'=>'required|uuid','confirmar'=>'required|accepted']);
        $c=(int)$v['id_cliente'];$a=$this->admin($r,$c);
        $row=$this->store->confirmar($v['lote_id'],(int)$a->id_portal,$c,(int)$a->id,(int)$a->currentAccessToken()->id);
        if (!empty($row->iniciar)) $row=$this->runner->ejecutar($row);
        return $this->salida($row,$row->state==='procesando'?202:200);
    }
    public function actual(Request $r): JsonResponse
    {
        $c=(int)$r->validate(['id_cliente'=>'required|integer|min:1'])['id_cliente'];$a=$this->admin($r,$c);
        return $this->salida($this->store->actual((int)$a->id_portal,$c,(int)$a->id));
    }
    public function show(Request $r,string $id): JsonResponse
    {
        $c=(int)$r->validate(['id_cliente'=>'required|integer|min:1'])['id_cliente'];$a=$this->admin($r,$c);$row=$this->store->buscar($id);
        $this->store->propietario($row,(int)$a->id_portal,$c,(int)$a->id);
        return $this->salida($row);
    }
}

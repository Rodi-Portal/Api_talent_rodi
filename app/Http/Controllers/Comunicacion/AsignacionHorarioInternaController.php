<?php
namespace App\Http\Controllers\Comunicacion;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use App\Services\Asistencia\AsignacionHorarioInternaService;
use App\Services\Auth\PermissionService;
use Illuminate\Http\Request;

final class AsignacionHorarioInternaController extends Controller
{
    public function __construct(private AsignacionHorarioInternaService $service, private PermissionService $permissions) {}
    private function admin(Request $request): AdministradorAuth
    { $admin=$request->user();abort_unless($admin instanceof AdministradorAuth,403);return $admin; }
    public function index(Request $request)
    {
        $admin=$this->admin($request);
        $v=$request->validate(['id_cliente'=>'required|integer|min:1','fecha'=>'required|date_format:Y-m-d','pagina'=>'sometimes|integer|between:1,10000','q'=>'nullable|string|max:100']);
        return response()->json(['ok'=>true,'data'=>$this->service->consultar($admin,(int)$v['id_cliente'],$v['fecha'],(int)($v['pagina']??1),$v['q']??''),'puede_asignar'=>$this->permissions->canAdminGlobal((int)$admin->id,(int)$admin->id_rol,'comunicacion.politicas_asistencia.editar')]);
    }
    public function historial(Request $request)
    {
        $admin=$this->admin($request);
        $v=$request->validate(['id_cliente'=>'required|integer|min:1','desde'=>'nullable|date_format:Y-m-d','hasta'=>'nullable|date_format:Y-m-d','pagina'=>'sometimes|integer|between:1,10000','q'=>'nullable|string|max:100']);
        return response()->json(['ok'=>true,'data'=>$this->service->historial($admin,(int)$v['id_cliente'],$v['desde']??null,$v['hasta']??null,(int)($v['pagina']??1),$v['q']??'')]);
    }
    public function store(Request $request)
    {
        $admin=$this->admin($request);
        $v=$request->validate(['id_cliente'=>'required|integer|min:1','id_horario'=>'required|integer|min:1','modo'=>'required|in:normal,programada,historica','alcance'=>'required|in:sucursal,empleados','empleados'=>'sometimes|array|max:500','empleados.*'=>'integer|min:1|distinct','vigente_desde'=>'nullable|date_format:Y-m-d','vigente_hasta'=>'nullable|date_format:Y-m-d','confirmar_historico'=>'sometimes|boolean']);
        return response()->json(['ok'=>true,'data'=>$this->service->asignar($admin,$v,$request)],201);
    }
}

<?php

namespace App\Http\Controllers\Comunicacion;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use App\Services\Asistencia\CentroAsistenciaInterna;
use App\Services\Auth\AdminClientScopeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CentroAsistenciaInternaController extends Controller
{
    public function index(Request $request, AdminClientScopeService $scope, CentroAsistenciaInterna $centro)
    {
        $admin=$request->user('sanctum');
        abort_unless($admin instanceof AdministradorAuth,403);
        $v=$request->validate(['id_cliente'=>'required|integer|min:1','id_empleado'=>'nullable|integer|min:1','desde'=>'required|date_format:Y-m-d','hasta'=>'required|date_format:Y-m-d','pagina'=>'nullable|integer|min:1|max:10000']);
        $portal=(int)$admin->id_portal; $cliente=(int)$v['id_cliente'];
        $scope->authorizeRequestedClients($admin,[$cliente]);
        abort_unless(DB::connection('portal_main')->table('cliente')->where('id_portal',$portal)->where('id',$cliente)->exists(),403);
        return response()->json($centro->consultar($portal,$cliente,$v['desde'],$v['hasta'],(int)($v['pagina']??1),isset($v['id_empleado'])?(int)$v['id_empleado']:null));
    }
}

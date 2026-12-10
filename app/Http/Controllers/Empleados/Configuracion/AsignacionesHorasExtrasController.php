<?php
namespace App\Http\Controllers\Empleados\Configuracion;

use App\Http\Controllers\Controller;
use App\Services\Empleados\Configuracion\AsignacionesHorasExtrasService;
use Illuminate\Http\Request;

class AsignacionesHorasExtrasController extends Controller
{
    public function __construct(private AsignacionesHorasExtrasService $service) {}
    public function show(Request $request) { return response()->json(['success'=>true,'data'=>$this->service->vigente($request)]); }
    public function listado(Request $request) { return response()->json(['success'=>true,'data'=>$this->service->listado($request)]); }
    public function store(Request $request) { return response()->json(['success'=>true,'data'=>$this->service->asignar($request)]); }
}

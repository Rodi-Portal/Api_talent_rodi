<?php
namespace App\Http\Controllers\Empleados\Configuracion;

use App\Http\Controllers\Controller;
use App\Services\Empleados\Configuracion\ContextoConfiguracionService;
use App\Services\Empleados\Configuracion\SincronizacionVacacionesService;
use Illuminate\Http\Request;

class SincronizacionVacacionesController extends Controller
{
    public function __construct(private ContextoConfiguracionService $context, private SincronizacionVacacionesService $service) {}
    public function index(Request $request) { return response()->json(['success'=>true,'data'=>$this->service->index($this->context->resolve($request))]); }
    public function approve(Request $request) {
        $ctx = $this->context->resolve($request);
        $data = $request->validate(['version'=>['required','integer','min:1'], 'items'=>['required','array','min:1','max:100'],
            'items.*.id_empleado'=>['required','integer','min:1','distinct'], 'items.*.snapshot'=>['required','regex:/^[a-f0-9]{64}$/'],
            'items.*.decision'=>['required','in:recognize,adjust'], 'items.*.saldo_final'=>['nullable','integer','min:0','max:2147483647'],
            'items.*.motivo'=>['nullable','string','max:500'], 'items.*.fecha_renovacion'=>['nullable','date_format:Y-m-d'], 'items.*.fecha_legacy_guardar_confirmada'=>['sometimes','boolean']]);
        return response()->json(['success'=>true,'data'=>$this->service->approve($request,$ctx,$data)]);
    }
    public function history(Request $request) {
        $ctx = $this->context->resolve($request);
        $data = $request->validate(['page'=>['sometimes','integer','min:1','max:100000']]);
        return response()->json(['success'=>true,'data'=>$this->service->history($ctx,(int)($data['page'] ?? 1))]);
    }
}

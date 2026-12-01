<?php
namespace App\Http\Controllers\Empleados\Configuracion;

use App\Http\Controllers\Controller;
use App\Services\Empleados\Configuracion\ContextoConfiguracionService;
use App\Services\Empleados\Configuracion\VacacionesService;
use Illuminate\Http\Request;

class VacacionesController extends Controller
{
    public function __construct(private ContextoConfiguracionService $context, private VacacionesService $service) {}

    public function show(Request $request)
    {
        return response()->json(['success' => true, 'data' => $this->service->get($this->context->resolve($request))]);
    }

    public function update(Request $request)
    {
        $ctx = $this->context->resolve($request);
        $data = $request->validate([
            'pais' => ['present', 'nullable', 'regex:/^[A-Za-z]{2}$/'],
            'auto_renewal_enabled' => ['required', 'boolean'],
            'dias_adicionales' => ['required', 'integer', 'min:0', 'max:65535'],
            'version' => ['required', 'integer', 'min:0', 'max:4294967294'],
        ]);
        return response()->json(['success' => true, 'data' => $this->service->save($request, $ctx, $data)]);
    }
}

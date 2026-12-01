<?php
namespace App\Http\Controllers\Empleados\Configuracion;

use App\Http\Controllers\Controller;
use App\Services\Empleados\Configuracion\ContextoConfiguracionService;
use App\Services\Empleados\Configuracion\FestivosService;
use Illuminate\Http\Request;

class FestivosController extends Controller
{
    public function __construct(private ContextoConfiguracionService $context, private FestivosService $service) {}

    private function listing(Request $request, bool $catalog)
    {
        $ctx = $this->context->resolve($request);
        $data = $request->validate(['anio' => ['required', 'integer', 'between:1900,9999']]);
        return response()->json(['success' => true, 'data' => $this->service->list($ctx, (int) $data['anio'], $catalog)]);
    }
    public function index(Request $request) { return $this->listing($request, false); }
    public function catalogo(Request $request) { return $this->listing($request, true); }

    public function store(Request $request)
    {
        $ctx = $this->context->resolve($request);
        $data = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:9999-12-31'],
            'nombre' => ['required', 'string', 'max:120'], 'es_laborado' => ['sometimes', 'boolean'],
        ]);
        return response()->json(['success' => true, 'data' => $this->service->create($request, $ctx, $data)]);
    }

    public function importar(Request $request)
    {
        $ctx = $this->context->resolve($request);
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:366'], 'ids.*' => ['required', 'integer', 'min:1', 'distinct']]);
        return response()->json(['success' => true, 'data' => $this->service->import($request, $ctx, $data['ids'])]);
    }

    public function update(Request $request, int $id)
    {
        $ctx = $this->context->resolve($request);
        $data = $request->validate(['es_laborado' => ['required', 'boolean']]);
        return response()->json(['success' => true, 'data' => $this->service->update($request, $ctx, $id, (bool) $data['es_laborado'])]);
    }

    public function destroy(Request $request, int $id)
    {
        return response()->json(['success' => true, 'data' => $this->service->update($request, $this->context->resolve($request), $id, null)]);
    }
}

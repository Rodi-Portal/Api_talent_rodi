<?php
namespace App\Http\Controllers\Empleados\Configuracion;

use App\Http\Controllers\Controller;
use App\Services\Empleados\Configuracion\PoliticasHorasExtrasService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class PoliticasHorasExtrasController extends Controller
{
    public function __construct(private PoliticasHorasExtrasService $service) {}

    public function index(Request $request)
    {
        $today = Carbon::now('America/Mexico_City')->toDateString();
        $current = collect($this->service->listar($request, $today))->keyBy('codigo');
        $latest = $this->service->listar($request, '9999-12-31');
        return response()->json(['success' => true, 'data' => [
            'fecha_actual' => $today,
            'politicas' => array_map(fn ($row) => [
                'ultima' => $row, 'vigente' => $current->get($row['codigo']),
            ], $latest),
        ]]);
    }

    public function history(Request $request, string $codigo)
    {
        return response()->json(['success' => true, 'data' => $this->service->historial($request, $codigo)]);
    }

    private function fields(Request $request): array
    {
        return $request->only(['nombre', 'vigente_desde', 'modo', 'requiere_autorizacion',
            'max_minutos_dia', 'max_minutos_semana', 'max_minutos_mes', 'max_dias_semana']);
    }

    public function store(Request $request)
    {
        return response()->json(['success' => true, 'data' => $this->service->crear($request, $this->fields($request))], 201);
    }

    public function version(Request $request, string $codigo)
    {
        $data = $request->validate(['id_anterior' => 'required|integer|min:1']);
        return response()->json(['success' => true, 'data' => $this->service->versionar($request, $codigo, (int) $data['id_anterior'], $this->fields($request))], 201);
    }
}

<?php

namespace App\Services\Empleados\Configuracion;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Catalogo de reglas, no calcula ni modifica asistencia o remuneraciones. */
class PoliticasHorasExtrasService
{
    public function __construct(private ContextoConfiguracionService $context) {}

    private function scoped(array $ctx)
    {
        return DB::connection('portal_main')->table('politicas_horas_extras')
            ->where('id_portal', $ctx['portal'])->where('id_cliente', $ctx['client']);
    }

    public function listar(Request $request, string $fecha): array
    {
        $ctx = $this->context->resolve($request);
        Validator::make(['fecha' => $fecha], ['fecha' => 'required|date_format:Y-m-d'])->validate();
        $latest = $this->scoped($ctx)->where('vigente_desde', '<=', $fecha)
            ->selectRaw('codigo, MAX(vigente_desde) AS ultima')->groupBy('codigo');
        return $this->scoped($ctx)->joinSub($latest, 'v', function ($join) {
            $join->on('politicas_horas_extras.codigo', '=', 'v.codigo')
                ->on('politicas_horas_extras.vigente_desde', '=', 'v.ultima');
        })->select('politicas_horas_extras.*')->orderBy('nombre')->get()
            ->map(fn ($row) => (array) $row)->all();
    }

    public function historial(Request $request, string $codigo): array
    {
        $ctx = $this->context->resolve($request);
        return $this->scoped($ctx)->where('codigo', $codigo)->orderBy('vigente_desde')
            ->get()->map(fn ($row) => (array) $row)->all();
    }

    public static function validar(array $input): array
    {
        $data = Validator::make($input, [
            'nombre' => 'required|string|max:120',
            'vigente_desde' => 'required|date_format:Y-m-d',
            'modo' => 'required|in:no_permitir,manual',
            'requiere_autorizacion' => 'required|boolean',
            'max_minutos_dia' => 'present|nullable|integer|min:1|max:1440',
            'max_minutos_semana' => 'present|nullable|integer|min:1|max:10080',
            'max_minutos_mes' => 'sometimes|nullable|integer|min:1|max:44640',
            'max_dias_semana' => 'present|nullable|integer|min:1|max:7',
        ])->validate();
        $data['nombre'] = trim($data['nombre']);
        $data['requiere_autorizacion'] = (int) $data['requiere_autorizacion'];
        foreach (['max_minutos_dia','max_minutos_semana','max_minutos_mes','max_dias_semana'] as $key) {
            if (!array_key_exists($key, $data)) continue;
            $data[$key] = $data[$key] === null ? null : (int) $data[$key];
        }
        if ($data['nombre'] === '') {
            throw ValidationException::withMessages(['nombre' => 'El nombre es obligatorio.']);
        }
        if ($data['modo'] === 'no_permitir' && ( $data['max_minutos_dia'] !== null || $data['max_minutos_semana'] !== null || ($data['max_minutos_mes'] ?? null) !== null || $data['max_dias_semana'] !== null)) {
            throw ValidationException::withMessages(['modo' => 'Sin horas extras autorizables: no configures limites.']);
        }
        if (!$data['requiere_autorizacion']) {
            throw ValidationException::withMessages(['requiere_autorizacion' => 'Toda hora extra requiere autorizacion de un responsable.']);
        }
        if ($data['max_minutos_dia'] !== null && $data['max_minutos_semana'] !== null && $data['max_minutos_dia'] > $data['max_minutos_semana']) {
            throw ValidationException::withMessages(['max_minutos_dia' => 'El limite diario no puede superar el semanal.']);
        }
        return $data;
    }

    public function crear(Request $request, array $input): array
    {
        $ctx = $this->context->resolve($request);
        $data = self::validar($input) + ['max_minutos_mes' => null];
        $hoy = Carbon::now('America/Mexico_City')->toDateString();
        if ($data['vigente_desde'] < $hoy) {
            throw ValidationException::withMessages(['vigente_desde' => 'No se permiten altas retroactivas.']);
        }
        return DB::connection('portal_main')->transaction(function () use ($request, $ctx, $data) {
            $this->context->lockClient($ctx);
            if ($this->scoped($ctx)->where('nombre', $data['nombre'])->exists()) {
                throw ValidationException::withMessages(['nombre' => 'Ya existe una politica con este nombre.']);
            }
            return $this->insertar($request, $ctx, (string) Str::uuid(), $data, null);
        });
    }

    public function versionar(Request $request, string $codigo, int $idAnterior, array $input): array
    {
        $ctx = $this->context->resolve($request);
        $data = self::validar($input);
        $manana = Carbon::now('America/Mexico_City')->addDay()->toDateString();
        if ($data['vigente_desde'] < $manana) {
            throw ValidationException::withMessages(['vigente_desde' => 'La nueva version debe comenzar desde manana.']);
        }
        return DB::connection('portal_main')->transaction(function () use ($request, $ctx, $codigo, $idAnterior, $data) {
            $this->context->lockClient($ctx);
            $prev = $this->scoped($ctx)->where('codigo', $codigo)->orderByDesc('vigente_desde')->lockForUpdate()->first();
            if (!$prev || (int) $prev->id !== $idAnterior) {
                throw ValidationException::withMessages(['version' => 'La version no esta disponible o ha cambiado.']);
            }
            if ($data['vigente_desde'] <= $prev->vigente_desde || $data['nombre'] !== $prev->nombre) {
                throw ValidationException::withMessages(['version' => 'Conserva el nombre y elige una fecha posterior a la ultima version.']);
            }
            // Clientes anteriores que omiten el campo no deben perder su limite mensual.
            $data += ['max_minutos_mes' => $data['modo'] === 'no_permitir' ? null : $prev->max_minutos_mes];
            return $this->insertar($request, $ctx, $codigo, $data, (array) $prev);
        });
    }

    private function insertar(Request $request, array $ctx, string $codigo, array $data, ?array $before): array
    {
        $row = $data + ['codigo' => $codigo, 'id_portal' => $ctx['portal'], 'id_cliente' => $ctx['client'], 'created_at' => $this->context->now()];
        $id = DB::connection('portal_main')->table('politicas_horas_extras')->insertGetId($row);
        $after = (array) $this->scoped($ctx)->where('id', $id)->first();
        $this->context->audit($request, $ctx, 'empleados', 'politicas_horas_extras', (int) $id,
            $before === null ? 'crear' : 'versionar', $before, $after, true);
        return $after;
    }
}

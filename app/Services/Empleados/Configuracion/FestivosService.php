<?php
namespace App\Services\Empleados\Configuracion;

use App\Models\FestivoCatalogo;
use App\Models\FestivoCliente;
use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class FestivosService
{
    public function __construct(private ContextoConfiguracionService $context) {}

    private function assignments(array $ctx)
    {
        return FestivoCliente::query()->where('id_portal', $ctx['portal'])->where('id_cliente', $ctx['client']);
    }

    public function list(array $ctx, int $year, bool $catalog): array
    {
        $q = DB::connection('portal_main')->table('festivos_catalogo as f')
            ->leftJoin('festivos_cliente as a', function ($join) use ($ctx) {
                $join->on('a.id_festivo', '=', 'f.id')->on('a.id_portal', '=', 'f.id_portal')
                    ->where('a.id_cliente', '=', $ctx['client']);
            })->where('f.id_portal', $ctx['portal'])
            ->whereBetween('f.fecha', [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)]);
        if (!$catalog) {
            $q->where('a.activo', 1);
        }
        return $q->select('f.id as id_festivo', 'f.fecha', 'f.nombre', 'a.id as id_asignacion', 'a.activo', 'a.es_laborado')
            ->orderBy('f.fecha')->get()->map(fn ($r) => [
                'id' => $r->id_asignacion === null ? null : (int) $r->id_asignacion,
                'id_festivo' => (int) $r->id_festivo, 'fecha' => $r->fecha, 'nombre' => $r->nombre,
                'asignado' => (bool) $r->activo, 'es_laborado' => $r->es_laborado === null ? false : (bool) $r->es_laborado,
            ])->all();
    }

    private function assign(Request $request, array $ctx, FestivoCatalogo $holiday, bool $worked): array
    {
        $assignment = $this->assignments($ctx)->where('id_festivo', $holiday->id)->lockForUpdate()->first();
        if ($assignment?->activo) {
            return ['id' => (int) $assignment->id, 'id_festivo' => (int) $holiday->id, 'resultado' => 'ya_asignado'];
        }
        $before = $assignment?->getAttributes();
        $isNew = !$assignment;
        $assignment ??= new FestivoCliente();
        $now = $this->context->now();
        $assignment->timestamps = false;
        $assignment->forceFill([
            'id_portal' => $ctx['portal'], 'id_cliente' => $ctx['client'], 'id_festivo' => $holiday->id,
            'activo' => true, 'es_laborado' => $worked, 'id_usuario_edicion' => $ctx['actor'], 'updated_at' => $now,
        ]);
        if ($isNew) {
            $assignment->forceFill(['id_usuario_creacion' => $ctx['actor'], 'created_at' => $now]);
        }
        $assignment->save();
        $this->context->audit($request, $ctx, 'festivos', 'festivos_cliente', (int) $assignment->id,
            $isNew ? 'festivo_asignado' : 'festivo_reactivado', $before, $assignment->getAttributes());
        return ['id' => (int) $assignment->id, 'id_festivo' => (int) $holiday->id, 'resultado' => $isNew ? 'asignado' : 'reactivado'];
    }

    public function create(Request $request, array $ctx, array $data): array
    {
        return DB::connection('portal_main')->transaction(function () use ($request, $ctx, $data) {
            $this->context->lockClient($ctx);
            $now = $this->context->now();
            $name = trim($data['nombre']);
            if ($name === '') {
                throw \Illuminate\Validation\ValidationException::withMessages(['nombre' => 'El nombre es obligatorio.']);
            }
            // Only tolerate duplicate-key errors; never silently ignore other database errors.
            $db = DB::connection('portal_main');
            $inserted = false;
            try {
                $db->table('festivos_catalogo')->insert([
                    'id_portal' => $ctx['portal'], 'fecha' => $data['fecha'], 'nombre' => $name,
                    'id_usuario_creacion' => $ctx['actor'], 'id_usuario_edicion' => $ctx['actor'],
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $inserted = true;
            } catch (QueryException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                    throw $e;
                }
            }
            $holiday = FestivoCatalogo::query()->where('id_portal', $ctx['portal'])->where('fecha', $data['fecha'])->lockForUpdate()->first();
            if (!$holiday) {
                abort(500, 'No se pudo registrar el festivo.');
            }
            if ($holiday->nombre !== $name) {
                abort(409, 'Ya existe un festivo en esa fecha. Selecciónalo desde el catálogo.');
            }
            if ($inserted) {
                $this->context->audit($request, $ctx, 'festivos', 'festivos_catalogo', (int) $holiday->id,
                    'festivo_catalogo_creado', null, $holiday->getAttributes());
            }
            return $this->assign($request, $ctx, $holiday, (bool) ($data['es_laborado'] ?? false));
        });
    }

    public function import(Request $request, array $ctx, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        return DB::connection('portal_main')->transaction(function () use ($request, $ctx, $ids) {
            $this->context->lockClient($ctx);
            $holidays = FestivoCatalogo::query()->where('id_portal', $ctx['portal'])->whereIn('id', $ids)
                ->orderBy('id')->lockForUpdate()->get();
            if ($holidays->count() !== count($ids)) {
                abort(404, 'Uno o más festivos no están disponibles en el portal.');
            }
            $results = [];
            foreach ($holidays as $holiday) {
                $results[] = $this->assign($request, $ctx, $holiday, false);
            }
            return $results;
        });
    }

    public function update(Request $request, array $ctx, int $id, ?bool $worked): array
    {
        return DB::connection('portal_main')->transaction(function () use ($request, $ctx, $id, $worked) {
            $this->context->lockClient($ctx);
            $assignment = $this->assignments($ctx)->whereKey($id)->lockForUpdate()->firstOrFail();
            $before = $assignment->getAttributes();
            if ($worked !== null && !$assignment->activo) {
                abort(409, 'La asignación está inactiva. Vuelve a importarla.');
            }
            if (($worked === null && !$assignment->activo) || ($worked !== null && $worked === $assignment->es_laborado)) {
                return ['id' => $id, 'activo' => $assignment->activo, 'es_laborado' => $assignment->es_laborado];
            }
            $assignment->timestamps = false;
            $assignment->forceFill($worked === null ? ['activo' => false] : ['es_laborado' => $worked]);
            $assignment->forceFill(['id_usuario_edicion' => $ctx['actor'], 'updated_at' => $this->context->now()]);
            $assignment->save();
            $this->context->audit($request, $ctx, 'festivos', 'festivos_cliente', $id,
                $worked === null ? 'festivo_retirado' : 'festivo_asignacion_actualizada', $before, $assignment->getAttributes());
            return ['id' => $id, 'activo' => $assignment->activo, 'es_laborado' => $assignment->es_laborado];
        });
    }
}

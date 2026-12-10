<?php

namespace App\Services\Empleados;

use App\Models\Auth\AdministradorAuth;
use App\Models\Empleado;
use App\Models\LaboralesEmpleado;
use App\Services\Auditoria\AuditoriaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LaboralesEscrituraService
{
    public function __construct(private AuditoriaService $auditoria) {}

    // Los controladores autorizan el cliente antes de invocar el servicio.
    // El bloqueo del empleado serializa las altas y ediciones por estas rutas.
    public function guardar(AdministradorAuth $admin, int $employeeId, int $clientId,
        array $values, string $origen, string $modo, Request $request): LaboralesEmpleado
    {
        abort_unless(in_array($modo, ['crear', 'actualizar', 'guardar'], true), 422);
        abort_unless(in_array($origen, ['individual', 'masiva'], true), 422);
        unset($values['id_empleado']);
        if (array_key_exists('horas_semana', $values)) {
            $values['horas_semana'] = HorasSemanales::normalizar($values['horas_semana']);
        }
        return DB::connection('portal_main')->transaction(function () use ($admin, $employeeId, $clientId, $values, $origen, $modo, $request) {
            $empleado = Empleado::query()->where('id', $employeeId)
                ->where('id_portal', (int) $admin->id_portal)
                ->where('id_cliente', $clientId)->lockForUpdate()->firstOrFail();
            if ($origen === 'masiva') {
                abort_unless((int) $empleado->status === 1 && (int) $empleado->eliminado === 0, 409);
            }
            $rows = LaboralesEmpleado::query()->where('id_empleado', $employeeId)
                ->orderBy('id')->lockForUpdate()->limit(2)->get();
            abort_if($rows->count() > 1, 409, 'Existen datos laborales duplicados.');
            $row = $rows->first();
            abort_if($row && $modo === 'crear', 409, 'El empleado ya tiene datos laborales.');
            abort_if(!$row && $modo === 'actualizar', 404, 'No hay datos laborales para actualizar.');
            $creado = !$row;
            $row = $row ?? new LaboralesEmpleado(['id_empleado' => $employeeId]);
            $campos = array_values(array_diff($row->getFillable(), ['id_empleado']));
            abort_if(array_diff(array_keys($values), $campos) !== [], 422, 'Campos laborales no permitidos.');
            $antes = $creado ? [] : $this->snapshot($row, $campos);
            $row->fill($values);
            if (!$creado && !$row->isDirty()) {
                return $row;
            }
            if (!$row->saveOrFail()) {
                throw new \RuntimeException('No se pudo guardar el registro laboral.');
            }
            $row->refresh();
            $despues = $this->snapshot($row, $campos);
            [$anterior, $nuevo] = self::diferencias($antes, $despues, $creado);
            if ($creado || $nuevo !== []) {
                // No se inventa una fecha de vigencia contractual para cambios legacy.
                $this->auditoria->registrarObligatorio([
                    'id_portal' => (int) $admin->id_portal,
                    'id_cliente' => $clientId,
                    'actor_tipo' => 'administrador', 'actor_id' => (int) $admin->id,
                    'actor_nombre' => $admin->nombre,
                    'modulo' => 'empleados', 'entidad_tipo' => 'laborales_empleado',
                    'entidad_id' => $employeeId,
                    'accion' => $creado ? 'crear' : 'actualizar',
                    'descripcion' => 'Actualización de condiciones laborales',
                    'datos_anteriores' => $creado ? null : $anterior,
                    'datos_nuevos' => $nuevo,
                    'metadatos' => ['origen' => $origen, 'id_laboral' => (int) $row->id,
                        'fecha_vigencia' => null],
                ], $request);
            }
            return $row;
        });
    }

    private function snapshot(LaboralesEmpleado $row, array $campos): array
    {
        $out = array_intersect_key($row->getRawOriginal(), array_flip($campos));
        if (array_key_exists('dias_descanso', $out)) {
            $dias = $row->dias_descanso;
            sort($dias, SORT_STRING);
            $out['dias_descanso'] = $dias;
        }
        return $out;
    }

    public static function diferencias(array $antes, array $despues, bool $creado = false): array
    {
        if ($creado) {
            return [[], $despues];
        }
        $old = $new = [];
        foreach ($despues as $key => $value) {
            if (!array_key_exists($key, $antes) || $antes[$key] !== $value) {
                $old[$key] = $antes[$key] ?? null;
                $new[$key] = $value;
            }
        }
        return [$old, $new];
    }
}

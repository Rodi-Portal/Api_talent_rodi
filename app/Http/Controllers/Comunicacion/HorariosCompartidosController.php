<?php

namespace App\Http\Controllers\Comunicacion;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Comunicacion360\Checador\ChecadorHorarioPlantillaController;
use App\Services\Auth\PermissionService;
use Illuminate\Http\Request;
use App\Models\Auth\AdministradorAuth;
use App\Models\Comunicacion360\Checador\ChecadorHorarioPlantilla;
use App\Services\Auth\AdminClientScopeService;
use App\Services\Auditoria\AuditoriaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Acceso administrativo de Interna al catálogo común. */
class HorariosCompartidosController extends Controller
{
    public function __construct(
        private ChecadorHorarioPlantillaController $catalogo,
        private PermissionService $permissions
    ) {}

    public function index(Request $request)
    {
        $response = $this->catalogo->index($request);
        $data = $response->getData(true);
        $admin = $request->user();
        $data['puede_crear'] = $this->permissions->canAdminGlobal(
            (int) $admin->id, (int) $admin->id_rol, 'comunicacion.politicas_asistencia.crear'
        );
        $data['puede_editar'] = $this->permissions->canAdminGlobal(
            (int) $admin->id, (int) $admin->id_rol, 'comunicacion.politicas_asistencia.editar'
        );
        $data['puede_versionar'] = $data['puede_crear'] && $data['puede_editar'];
        return response()->json($data, $response->getStatusCode());
    }

    public function impacto(Request $request, int $id)
    {
        return $this->catalogo->impacto($request, $id);
    }

    public function update(Request $request, int $id)
    {
        $request->validate(['id_cliente' => ['required', 'integer', 'min:1']]);
        $request->attributes->set('horario_modulo', 'comunicacion');
        return $this->catalogo->update($request, $id);
    }

    /** Crear una versión independiente. No modifica ni desactiva la original. */
    public function versionar(Request $request, int $id, AdminClientScopeService $scope, AuditoriaService $audit)
    {
        $admin = $request->user();
        abort_unless($admin instanceof AdministradorAuth, 403);
        $v = $request->validate(['id_cliente' => 'required|integer|min:1', 'nombre' => 'required|string|max:150']);
        $portal = (int) $admin->id_portal;
        $cliente = (int) $v['id_cliente'];
        $scope->authorizeRequestedClients($admin, [$cliente]);
        return DB::connection('portal_main')->transaction(function () use ($request, $id, $admin, $portal, $cliente, $v, $audit) {
            $original = ChecadorHorarioPlantilla::query()->where('id_portal', $portal)->where('id_cliente', $cliente)->whereKey($id)->lockForUpdate()->firstOrFail();
            $detalles = $original->detalles()->lockForUpdate()->get();
            if ($detalles->count() !== 7 || $detalles->pluck('dia_semana')->unique()->count() !== 7 ||
                $detalles->contains(fn($d) => $d->descanso_inicio !== null || $d->descanso_fin !== null)) {
                throw ValidationException::withMessages(['id_horario' => 'Este horario tiene una estructura especial que Interna no puede editar sin perder información.']);
            }
            if (mb_strtolower(trim($v['nombre'])) === mb_strtolower(trim($original->nombre))) {
                throw ValidationException::withMessages(['nombre' => 'Usa un nombre distinto para identificar la nueva versión.']);
            }
            $original->setRelation('detalles', $detalles);
            $request->merge(['descripcion' => $original->descripcion]);
            $response = $this->store($request);
            $data = $response->getData(true);
            if ($response->getStatusCode() !== 201 || empty($data['data']['id'])) {
                throw new \RuntimeException('No se pudo registrar la nueva versión.');
            }
            $audit->registrarObligatorio([
                'id_portal' => $portal, 'id_cliente' => $cliente, 'actor_tipo' => 'administrador',
                'actor_id' => (int) $admin->id, 'modulo' => 'comunicacion', 'entidad_tipo' => 'horario_checada',
                'entidad_id' => (int) $data['data']['id'], 'accion' => 'versionar_horario',
                'datos_anteriores' => $original->toArray(), 'datos_nuevos' => $data['data'],
                'metadatos' => ['id_horario_origen' => $id],
            ], $request);
            return $response;
        });
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'id_cliente' => ['required', 'integer', 'min:1'],
            'nombre' => ['required', 'string', 'max:150'],
            'descripcion' => ['nullable', 'string'],
            'timezone' => ['required', 'string', 'max:80'],
            'tolerancia_entrada_min' => ['required', 'integer', 'between:0,1440'],
            'tolerancia_salida_min' => ['required', 'integer', 'between:0,1440'],
            'permite_descanso' => ['required', 'boolean'],
            'minutos_descanso_permitidos' => ['required', 'integer', 'between:0,1440'],
            'detalles' => ['required', 'array', 'size:7'],
            'detalles.*.dia_semana' => ['required', 'integer', 'between:0,6', 'distinct'],
            'detalles.*.labora' => ['required', 'boolean'],
            'detalles.*.hora_entrada' => ['nullable', 'date_format:H:i'],
            'detalles.*.hora_salida' => ['nullable', 'date_format:H:i'],
        ]);
        // Mismo catálogo que la importación de horarios 360. No aceptar códigos libres.
        $codigo = DB::connection('portal_main')->table('checador_timezones')
            ->where('activo', 1)->where('codigo', $data['timezone'])->value('codigo');
        if ($codigo !== $data['timezone'] || !in_array($codigo, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            throw ValidationException::withMessages(['timezone' => 'Selecciona una zona horaria activa del catálogo.']);
        }
        $minutos = static fn(string $hora): int => (int) substr($hora, 0, 2) * 60 + (int) substr($hora, 3, 2);
        $laborables = 0;
        foreach ($data['detalles'] as $i => &$dia) {
            $dia = array_intersect_key($dia, array_flip(['dia_semana','labora','hora_entrada','hora_salida']));
            if (!$dia['labora']) {
                $dia['hora_entrada'] = $dia['hora_salida'] = null;
                continue;
            }
            $laborables++;
            if (empty($dia['hora_entrada']) || empty($dia['hora_salida']) || $dia['hora_entrada'] === $dia['hora_salida']) {
                throw ValidationException::withMessages(["detalles.$i.hora_salida" => 'Indica entrada y salida distintas para el día laborable.']);
            }
            $duracion = ($minutos($dia['hora_salida']) - $minutos($dia['hora_entrada']) + 1440) % 1440;
            if ($data['permite_descanso'] && $data['minutos_descanso_permitidos'] >= $duracion) {
                throw ValidationException::withMessages(['minutos_descanso_permitidos' => 'El descanso debe ser menor a la jornada de cada día laborable.']);
            }
        }
        unset($dia);
        if (!$laborables) {
            throw ValidationException::withMessages(['detalles' => 'Configura al menos un día laborable.']);
        }
        if (!$data['permite_descanso']) {
            $data['minutos_descanso_permitidos'] = 0;
        }
        $data['nombre'] = trim($data['nombre']);
        if ($data['nombre'] === '') {
            throw ValidationException::withMessages(['nombre' => 'Indica el nombre del horario.']);
        }
        // No aceptar identificadores externos, ni modificaciones de plantillas o asignaciones.
        $request->replace($data);
        $request->attributes->set('horario_modulo', 'comunicacion');
        return $this->catalogo->store($request);
    }
}

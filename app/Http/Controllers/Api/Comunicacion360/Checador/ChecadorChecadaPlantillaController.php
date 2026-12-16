<?php
namespace App\Http\Controllers\Api\Comunicacion360\Checador;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use App\Models\Comunicacion360\Checador\ChecadorChecadaPlantilla;
use App\Services\Auditoria\AuditoriaService;
use App\Services\Auth\AdminClientScopeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ChecadorChecadaPlantillaController extends Controller
{
    public function __construct(
        private AdminClientScopeService $clientScope,
        private AuditoriaService $auditoria
    ) {}
    public function index(Request $request)
    {
        $validated = $request->validate([
            'id_cliente' => [
                'required',
                'integer',
                'min:1',
            ],
        ]);

        $administrator = $this->administrator($request);

        $clientIds = $this->clientScope
            ->authorizeRequestedClients(
                $administrator,
                [(int) $validated['id_cliente']]
            );

        $plantillas = ChecadorChecadaPlantilla::with([
            'metodos',
            'ubicaciones',
            'horarios',
            'aprobadores',
        ])
            ->where(
                'id_portal',
                (int) $administrator->id_portal
            )
            ->whereIn('id_cliente', $clientIds)
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'ok'   => true,
            'data' => $plantillas,
        ]);
    }

    /** Catálogo laboral compartido: no expone configuración de registro de MiPortal. */
    public function indexCompartidas(Request $request)
    {
        $data = $request->validate([
            'id_cliente' => ['required', 'integer', 'min:1'],
        ]);
        $admin = $this->administrator($request);
        $portal = (int) $admin->id_portal;
        $cliente = (int) $data['id_cliente'];
        $autorizados = $this->clientScope->authorizeRequestedClients($admin, [$cliente]);
        if (!in_array($cliente, array_map('intval', $autorizados), true)) {
            throw new AuthorizationException('Sucursal no autorizada.');
        }

        $plantillas = ChecadorChecadaPlantilla::query()
            ->where('id_portal', $portal)
            ->where('id_cliente', $cliente)
            ->select(['id', 'id_portal', 'id_cliente', 'nombre', 'descripcion', 'activo'])
            ->with(['horarios' => function ($q) use ($portal, $cliente) {
                $q->where('checador_horario_plantillas.id_portal', $portal)
                    ->where('checador_horario_plantillas.id_cliente', $cliente)
                    ->select(['checador_horario_plantillas.id', 'checador_horario_plantillas.nombre',
                        'checador_horario_plantillas.activo'])
                    ->orderBy('checador_horario_plantillas.id');
            }])
            ->orderByDesc('id')->get();

        return response()->json([
            'ok' => true,
            'puede_crear' => app(\App\Services\Auth\PermissionService::class)->canAdminGlobal((int) $admin->id, (int) $admin->id_rol, 'comunicacion.politicas_asistencia.crear'),
            'puede_editar' => app(\App\Services\Auth\PermissionService::class)->canAdminGlobal((int) $admin->id, (int) $admin->id_rol, 'comunicacion.politicas_asistencia.editar'),
            'data' => $plantillas->map(fn ($p) => [
                'id' => (int) $p->id,
                'id_portal' => (int) $p->id_portal,
                'id_cliente' => (int) $p->id_cliente,
                'nombre' => $p->nombre,
                'descripcion' => $p->descripcion,
                'activo' => (bool) $p->activo,
                'token_edicion' => $this->tokenCompartido($p, $p->horarios),
                'horarios' => $p->horarios->map(fn ($h) => [
                    'id' => (int) $h->id,
                    'nombre' => $h->nombre,
                    'activo' => (bool) $h->activo,
                    'obligatorio' => (bool) $h->pivot->obligatorio,
                ])->values(),
            ])->values(),
        ]);
    }

    /** Contrato laboral: no acepta ni modifica métodos, geocercas o aprobadores. */
    public function guardarCompartida(Request $request, ?int $id = null)
    {
        $data = $request->validate([
            'id_cliente' => ['required', 'integer', 'min:1'],
            'nombre' => ['required', 'string', 'max:150'],
            'descripcion' => ['nullable', 'string', 'max:4000'],
            'horarios' => ['required', 'array', 'min:1', 'max:100'],
            'horarios.*' => ['required', 'integer', 'min:1', 'distinct'],
            'token_edicion' => [$id === null ? 'prohibited' : 'required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ]);
        // Defensa adicional: no aceptar campos de configuración exclusivos de 360.
        $extra = array_diff(array_keys($request->all()), ['id_cliente', 'nombre', 'descripcion', 'horarios', 'token_edicion']);
        if ($extra) throw ValidationException::withMessages(['politica' => 'La solicitud incluye campos fuera del contrato laboral.']);
        $admin = $this->administrator($request);
        $portal = (int) $admin->id_portal;
        $cliente = (int) $data['id_cliente'];
        $autorizados = $this->clientScope->authorizeRequestedClients($admin, [$cliente]);
        if (!in_array($cliente, array_map('intval', $autorizados), true)) throw new AuthorizationException('Sucursal no autorizada.');
        $nombre = trim($data['nombre']);
        if ($nombre === '') throw ValidationException::withMessages(['nombre' => 'Indica el nombre de la política.']);
        $descripcion = trim($data['descripcion'] ?? '') ?: null;
        $ids = array_map('intval', $data['horarios']); sort($ids);
        $db = DB::connection('portal_main');
        return $db->transaction(function () use ($db, $admin, $portal, $cliente, $id, $data, $nombre, $descripcion, $ids, $request) {
            if (!$db->table('cliente')->where('id_portal', $portal)->where('id', $cliente)->lockForUpdate()->first(['id'])) throw new AuthorizationException('Sucursal no disponible.');
            $base = ChecadorChecadaPlantilla::query()->where('id_portal', $portal)->where('id_cliente', $cliente);
            $p = $id === null ? null : (clone $base)->whereKey($id)->lockForUpdate()->firstOrFail();
            $anteriores = $p ? $p->horarios()->where('checador_horario_plantillas.id_portal', $portal)->where('checador_horario_plantillas.id_cliente', $cliente)->orderBy('checador_horario_plantillas.id')->get() : collect();
            if ($p && !hash_equals($this->tokenCompartido($p, $anteriores), $data['token_edicion'])) {
                return response()->json(['ok' => false, 'message' => 'La política cambió. Actualiza el catálogo antes de guardar.'], 409);
            }
            $prevIds = $anteriores->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
            $cambiaHorarios = $prevIds !== $ids;
            if ($p && $cambiaHorarios && $db->table('checador_asignaciones')->where('id_portal', $portal)->where('id_cliente', $cliente)->where('id_plantilla_checada', $id)->exists()) {
                throw ValidationException::withMessages(['horarios' => 'Esta política tiene asignaciones. Cambia sus vínculos mediante la operación de reasignación para conservar la continuidad.']);
            }
            if (!$p || $cambiaHorarios) {
                $validos = $db->table('checador_horario_plantillas')->where('id_portal', $portal)->where('id_cliente', $cliente)->where('activo', 1)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
                if ($validos->count() !== count($ids)) throw ValidationException::withMessages(['horarios' => 'Selecciona horarios activos de esta sucursal.']);
            }
            if ((!$p || $p->nombre !== $nombre) && (clone $base)->where('nombre', $nombre)->when($id !== null, fn ($q) => $q->where('id', '!=', $id))->exists()) {
                throw ValidationException::withMessages(['nombre' => 'Ya existe una política con este nombre.']);
            }
            $snapshot = fn ($policy, $horarios) => ['nombre' => $policy->nombre, 'descripcion' => $policy->descripcion, 'horarios' => $horarios->map(fn ($h) => ['id' => (int) $h->id, 'obligatorio' => (bool) $h->pivot->obligatorio])->values()->all()];
            $antes = $p ? $snapshot($p, $anteriores) : null;
            if (!$p) {
                // Valores técnicos restrictivos de las columnas existentes. No crear métodos ni aprobadores.
                $p = ChecadorChecadaPlantilla::create(['id_portal' => $portal, 'id_cliente' => $cliente, 'nombre' => $nombre, 'descripcion' => $descripcion, 'regla_fuera_ubicacion' => 'bloquear', 'requiere_ubicacion' => true, 'requiere_dispositivo' => true, 'permite_offline' => false, 'permite_manual_admin' => false, 'activo' => 1]);
            } else {
                $p->fill(['nombre' => $nombre, 'descripcion' => $descripcion]);
                if ($p->isDirty()) $p->save();
            }
            if ($cambiaHorarios) {
                // Mantener los pivotes existentes y su configuración; no recrear filas retenidas.
                $rel = $db->table('checador_checada_plantilla_horarios')->where('id_plantilla', $p->id);
                $todos = (clone $rel)->lockForUpdate()->get()->keyBy('id_horario_plantilla');
                $quitar = array_diff($prevIds, $ids);
                if ($quitar) (clone $rel)->whereIn('id_horario_plantilla', $quitar)->update(['activo' => 0, 'updated_at' => now()]);
                foreach (array_diff($ids, $prevIds) as $h) {
                    if ($todos->has($h)) (clone $rel)->where('id_horario_plantilla', $h)->update(['activo' => 1, 'updated_at' => now()]);
                    else $db->table('checador_checada_plantilla_horarios')->insert(['id_plantilla' => $p->id, 'id_horario_plantilla' => $h, 'obligatorio' => 1, 'activo' => 1, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            $horarios = $p->horarios()->where('checador_horario_plantillas.id_portal', $portal)->where('checador_horario_plantillas.id_cliente', $cliente)->orderBy('checador_horario_plantillas.id')->get();
            $despues = $snapshot($p, $horarios);
            if ($antes !== $despues) $this->auditoria->registrarObligatorio([
                'id_portal' => $portal, 'id_cliente' => $cliente, 'actor_tipo' => 'administrador', 'actor_id' => (int) $admin->id,
                'actor_nombre' => $this->administratorName($admin), 'modulo' => 'comunicacion', 'entidad_tipo' => 'plantilla_checada', 'entidad_id' => (int) $p->id,
                'accion' => $id === null ? 'crear' : 'actualizar_datos_compartidos', 'resultado' => 'exitoso', 'descripcion' => 'Configuración laboral compartida guardada.', 'datos_anteriores' => $antes, 'datos_nuevos' => $despues,
            ], $request);
            return response()->json(['ok' => true, 'data' => ['id' => (int) $p->id]], $id === null ? 201 : 200);
        });
    }

    private function tokenCompartido(ChecadorChecadaPlantilla $p, $horarios): string
    {
        return hash_hmac('sha256', json_encode([(int) $p->id, $p->nombre, $p->descripcion, (bool) $p->activo,
            $horarios->map(fn ($h) => [(int) $h->id, (bool) $h->pivot->obligatorio, (bool) $h->activo])->values()->all()], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([

            'id_cliente'                          => ['required', 'integer', 'min:1'],
            'nombre'                              => ['required', 'string', 'max:150'],
            'descripcion'                         => ['nullable', 'string'],
            'regla_fuera_ubicacion'               => ['required', 'in:permitir,advertir,bloquear'],
            'requiere_ubicacion'                  => ['required', 'boolean'],
            'requiere_dispositivo'                => ['required', 'boolean'],
            'permite_offline'                     => ['required', 'boolean'],
            'permite_manual_admin'                => ['required', 'boolean'],
            'metodos'                             => ['nullable', 'array'],
            'metodos.*.id_metodo'                 => ['required_with:metodos', 'integer'],
            'metodos.*.obligatorio'               => ['nullable', 'boolean'],

            'ubicaciones'                         => ['nullable', 'array'],
            'ubicaciones.*.id_ubicacion'          => ['required_with:ubicaciones', 'integer'],
            'ubicaciones.*.obligatorio'           => ['nullable', 'boolean'],
            'horarios'                            => ['nullable', 'array'],
            'horarios.*.id_horario_plantilla'     => ['required_with:horarios', 'integer'],
            'horarios.*.obligatorio'              => ['nullable', 'boolean'],
            'aprobadores'                         => ['nullable', 'array'],
            'aprobadores.*.tipo_evento_id'        => ['required_with:aprobadores', 'integer'],
            'aprobadores.*.id_empleado_aprobador' => ['required_with:aprobadores', 'integer'],
            'aprobadores.*.nivel'                 => ['required_with:aprobadores', 'integer', 'min:1'],
            'aprobadores.*.obligatorio'           => ['nullable', 'boolean'],
            'aprobadores.*.activo'                => ['nullable', 'boolean'],
        ]);
        $administrator = $this->administrator($request);

        $clientIds = $this->clientScope
            ->authorizeRequestedClients(
                $administrator,
                [(int) $data['id_cliente']]
            );

        $idCliente = (int) $clientIds[0];

        $data['id_portal']  = (int) $administrator->id_portal;
        $data['id_cliente'] = $idCliente;

        $this->validateRelatedResources(
            $data,
            $administrator,
            $idCliente
        );
        $plantilla = DB::connection('portal_main')->transaction(function () use ($data) {
            if (!DB::connection('portal_main')->table('cliente')->where('id_portal', $data['id_portal'])->where('id', $data['id_cliente'])->lockForUpdate()->first(['id'])) throw new AuthorizationException('Sucursal no disponible.');
            $plantilla = ChecadorChecadaPlantilla::create([
                'id_portal'             => $data['id_portal'],
                'id_cliente'            => $data['id_cliente'],
                'nombre'                => $data['nombre'],
                'descripcion'           => $data['descripcion'] ?? null,
                'regla_fuera_ubicacion' => $data['regla_fuera_ubicacion'],
                'requiere_ubicacion'    => $data['requiere_ubicacion'],
                'requiere_dispositivo'  => $data['requiere_dispositivo'],
                'permite_offline'       => $data['permite_offline'],
                'permite_manual_admin'  => $data['permite_manual_admin'],
                'activo'                => 1,
            ]);

            foreach ($data['metodos'] ?? [] as $index => $metodo) {
                DB::connection('portal_main')
                    ->table('checador_checada_plantilla_metodos')
                    ->insert([
                        'id_plantilla' => $plantilla->id,
                        'id_metodo'    => $metodo['id_metodo'],
                        'obligatorio'  => $metodo['obligatorio'] ?? 1,
                        'orden'        => $index,
                        'activo'       => 1,
                        'created_at'   => now(),
                        'updated_at'   => now(),
                    ]);
            }

            foreach ($data['ubicaciones'] ?? [] as $ubicacion) {
                DB::connection('portal_main')
                    ->table('checador_checada_plantilla_ubicaciones')
                    ->insert([
                        'id_plantilla' => $plantilla->id,
                        'id_ubicacion' => $ubicacion['id_ubicacion'],
                        'obligatorio'  => $ubicacion['obligatorio'] ?? 1,
                        'activo'       => 1,
                        'created_at'   => now(),
                        'updated_at'   => now(),
                    ]);
            }
            foreach ($data['horarios'] ?? [] as $horario) {

                DB::connection('portal_main')
                    ->table('checador_checada_plantilla_horarios')
                    ->insert([
                        'id_plantilla'         => $plantilla->id,
                        'id_horario_plantilla' => $horario['id_horario_plantilla'],
                        'obligatorio'          => $horario['obligatorio'] ?? 1,
                        'activo'               => 1,
                        'created_at'           => now(),
                        'updated_at'           => now(),
                    ]);
            }
            foreach ($data['aprobadores'] ?? [] as $aprobador) {
                DB::connection('portal_main')
                    ->table('checador_checada_plantilla_aprobadores')
                    ->insert([
                        'id_plantilla'          => $plantilla->id,
                        'tipo_evento_id'        => $aprobador['tipo_evento_id'],
                        'id_empleado_aprobador' => $aprobador['id_empleado_aprobador'],
                        'nivel'                 => $aprobador['nivel'],
                        'obligatorio'           => $aprobador['obligatorio'] ?? 1,
                        'activo'                => $aprobador['activo'] ?? 1,
                        'created_at'            => now(),
                        'updated_at'            => now(),
                    ]);
            }

            return $plantilla;
        });

        $plantilla->load([
            'metodos',
            'ubicaciones',
            'horarios',
            'aprobadores',
        ]);
        $this->auditoria->registrar([
            'id_portal'    =>
            (int) $administrator->id_portal,
            'id_cliente'   =>
            (int) $plantilla->id_cliente,
            'actor_tipo'   => 'administrador',
            'actor_id'     => (int) $administrator->id,
            'actor_nombre' =>
            $this->administratorName($administrator),
            'modulo'       => 'comunicacion360',
            'entidad_tipo' => 'plantilla_checada',
            'entidad_id'   => (int) $plantilla->id,
            'accion'       => 'crear',
            'resultado'    => 'exitoso',
            'descripcion'  =>
            'Plantilla de checada creada.',
            'datos_nuevos' => [
                'nombre'                =>
                $plantilla->nombre,
                'id_cliente'            =>
                (int) $plantilla->id_cliente,
                'regla_fuera_ubicacion' =>
                $plantilla->regla_fuera_ubicacion,
                'requiere_ubicacion'    =>
                (bool) $plantilla->requiere_ubicacion,
                'requiere_dispositivo'  =>
                (bool) $plantilla->requiere_dispositivo,
                'permite_offline'       =>
                (bool) $plantilla->permite_offline,
                'permite_manual_admin'  =>
                (bool) $plantilla->permite_manual_admin,
                'metodos'               =>
                $data['metodos'] ?? [],
                'ubicaciones'           =>
                $data['ubicaciones'] ?? [],
                'horarios'              =>
                $data['horarios'] ?? [],
                'aprobadores'           =>
                $data['aprobadores'] ?? [],
            ],
        ], $request);
        return response()->json([
            'ok'      => true,
            'message' => 'Plantilla de checada creada correctamente.',
            'data'    => $plantilla,
        ], 201);
    }

    public function guardarMetodos(Request $request, $id)
    {
        $data = $request->validate([
            'metodos'               => ['required', 'array'],
            'metodos.*.id_metodo'   => ['required', 'integer', 'exists:portal_main.checador_metodos,id'],
            'metodos.*.obligatorio' => ['nullable', 'boolean'],
        ]);
        $administrator = $this->administrator($request);
        $plantilla     = ChecadorChecadaPlantilla::query()
            ->where('id', (int) $id)
            ->where(
                'id_portal',
                (int) $administrator->id_portal
            )
            ->where('activo', 1)
            ->first();

        if (! $plantilla) {
            return response()->json([
                'ok'      => false,
                'message' => 'La plantilla no existe o está inactiva.',
            ], 404);
        }
        $this->clientScope->authorizeRequestedClients(
            $administrator,
            [(int) $plantilla->id_cliente]
        );

        $this->validateRelatedResources(
            $data,
            $administrator,
            (int) $plantilla->id_cliente
        );

        $conexion = DB::connection('portal_main');

        $metodosAnteriores = $conexion
            ->table('checador_checada_plantilla_metodos')
            ->where(
                'id_plantilla',
                (int) $plantilla->id
            )
            ->orderBy('orden')
            ->get([
                'id_metodo',
                'obligatorio',
                'orden',
                'activo',
            ])
            ->map(fn($item) => [
                'id_metodo'   =>
                (int) $item->id_metodo,
                'obligatorio' =>
                (bool) $item->obligatorio,
                'orden'       =>
                (int) $item->orden,
                'activo'      =>
                (bool) $item->activo,
            ])
            ->values()
            ->all();
        DB::connection('portal_main')->transaction(function () use ($plantilla, $data) {
            DB::connection('portal_main')
                ->table('checador_checada_plantilla_metodos')
                ->where('id_plantilla', $plantilla->id)
                ->delete();

            foreach ($data['metodos'] as $index => $metodo) {
                DB::connection('portal_main')
                    ->table('checador_checada_plantilla_metodos')
                    ->insert([
                        'id_plantilla' => $plantilla->id,
                        'id_metodo'    => $metodo['id_metodo'],
                        'obligatorio'  => $metodo['obligatorio'] ?? 1,
                        'orden'        => $index,
                        'activo'       => 1,
                        'created_at'   => now(),
                        'updated_at'   => now(),
                    ]);
            }
        });
        $metodosNuevos = $conexion
            ->table('checador_checada_plantilla_metodos')
            ->where(
                'id_plantilla',
                (int) $plantilla->id
            )
            ->orderBy('orden')
            ->get([
                'id_metodo',
                'obligatorio',
                'orden',
                'activo',
            ])
            ->map(fn($item) => [
                'id_metodo'   =>
                (int) $item->id_metodo,
                'obligatorio' =>
                (bool) $item->obligatorio,
                'orden'       =>
                (int) $item->orden,
                'activo'      =>
                (bool) $item->activo,
            ])
            ->values()
            ->all();

        $this->auditoria->registrar([
            'id_portal'        =>
            (int) $administrator->id_portal,
            'id_cliente'       =>
            (int) $plantilla->id_cliente,
            'actor_tipo'       => 'administrador',
            'actor_id'         => (int) $administrator->id,
            'actor_nombre'     =>
            $this->administratorName($administrator),
            'modulo'           => 'comunicacion360',
            'entidad_tipo'     => 'plantilla_checada',
            'entidad_id'       => (int) $plantilla->id,
            'accion'           => 'actualizar_metodos',
            'resultado'        => 'exitoso',
            'descripcion'      =>
            'Métodos de la plantilla de checada actualizados.',
            'datos_anteriores' => [
                'metodos' => $metodosAnteriores,
            ],
            'datos_nuevos'     => [
                'metodos' => $metodosNuevos,
            ],
        ], $request);
        return response()->json([
            'ok'      => true,
            'message' => 'Métodos asignados correctamente.',
        ]);
    }

    public function update(Request $request, $id)
    {
        $data = $request->validate([

            'nombre'                              => ['required', 'string', 'max:150'],
            'descripcion'                         => ['nullable', 'string'],

            'regla_fuera_ubicacion'               => ['required', 'in:permitir,advertir,bloquear'],
            'requiere_ubicacion'                  => ['required', 'boolean'],
            'requiere_dispositivo'                => ['required', 'boolean'],
            'permite_offline'                     => ['required', 'boolean'],
            'permite_manual_admin'                => ['required', 'boolean'],

            'metodos'                             => ['nullable', 'array'],
            'metodos.*.id_metodo'                 => ['required_with:metodos', 'integer'],
            'metodos.*.obligatorio'               => ['nullable', 'boolean'],
            'ubicaciones'                         => ['nullable', 'array'],
            'ubicaciones.*.id_ubicacion'          => ['required_with:ubicaciones', 'integer'],
            'ubicaciones.*.obligatorio'           => ['nullable', 'boolean'],
            'horarios'                            => ['nullable', 'array'],
            'horarios.*.id_horario_plantilla'     => ['required_with:horarios', 'integer'],
            'horarios.*.obligatorio'              => ['nullable', 'boolean'],
            'aprobadores'                         => ['nullable', 'array'],
            'aprobadores.*.tipo_evento_id'        => ['required_with:aprobadores', 'integer'],
            'aprobadores.*.id_empleado_aprobador' => ['required_with:aprobadores', 'integer'],
            'aprobadores.*.nivel'                 => ['required_with:aprobadores', 'integer', 'min:1'],
            'aprobadores.*.obligatorio'           => ['nullable', 'boolean'],
            'aprobadores.*.activo'                => ['nullable', 'boolean'],

        ]);
        $administrator = $this->administrator($request);

        $plantilla = ChecadorChecadaPlantilla::query()
            ->where('id', (int) $id)
            ->where(
                'id_portal',
                (int) $administrator->id_portal
            )
            ->first();

        if (! $plantilla) {
            return response()->json([
                'ok'      => false,
                'message' => 'La plantilla no existe.',
            ], 404);
        }
        $this->clientScope->authorizeRequestedClients(
            $administrator,
            [(int) $plantilla->id_cliente]
        );

        $data['id_portal'] =
        (int) $administrator->id_portal;
        $data['id_cliente'] =
        (int) $plantilla->id_cliente;

        $this->validateRelatedResources(
            $data,
            $administrator,
            (int) $plantilla->id_cliente
        );

        $datosAnteriores = $plantilla
            ->load([
                'metodos',
                'ubicaciones',
                'horarios',
                'aprobadores',
            ])
            ->toArray();

        DB::connection('portal_main')->transaction(function () use ($plantilla, $data) {
            if (!DB::connection('portal_main')->table('cliente')->where('id_portal', $data['id_portal'])->where('id', $data['id_cliente'])->lockForUpdate()->first(['id'])) throw new AuthorizationException('Sucursal no disponible.');
            $plantilla->update([
                'nombre'                => $data['nombre'],
                'descripcion'           => $data['descripcion'] ?? null,
                'regla_fuera_ubicacion' => $data['regla_fuera_ubicacion'],
                'requiere_ubicacion'    => $data['requiere_ubicacion'],
                'requiere_dispositivo'  => $data['requiere_dispositivo'],
                'permite_offline'       => $data['permite_offline'],
                'permite_manual_admin'  => $data['permite_manual_admin'],
            ]);

            if (array_key_exists('metodos', $data)) {
                DB::connection('portal_main')
                    ->table('checador_checada_plantilla_metodos')
                    ->where('id_plantilla', $plantilla->id)
                    ->delete();

                foreach ($data['metodos'] as $index => $metodo) {
                    DB::connection('portal_main')
                        ->table('checador_checada_plantilla_metodos')
                        ->insert([
                            'id_plantilla' => $plantilla->id,
                            'id_metodo'    => $metodo['id_metodo'],
                            'obligatorio'  => $metodo['obligatorio'] ?? 1,
                            'orden'        => $index,
                            'activo'       => 1,
                            'created_at'   => now(),
                            'updated_at'   => now(),
                        ]);
                }
            }
            if (array_key_exists('ubicaciones', $data)) {
                DB::connection('portal_main')
                    ->table('checador_checada_plantilla_ubicaciones')
                    ->where('id_plantilla', $plantilla->id)
                    ->delete();

                foreach ($data['ubicaciones'] as $ubicacion) {
                    DB::connection('portal_main')
                        ->table('checador_checada_plantilla_ubicaciones')
                        ->insert([
                            'id_plantilla' => $plantilla->id,
                            'id_ubicacion' => $ubicacion['id_ubicacion'],
                            'obligatorio'  => $ubicacion['obligatorio'] ?? 1,
                            'activo'       => 1,
                            'created_at'   => now(),
                            'updated_at'   => now(),
                        ]);
                }
            }
            if (array_key_exists('horarios', $data)) {

                DB::connection('portal_main')
                    ->table('checador_checada_plantilla_horarios')
                    ->where('id_plantilla', $plantilla->id)
                    ->delete();

                foreach ($data['horarios'] as $horario) {

                    DB::connection('portal_main')
                        ->table('checador_checada_plantilla_horarios')
                        ->insert([
                            'id_plantilla'         => $plantilla->id,
                            'id_horario_plantilla' => $horario['id_horario_plantilla'],
                            'obligatorio'          => $horario['obligatorio'] ?? 1,
                            'activo'               => 1,
                            'created_at'           => now(),
                            'updated_at'           => now(),
                        ]);
                }
            }

            if (array_key_exists('aprobadores', $data)) {
                DB::connection('portal_main')
                    ->table('checador_checada_plantilla_aprobadores')
                    ->where('id_plantilla', $plantilla->id)
                    ->delete();

                foreach ($data['aprobadores'] as $aprobador) {
                    DB::connection('portal_main')
                        ->table('checador_checada_plantilla_aprobadores')
                        ->insert([
                            'id_plantilla'          => $plantilla->id,
                            'tipo_evento_id'        => $aprobador['tipo_evento_id'],
                            'id_empleado_aprobador' => $aprobador['id_empleado_aprobador'],
                            'nivel'                 => $aprobador['nivel'],
                            'obligatorio'           => $aprobador['obligatorio'] ?? 1,
                            'activo'                => $aprobador['activo'] ?? 1,
                            'created_at'            => now(),
                            'updated_at'            => now(),
                        ]);
                }
            }
        });

        $plantilla = $plantilla->fresh([
            'metodos',
            'ubicaciones',
            'horarios',
            'aprobadores',
        ]);

        $datosNuevos = $plantilla->toArray();
        $this->auditoria->registrar([
            'id_portal'        =>
            (int) $administrator->id_portal,
            'id_cliente'       =>
            (int) $plantilla->id_cliente,
            'actor_tipo'       => 'administrador',
            'actor_id'         => (int) $administrator->id,
            'actor_nombre'     =>
            $this->administratorName($administrator),
            'modulo'           => 'comunicacion360',
            'entidad_tipo'     => 'plantilla_checada',
            'entidad_id'       => (int) $plantilla->id,
            'accion'           => 'actualizar',
            'resultado'        => 'exitoso',
            'descripcion'      =>
            'Plantilla de checada actualizada.',
            'datos_anteriores' =>
            $datosAnteriores,
            'datos_nuevos'     =>
            $datosNuevos,
        ], $request);
        return response()->json([
            'ok'      => true,
            'message' => 'Plantilla actualizada correctamente.',
            'data'    => $plantilla,
        ]);
    }

    public function cambiarEstado(Request $request, $id)
    {
        $data = $request->validate([
            'activo' => ['required', 'boolean'],
        ]);
        $administrator = $this->administrator($request);
        $plantilla     = ChecadorChecadaPlantilla::query()
            ->where('id', (int) $id)
            ->where(
                'id_portal',
                (int) $administrator->id_portal
            )
            ->first();

        if (! $plantilla) {
            return response()->json([
                'ok'      => false,
                'message' => 'La plantilla no existe.',
            ], 404);
        }
        $this->clientScope->authorizeRequestedClients(
            $administrator,
            [(int) $plantilla->id_cliente]
        );

        $estadoAnterior = (bool) $plantilla->activo;
        $estadoNuevo    = (bool) $data['activo'];
        $plantilla->update([
            'activo' => $data['activo'] ? 1 : 0,
        ]);

        $plantilla->load([
            'metodos',
            'ubicaciones',
            'horarios',
            'aprobadores',
        ]);
        $this->auditoria->registrar([
            'id_portal'        =>
            (int) $administrator->id_portal,
            'id_cliente'       =>
            (int) $plantilla->id_cliente,
            'actor_tipo'       => 'administrador',
            'actor_id'         => (int) $administrator->id,
            'actor_nombre'     =>
            $this->administratorName($administrator),
            'modulo'           => 'comunicacion360',
            'entidad_tipo'     => 'plantilla_checada',
            'entidad_id'       => (int) $plantilla->id,
            'accion'           => 'cambiar_estado',
            'resultado'        => 'exitoso',
            'descripcion'      => $estadoNuevo
                ? 'Plantilla de checada activada.'
                : 'Plantilla de checada desactivada.',
            'datos_anteriores' => [
                'activo' => $estadoAnterior,
            ],
            'datos_nuevos'     => [
                'activo' => $estadoNuevo,
            ],
        ], $request);
        return response()->json([
            'ok'      => true,
            'message' => $estadoNuevo
                ? 'Plantilla activada correctamente.'
                : 'Plantilla desactivada correctamente.',
            'data'    => $plantilla,
        ]);
    }
    private function administratorName(
        AdministradorAuth $administrator
    ): string {
        return trim(collect([
            $administrator->nombre ?? null,
            $administrator->paterno ?? null,
            $administrator->materno ?? null,
        ])->filter()->implode(' '));
    }
    private function validateRelatedResources(
        array $data,
        AdministradorAuth $administrator,
        int $idCliente
    ): void {
        $idPortal = (int) $administrator->id_portal;
        $conexion = DB::connection('portal_main');

        $methodIds = collect($data['metodos'] ?? [])
            ->pluck('id_metodo')
            ->map(fn($id) => (int) $id)
            ->filter(fn($id) => $id > 0)
            ->unique()
            ->values();

        if ($methodIds->isNotEmpty()) {
            $validMethodCount = $conexion
                ->table('checador_metodos')
                ->whereIn('id', $methodIds->all())
                ->where('activo', 1)
                ->where(function ($query) use (
                    $idPortal,
                    $idCliente
                ) {
                    $query
                        ->where(function ($scope) {
                            $scope
                                ->whereNull('id_portal')
                                ->whereNull('id_cliente');
                        })
                        ->orWhere(function ($scope) use (
                            $idPortal,
                            $idCliente
                        ) {
                            $scope
                                ->where('id_portal', $idPortal)
                                ->where(function ($clientScope) use (
                                    $idCliente
                                ) {
                                    $clientScope
                                        ->whereNull('id_cliente')
                                        ->orWhere(
                                            'id_cliente',
                                            $idCliente
                                        );
                                });
                        });
                })
                ->distinct()
                ->count('id');

            if ($validMethodCount !== $methodIds->count()) {
                throw ValidationException::withMessages([
                    'metodos' => [
                        'La selección contiene métodos no autorizados.',
                    ],
                ]);
            }
        }

        $locationIds = collect($data['ubicaciones'] ?? [])
            ->pluck('id_ubicacion')
            ->map(fn($id) => (int) $id)
            ->filter(fn($id) => $id > 0)
            ->unique()
            ->values();

        if ($locationIds->isNotEmpty()) {
            $validLocationCount = $conexion
                ->table('checador_ubicaciones')
                ->whereIn('id', $locationIds->all())
                ->where('id_portal', $idPortal)
                ->where('id_cliente', $idCliente)
                ->where('activa', 1)
                ->distinct()
                ->count('id');

            if ($validLocationCount !== $locationIds->count()) {
                throw ValidationException::withMessages([
                    'ubicaciones' => [
                        'La selección contiene ubicaciones no autorizadas.',
                    ],
                ]);
            }
        }

        $scheduleIds = collect($data['horarios'] ?? [])
            ->pluck('id_horario_plantilla')
            ->map(fn($id) => (int) $id)
            ->filter(fn($id) => $id > 0)
            ->unique()
            ->values();

        if ($scheduleIds->isNotEmpty()) {
            $validScheduleCount = $conexion
                ->table('checador_horario_plantillas')
                ->whereIn('id', $scheduleIds->all())
                ->where('id_portal', $idPortal)
                ->where('id_cliente', $idCliente)
                ->where('activo', 1)
                ->distinct()
                ->count('id');

            if ($validScheduleCount !== $scheduleIds->count()) {
                throw ValidationException::withMessages([
                    'horarios' => [
                        'La selección contiene horarios no autorizados.',
                    ],
                ]);
            }
        }

        $approverIds = collect($data['aprobadores'] ?? [])
            ->pluck('id_empleado_aprobador')
            ->map(fn($id) => (int) $id)
            ->filter(fn($id) => $id > 0)
            ->unique()
            ->values();

        if ($approverIds->isNotEmpty()) {
            $permittedClientIds = $this->clientScope
                ->permittedClientIds($administrator);

            $validApproverCount = $permittedClientIds === []
                ? 0
                : $conexion
                ->table('empleados')
                ->whereIn('id', $approverIds->all())
                ->where('id_portal', $idPortal)
                ->whereIn(
                    'id_cliente',
                    $permittedClientIds
                )
                ->where('status', 1)
                ->where('eliminado', 0)
                ->distinct()
                ->count('id');

            if ($validApproverCount !== $approverIds->count()) {
                throw ValidationException::withMessages([
                    'aprobadores' => [
                        'La selección contiene aprobadores no autorizados.',
                    ],
                ]);
            }
        }

        $eventTypeIds = collect($data['aprobadores'] ?? [])
            ->pluck('tipo_evento_id')
            ->map(fn($id) => (int) $id)
            ->filter(fn($id) => $id > 0)
            ->unique()
            ->values();

        if ($eventTypeIds->isNotEmpty()) {
            $validEventTypeCount = $conexion
                ->table('eventos_option')
                ->whereIn('id', $eventTypeIds->all())
                ->where(function ($query) use ($idPortal) {
                    $query
                        ->whereNull('id_portal')
                        ->orWhere('id_portal', $idPortal);
                })
                ->distinct()
                ->count('id');

            if ($validEventTypeCount !== $eventTypeIds->count()) {
                throw ValidationException::withMessages([
                    'aprobadores' => [
                        'La selección contiene tipos de evento no autorizados.',
                    ],
                ]);
            }
        }
    }
    private function administrator(
        Request $request
    ): AdministradorAuth {
        $administrator = $request->user();

        if (! $administrator instanceof AdministradorAuth) {
            throw new AuthorizationException(
                'Token administrativo no válido.'
            );
        }

        return $administrator;
    }

}

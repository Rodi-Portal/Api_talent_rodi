<?php
namespace App\Http\Controllers\Api\Comunicacion360\Checador;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use App\Models\Comunicacion360\Checador\ChecadorHorarioPlantilla;
use App\Services\Auditoria\AuditoriaService;
use App\Services\Auth\AdminClientScopeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ChecadorHorarioPlantillaController extends Controller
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

        $horarios = ChecadorHorarioPlantilla::with('detalles')
            ->where(
                'id_portal',
                (int) $administrator->id_portal
            )
            ->whereIn('id_cliente', $clientIds)
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'ok'   => true,
            'data' => $horarios,
            'zonas_horarias' => DB::connection('portal_main')
                ->table('checador_timezones')
                ->where('activo', 1)
                ->orderBy('orden')->orderBy('codigo')
                ->get(['codigo', 'label_es', 'label_en', 'offset_label']),
        ]);
    }

    /** Consulta de referencias; no modifica horarios ni asignaciones. */
    public function impacto(Request $request, int $id)
    {
        $data = $request->validate([
            'id_cliente' => ['required', 'integer', 'min:1'],
            'detalle' => ['sometimes', 'boolean'],
            'pagina' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ]);
        $admin = $this->administrator($request);
        $portal = (int) $admin->id_portal;
        $cliente = (int) $data['id_cliente'];
        $this->clientScope->authorizeRequestedClients($admin, [$cliente]);
        $db = DB::connection('portal_main');

        return $db->transaction(function () use ($db, $portal, $cliente, $id, $data) {
            $horario = ChecadorHorarioPlantilla::query()
                ->where('id_portal', $portal)->where('id_cliente', $cliente)
                ->whereKey($id)->firstOrFail();
            return response()->json(['ok' => true, 'data' => $this->calcularImpactoHorario($db, $horario, $data)]);
        });
    }

    private function calcularImpactoHorario($db, ChecadorHorarioPlantilla $horario, array $data = []): array
    {
        $id = (int) $horario->id;
        $portal = (int) $horario->id_portal;
        $cliente = (int) $horario->id_cliente;
        $zona = new \DateTimeZone($horario->timezone);
        $hoy = now($zona)->toDateString();
        $manana = (new \DateTimeImmutable($hoy, $zona))->modify('+1 day')->format('Y-m-d');

        // Las relaciones inactivas se muestran como referencias, no como uso efectivo.
        $politicas360 = $db->table('checador_checada_plantilla_horarios as r')
            ->join('checador_checada_plantillas as p', 'p.id', '=', 'r.id_plantilla')
            ->where('r.id_horario_plantilla', $id)
            ->where('p.id_portal', $portal)->where('p.id_cliente', $cliente)
            ->orderBy('p.id')->get(['p.id', 'p.nombre', 'p.activo', 'r.activo as vinculo_activo'])
            ->map(fn ($p) => ['id' => (int) $p->id, 'nombre' => $p->nombre,
                'activa' => (bool) $p->activo, 'vinculo_activo' => (bool) $p->vinculo_activo]);
        $politicasActivas = $politicas360->filter(fn ($p) => $p['activa'] && $p['vinculo_activo'])
            ->pluck('id')->unique()->all();

        $base = $db->table('checador_asignaciones as a')
            ->where('a.id_portal', $portal)->where('a.id_cliente', $cliente);
        $referencias = (clone $base)->where('a.id_plantilla_horario', $id);
        $historicas = (clone $referencias)->whereNotNull('a.fecha_fin')
            ->where('a.fecha_fin', '<', $hoy)->count();
        $inactivas = (clone $referencias)->where('a.activa', 0)->count();

        // Traer todas las asignaciones activas de los candidatos, no solo las del horario:
        // una asignación de otro horario puede ganar por prioridad.
        $filas = (clone $base)->where('a.activa', 1)
            ->join('empleados as e', function ($j) {
                $j->on('e.id', '=', 'a.id_empleado')->on('e.id_portal', '=', 'a.id_portal')
                    ->on('e.id_cliente', '=', 'a.id_cliente');
            })->where('e.eliminado', 0)
            ->whereExists(function ($q) use ($id, $politicasActivas) {
                $q->selectRaw('1')->from('checador_asignaciones as c')
                    ->whereColumn('c.id_portal', 'a.id_portal')
                    ->whereColumn('c.id_cliente', 'a.id_cliente')
                    ->whereColumn('c.id_empleado', 'a.id_empleado')->where('c.activa', 1)
                    ->where(function ($w) use ($id, $politicasActivas) {
                        $w->where('c.id_plantilla_horario', $id);
                        if ($politicasActivas) $w->orWhereIn('c.id_plantilla_checada', $politicasActivas);
                    });
            })->orderByDesc('a.prioridad')->orderByDesc('a.id')
            ->get(['a.id', 'a.id_empleado', 'a.id_plantilla_horario', 'a.id_plantilla_checada',
                'a.fecha_inicio', 'a.fecha_fin', 'a.prioridad']);

        $impactos = [];
        $conteos = ['referencia_activa' => 0, 'vigente_reportes' => 0,
            'futura_programada_reportes' => 0, 'futura_reportes' => 0,
            'vigente_o_futura_reportes' => 0, 'contexto_miportal' => 0,
            'opcion_miportal' => 0];
        foreach ($filas->groupBy('id_empleado') as $empleado => $grupo) {
            $flags = self::clasificarImpactoHorario($grupo->all(), $id, $hoy, $manana, $politicasActivas);
            if (!in_array(true, $flags, true)) continue;
            foreach ($flags as $clave => $valor) {
                if ($valor) $conteos[$clave]++;
            }
            $impactos[(int) $empleado] = $flags;
        }

        // Interna conserva snapshots. No sumarlos a empleados que cambian de jornada.
        $copias = $db->table('asignaciones_horarios_interna')
            ->where('id_portal', $portal)->where('id_cliente', $cliente)->where('id_horario', $id);
        $copiasResumen = [
            'total' => (clone $copias)->count(),
            'vigentes' => (clone $copias)->where('vigente_desde', '<=', $hoy)
                ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $hoy))->count(),
            'futuras' => (clone $copias)->where('vigente_desde', '>', $hoy)->count(),
            'historicas' => (clone $copias)->where('vigente_hasta', '<', $hoy)->count(),
        ];
        $politicasInterna = [];
        foreach ($db->table('politica_asistencia')->where('id_portal', $portal)
            ->where('id_cliente', $cliente)->whereNotNull('horario_json')
            ->orderBy('id')->get(['id', 'nombre', 'estado', 'horario_json']) as $p) {
            $json = json_decode($p->horario_json, true);
            $versiones = $json['horarios_compartidos_v1'] ?? [];
            if (!is_array($versiones)) continue;
            $n = 0;
            foreach ($versiones as $v) {
                if (is_array($v) && (int) ($v['id_horario'] ?? 0) === $id
                    && (int) ($v['id_cliente'] ?? 0) === $cliente) $n++;
            }
            if ($n) $politicasInterna[] = ['id' => (int) $p->id, 'nombre' => $p->nombre,
                'estado' => $p->estado, 'copias' => $n];
        }

        $resultado = [
            'id_horario' => $id, 'id_cliente' => $cliente, 'fecha_referencia' => $hoy,
            'politicas_360' => $politicas360->values(), 'politicas_interna_con_copia' => $politicasInterna,
            'empleados_360' => $conteos, 'total_empleados_con_referencia_o_impacto' => count($impactos),
            'asignaciones_360_historicas' => $historicas, 'asignaciones_360_inactivas' => $inactivas,
            'asignaciones_interna_con_copia' => $copiasResumen,
            'alcance' => 'referencias_y_resolucion_reportes', 'proteccion_historica_garantizada' => false,
        ];
        // El resumen es independiente de la pagina; el token incluye identidad y estado actual.
        $resultado['requiere_confirmacion'] = $politicas360->isNotEmpty() || $politicasInterna !== []
            || $referencias->exists() || $copiasResumen['total'] > 0 || $impactos !== [];
        $resultado['token_impacto'] = hash_hmac('sha256', json_encode([
            $horario->load('detalles')->toArray(), $resultado, $filas->all(), $impactos,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
        if (!empty($data['detalle'])) {
            $pagina = (int) ($data['pagina'] ?? 1);
            ksort($impactos);
            $ids = array_slice(array_keys($impactos), ($pagina - 1) * 50, 50);
            $empleados = $ids ? $db->table('empleados')->where('id_portal', $portal)
                ->where('id_cliente', $cliente)->where('eliminado', 0)->whereIntegerInRaw('id', $ids)
                ->orderBy('id')->get(['id', 'id_empleado', 'nombre', 'paterno', 'materno']) : collect();
            $resultado['detalle'] = ['pagina' => $pagina, 'por_pagina' => 50, 'total' => count($impactos),
                'empleados' => $empleados->map(fn ($e) => [
                    'id' => (int) $e->id, 'numero' => $e->id_empleado,
                    'nombre' => trim(implode(' ', [$e->nombre, $e->paterno, $e->materno])),
                ] + $impactos[(int) $e->id])->values()];
        }
        return $resultado;
    }

    /** Filas ordenadas como AttendanceDayContextService: prioridad e ID descendentes. */
    private static function clasificarImpactoHorario(array $filas, int $id, string $hoy, string $manana, array $politicas): array
    {
        $gana = static function (string $fecha) use ($filas) {
            foreach ($filas as $f) {
                if ($f->fecha_inicio !== null && $f->fecha_inicio <= $fecha
                    && ($f->fecha_fin === null || $f->fecha_fin >= $fecha)) return $f;
            }
            return null;
        };
        $actual = $gana($hoy);
        $vigente = (int) ($actual->id_plantilla_horario ?? 0) === $id;
        $referencia = false;
        $limites = [$manana => true];
        foreach ($filas as $f) {
            if ((int) $f->id_plantilla_horario === $id) $referencia = true;
            if ($f->fecha_inicio !== null && $f->fecha_inicio >= $manana) $limites[$f->fecha_inicio] = true;
            if ($f->fecha_fin !== null && $f->fecha_fin >= $hoy && $f->fecha_fin < '9999-12-31') {
                $siguiente = (new \DateTimeImmutable($f->fecha_fin))->modify('+1 day')->format('Y-m-d');
                $limites[$siguiente] = true;
            }
        }
        // El ganador solo cambia al iniciar una asignación o al terminar otra.
        $futura = false;
        $programada = false;
        foreach (array_keys($limites) as $fecha) {
            $f = $gana($fecha);
            if ((int) ($f->id_plantilla_horario ?? 0) !== $id) continue;
            $futura = true;
            if ($f->fecha_inicio > $hoy) $programada = true;
        }
        $contexto = $filas[0] ?? null;
        return ['referencia_activa' => $referencia, 'vigente_reportes' => $vigente,
            'futura_programada_reportes' => $programada, 'futura_reportes' => $futura,
            'vigente_o_futura_reportes' => $vigente || $futura,
            'contexto_miportal' => (int) ($contexto->id_plantilla_horario ?? 0) === $id,
            'opcion_miportal' => in_array((int) ($contexto->id_plantilla_checada ?? 0), $politicas, true)];
    }

    public function store(Request $request)
    {
        $data = $this->validar($request, true);

        $administrator = $this->administrator($request);

        $clientIds = $this->clientScope
            ->authorizeRequestedClients(
                $administrator,
                [(int) $data['id_cliente']]
            );

        $data['id_portal']  = (int) $administrator->id_portal;
        $data['id_cliente'] = (int) $clientIds[0];

        $horario = DB::connection('portal_main')
            ->transaction(function () use (
                $data,
                $administrator,
                $request
            ) {
                $horario = ChecadorHorarioPlantilla::create([
                    'id_portal'                   => $data['id_portal'],
                    'id_cliente'                  => $data['id_cliente'],
                    'nombre'                      => $data['nombre'],
                    'descripcion'                 => $data['descripcion'] ?? null,
                    'timezone'                    => $data['timezone'] ?? 'America/Mexico_City',
                    'tolerancia_entrada_min'      =>
                    $data['tolerancia_entrada_min'] ?? 0,
                    'tolerancia_salida_min'       =>
                    $data['tolerancia_salida_min'] ?? 0,
                    'permite_descanso'            =>
                    $data['permite_descanso'] ?? false,
                    'minutos_descanso_permitidos' =>
                    $data['minutos_descanso_permitidos'] ?? 60,
                    'activo'                      => 1,
                ]);

                if (empty($horario->codigo)) {
                    $horario->update([
                        'codigo' => 'HOR-' . str_pad(
                            (string) $horario->id,
                            6,
                            '0',
                            STR_PAD_LEFT
                        ),
                    ]);
                }

                $this->guardarDetalles(
                    $horario,
                    $data['detalles'] ?? []
                );

                $horario->load('detalles');

                $this->auditoria->registrarObligatorio([
                    'id_portal'    =>
                    (int) $administrator->id_portal,
                    'id_cliente'   =>
                    (int) $horario->id_cliente,
                    'actor_tipo'   => 'administrador',
                    'actor_id'     =>
                    (int) $administrator->id,
                    'actor_nombre' =>
                    $this->administratorName($administrator),
                    'modulo'       => $this->moduloAuditoria($request),
                    'entidad_tipo' => 'horario_checada',
                    'entidad_id'   => (int) $horario->id,
                    'accion'       => 'crear',
                    'resultado'    => 'exitoso',
                    'descripcion'  =>
                    'Horario del checador creado.',
                    'datos_nuevos' => $horario->toArray(),
                ], $request);

                return $horario;
            });

        return response()->json([
            'ok'      => true,
            'message' => 'Horario creado correctamente.',
            'data'    => $horario,
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $data          = $this->validar($request, false);
        $confirmacion  = $request->validate([
            'token_impacto' => ['sometimes', 'required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ]);
        $administrator = $this->administrator($request);
        $horario       = ChecadorHorarioPlantilla::query()
            ->where('id', (int) $id)
            ->where(
                'id_portal',
                (int) $administrator->id_portal
            )
            ->first();

        if (! $horario || (isset($data['id_cliente']) && (int) $data['id_cliente'] !== (int) $horario->id_cliente)) {
            return response()->json([
                'ok'      => false,
                'message' => 'El horario no existe.',
            ], 404);
        }
        $this->clientScope->authorizeRequestedClients(
            $administrator,
            [(int) $horario->id_cliente]
        );

        $db = DB::connection('portal_main');
        $horario = $db->transaction(function () use (
            $db, $horario, $data, $confirmacion, $administrator, $request
        ) {
            // Mismo orden de bloqueo que las escrituras de asignaciones 360 e Interna.
            if (!$db->table('cliente')->where('id_portal', (int) $administrator->id_portal)
                ->where('id', (int) $horario->id_cliente)->lockForUpdate()->first(['id'])) {
                throw new AuthorizationException('Sucursal no disponible.');
            }
            $horario = ChecadorHorarioPlantilla::query()
                ->where('id', $horario->id)
                ->where('id_portal', (int) $administrator->id_portal)
                ->where('id_cliente', (int) $horario->id_cliente)
                ->lockForUpdate()
                ->firstOrFail();

            $impacto = $this->calcularImpactoHorario($db, $horario);
            $token = $confirmacion['token_impacto'] ?? null;
            if (($impacto['requiere_confirmacion'] || $token !== null)
                && ($token === null || !hash_equals($impacto['token_impacto'], $token))) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'ok' => false, 'code' => 'schedule_impact_confirmation_required',
                    'message' => 'Consulta y confirma el impacto actual antes de guardar.',
                    'data' => $impacto,
                ], 409));
            }

            $datosAnteriores = $horario->toArray();
            $cambios = $this->prepararEdicion($db, $horario, $data);
            $horario->update($cambios['cabecera']);
            foreach ($cambios['detalles'] as $dia => $valores) {
                $detalle = $horario->detalles->firstWhere('dia_semana', $dia);
                foreach ($valores as $campo => $valor) $detalle->$campo = $valor;
                if ($detalle->isDirty()) $detalle->save();
            }

            $horario = $horario->fresh('detalles');

            $datosNuevos = $horario->toArray();

            $this->auditoria->registrarObligatorio([
                'id_portal'        =>
                (int) $administrator->id_portal,
                'id_cliente'       =>
                (int) $horario->id_cliente,
                'actor_tipo'       => 'administrador',
                'actor_id'         => (int) $administrator->id,
                'actor_nombre'     =>
                $this->administratorName($administrator),
                'modulo'           => $this->moduloAuditoria($request),
                'entidad_tipo'     => 'horario_checada',
                'entidad_id'       => (int) $horario->id,
                'accion'           => 'actualizar',
                'resultado'        => 'exitoso',
                'descripcion'      =>
                'Horario del checador actualizado.',
                'datos_anteriores' =>
                $datosAnteriores,
                'datos_nuevos'     =>
                $datosNuevos,
            ], $request);

            return $horario;
        });

        return response()->json([
            'ok'      => true,
            'message' => 'Horario actualizado correctamente.',
            'data'    => $horario,
        ]);
    }

    public function cambiarEstado(Request $request, $id)
    {
        $administrator = $this->administrator($request);
        $data          = $request->validate([
            'activo' => ['required', 'boolean'],
        ]);

        $horario = ChecadorHorarioPlantilla::query()
            ->where('id', $id)
            ->where(
                'id_portal',
                (int) $administrator->id_portal
            )
            ->first();

        if (! $horario) {
            return response()->json([
                'ok'      => false,
                'message' => 'El horario no existe.',
            ], 404);
        }
        $this->clientScope->authorizeRequestedClients(
            $administrator,
            [(int) $horario->id_cliente]
        );
        $horario = DB::connection('portal_main')->transaction(function () use (
            $horario, $data, $administrator, $request
        ) {
            $horario = ChecadorHorarioPlantilla::query()
                ->where('id', $horario->id)
                ->where('id_portal', (int) $administrator->id_portal)
                ->where('id_cliente', (int) $horario->id_cliente)
                ->lockForUpdate()
                ->firstOrFail();

            $estadoAnterior = (bool) $horario->activo;
            $estadoNuevo    = (bool) $data['activo'];
            $horario->update([
                'activo' => $estadoNuevo,
            ]);

            $horario->load('detalles');
            $this->auditoria->registrarObligatorio([
                'id_portal'        => (int) $administrator->id_portal,
                'id_cliente'       => (int) $horario->id_cliente,
                'actor_tipo'       => 'administrador',
                'actor_id'         => (int) $administrator->id,
                'actor_nombre'     => $this->administratorName($administrator),
                'modulo'           => 'comunicacion360',
                'entidad_tipo'     => 'horario_checada',
                'entidad_id'       => (int) $horario->id,
                'accion'           => 'cambiar_estado',
                'resultado'        => 'exitoso',
                'descripcion'      => $estadoNuevo
                    ? 'Horario de checada activado.'
                    : 'Horario de checada desactivado.',
                'datos_anteriores' => [
                    'activo' => $estadoAnterior,
                ],
                'datos_nuevos'     => [
                    'activo' => $estadoNuevo,
                ],
            ], $request);

            return $horario;
        });

        return response()->json([
            'ok'      => true,
            'message' => $data['activo']
                ? 'Horario activado correctamente.'
                : 'Horario desactivado correctamente.',
            'data'    => $horario,
        ]);
    }

    private function validar(
        Request $request,
        bool $requireClient
    ): array {
        return $request->validate([
            'id_cliente'                  => [
                $requireClient ? 'required' : 'sometimes',
                'integer',
                'min:1',
            ],
            'nombre'                      => ['required', 'string', 'max:150'],
            'descripcion'                 => ['nullable', 'string'],
            'timezone'                    => ['nullable', 'string', 'max:80'],
            'tolerancia_entrada_min'      => ['nullable', 'integer', 'min:0'],
            'tolerancia_salida_min'       => ['nullable', 'integer', 'min:0'],
            'permite_descanso'            => ['nullable', 'boolean'],
            'minutos_descanso_permitidos' => [
                'nullable',
                'integer',
                'min:0',
                'max:1440',
            ],
            'detalles'                    => $requireClient ? ['required', 'array'] : ['sometimes', 'required', 'array'],
            'detalles.*.dia_semana'       => ['required', 'integer', 'between:0,6'],
            'detalles.*.labora'           => ['required', 'boolean'],
            'detalles.*.hora_entrada'     => ['nullable', 'date_format:H:i'],
            'detalles.*.hora_salida'      => ['nullable', 'date_format:H:i'],
            'detalles.*.descanso_inicio'  => ['nullable', 'date_format:H:i'],
            'detalles.*.descanso_fin'     => ['nullable', 'date_format:H:i'],
            'detalles.*.orden'            => ['nullable', 'integer', 'min:0'],
        ]);
    }

    /** Edición semanal sin recrear filas ni descartar datos que el formulario no representa. */
    private function prepararEdicion($db, ChecadorHorarioPlantilla $horario, array $data): array
    {
        $error = static function (string $campo, string $mensaje): never {
            throw \Illuminate\Validation\ValidationException::withMessages([$campo => $mensaje]);
        };
        $nombre = trim($data['nombre']);
        if ($nombre === '') $error('nombre', 'Indica el nombre del horario.');
        $cabecera = ['nombre' => $nombre];
        foreach (['descripcion', 'timezone', 'tolerancia_entrada_min', 'tolerancia_salida_min',
            'permite_descanso', 'minutos_descanso_permitidos'] as $campo) {
            if (array_key_exists($campo, $data) && ($campo === 'descripcion' || $data[$campo] !== null)) {
                $cabecera[$campo] = $data[$campo];
            }
        }
        if (isset($cabecera['timezone']) && $cabecera['timezone'] !== $horario->timezone) {
            $zona = $cabecera['timezone'];
            if (!in_array($zona, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)
                || !$db->table('checador_timezones')->where('activo', 1)->where('codigo', $zona)->exists()) {
                $error('timezone', 'Selecciona una zona horaria activa del catálogo.');
            }
        }
        foreach (['tolerancia_entrada_min', 'tolerancia_salida_min'] as $campo) {
            if (isset($cabecera[$campo]) && (int) $cabecera[$campo] > 1440
                && (int) $cabecera[$campo] !== (int) $horario->$campo) {
                $error($campo, 'La tolerancia no puede superar 1440 minutos.');
            }
        }
        $existentes = $horario->detalles;
        $simple = $existentes->count() === 7 && $existentes->pluck('dia_semana')->unique()->count() === 7
            && !$existentes->contains(fn ($d) => $d->descanso_inicio !== null || $d->descanso_fin !== null
                || ($d->labora && (!$d->hora_entrada || !$d->hora_salida || $d->hora_entrada === $d->hora_salida))
                || ($d->hora_entrada && strlen((string) $d->hora_entrada) > 5 && substr((string) $d->hora_entrada, 6) !== '00')
                || ($d->hora_salida && strlen((string) $d->hora_salida) > 5 && substr((string) $d->hora_salida, 6) !== '00'));
        $operativo = false;
        foreach (['timezone', 'tolerancia_entrada_min', 'tolerancia_salida_min', 'permite_descanso', 'minutos_descanso_permitidos'] as $campo) {
            if (!array_key_exists($campo, $cabecera)) continue;
            if ($campo === 'timezone' ? $cabecera[$campo] !== $horario->$campo
                : (int) $cabecera[$campo] !== (int) $horario->$campo) $operativo = true;
        }
        if (!$simple) {
            // Los formularios semanales no representan todos los horarios especiales.
            // Se permite corregir nombre/descripción sin tocar sus detalles.
            if (isset($data['detalles']) || $operativo) {
                $error('detalles', 'Este horario especial requiere conservar su estructura. Puedes editar su nombre y descripción sin enviar detalles.');
            }
            return ['cabecera' => $cabecera, 'detalles' => []];
        }
        if (!isset($data['detalles']) && !$operativo) return ['cabecera' => $cabecera, 'detalles' => []];

        $detalles = $data['detalles'] ?? $existentes->map(fn ($d) => [
            'dia_semana' => $d->dia_semana, 'labora' => $d->labora,
            'hora_entrada' => $d->hora_entrada ? substr((string) $d->hora_entrada, 0, 5) : null,
            'hora_salida' => $d->hora_salida ? substr((string) $d->hora_salida, 0, 5) : null,
        ])->all();
        if (count($detalles) !== 7 || count(array_unique(array_column($detalles, 'dia_semana'))) !== 7) {
            $error('detalles', 'Configura los siete días de la semana sin duplicados.');
        }
        $permite = (bool) ($cabecera['permite_descanso'] ?? $horario->permite_descanso);
        $descanso = (int) ($cabecera['minutos_descanso_permitidos'] ?? $horario->minutos_descanso_permitidos);
        $minutos = static fn (string $h): int => (int) substr($h, 0, 2) * 60 + (int) substr($h, 3, 2);
        $laborables = 0; $resultado = [];
        foreach ($detalles as $i => $d) {
            $dia = (int) $d['dia_semana'];
            $original = $existentes->firstWhere('dia_semana', $dia);
            if (!$original || !empty($d['descanso_inicio']) || !empty($d['descanso_fin'])) {
                $error('detalles', 'El formulario semanal no permite modificar esta estructura de descansos.');
            }
            $labora = (bool) $d['labora'];
            $entrada = $labora ? ($d['hora_entrada'] ?? null) : null;
            $salida = $labora ? ($d['hora_salida'] ?? null) : null;
            if ($labora) {
                $laborables++;
                if (!$entrada || !$salida || $entrada === $salida) $error("detalles.$i.hora_salida", 'Indica entrada y salida distintas para el día laborable.');
                $duracion = ($minutos($salida) - $minutos($entrada) + 1440) % 1440;
                if ($permite && $descanso >= $duracion) $error('minutos_descanso_permitidos', 'El descanso debe ser menor a la jornada.');
            }
            // Comparar con el valor persistido en formato TIME para evitar escrituras innecesarias.
            $resultado[$dia] = [
                'labora' => $labora ? 1 : 0,
                'hora_entrada' => $entrada !== null ? $entrada.':00' : null,
                'hora_salida' => $salida !== null ? $salida.':00' : null,
            ];
        }
        if (!$laborables) $error('detalles', 'Configura al menos un día laborable.');
        return ['cabecera' => $cabecera, 'detalles' => $resultado];
    }

    private function moduloAuditoria(Request $request): string
    {
        return $request->attributes->get('horario_modulo') === 'comunicacion' ? 'comunicacion' : 'comunicacion360';
    }

    private function guardarDetalles(ChecadorHorarioPlantilla $horario, array $detalles): void
    {
        foreach ($detalles as $index => $detalle) {
            $labora = (bool) ($detalle['labora'] ?? false);

            $horario->detalles()->create([
                'dia_semana'      => $detalle['dia_semana'],
                'labora'          => $labora ? 1 : 0,
                'hora_entrada'    => $labora ? ($detalle['hora_entrada'] ?? null) : null,
                'hora_salida'     => $labora ? ($detalle['hora_salida'] ?? null) : null,
                'descanso_inicio' => null,
                'descanso_fin'    => null,
                'orden'           => $detalle['orden'] ?? $index,
            ]);
        }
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

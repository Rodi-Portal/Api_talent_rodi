<?php
namespace App\Http\Controllers\Api\Empleado;

use App\Http\Controllers\Controller;
use App\Models\CalendarioEvento;
use App\Models\Empleado;
use App\Services\Documents\EmployeeDocumentPathService;
use App\Services\Checador\ChecadorHorarioResolverService;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class EmpleadoIncidenciasController extends Controller
{
    private const DOCUMENT_CATEGORY = '_incidencias';

    public function __construct(
        private readonly EmployeeDocumentPathService $documentPaths
    ) {
    }

    public function store(Request $request)
    {
        $conn = 'portal_main';

        $employee = $request->user();

        if (! $employee) {
            return response()->json([
                'message' => 'Unauthorized',
            ], 401);
        }

        /* =========================
           VALIDACIÓN
        ========================= */

        $data = $request->validate([
            'tipo_evento_id' => 'required|integer|exists:portal_main.eventos_option,id',
            'fechaInicio'    => 'required|date|after_or_equal:today',
            'fechaFin'       => 'required|date|after_or_equal:fechaInicio',
            'comentario'     => 'nullable|string|max:1000',
            'hora_inicio'    => 'required_if:tipo_evento_id,9|nullable|date_format:H:i',
            'hora_fin'       => 'required_if:tipo_evento_id,9|nullable|date_format:H:i',

            'evidencia'      => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);

        $writtenFile = null;
        DB::connection($conn)->beginTransaction();
        try {
            $activo = DB::connection($conn)->table('empleados')->where('id', (int)$employee->id)
                ->where('id_portal', (int)$employee->id_portal)->where('id_cliente', (int)$employee->id_cliente)
                ->where('status',1)->where(fn($q)=>$q->whereNull('eliminado')->orWhere('eliminado',0))->lockForUpdate()->first(['id']);
            if (!$activo) throw ValidationException::withMessages(['tipo_evento_id'=>'El colaborador no esta activo.']);

            // Resolver la politica de la fecha solicitada antes de escribir archivos o eventos.
            $asignacion = $this->asignacionSolicitud($employee, $data['fechaInicio'], $data['fechaFin']);
            $tipoAutorizado = DB::connection($conn)->table('eventos_option')
                ->where('id', (int) $data['tipo_evento_id'])
                ->where(fn ($q) => $q->whereNull('id_portal')->orWhere('id_portal', (int) $employee->id_portal))->exists();
            $aprobadoresPlantilla = DB::connection($conn)->table('checador_checada_plantilla_aprobadores as pa')
                ->leftJoin('empleados as e', 'e.id', '=', 'pa.id_empleado_aprobador')
                ->where('pa.id_plantilla', (int) $asignacion->id_plantilla_checada)
                ->where('pa.tipo_evento_id', (int) $data['tipo_evento_id'])->where('pa.activo', 1)
                ->orderBy('pa.nivel')->get(['pa.*', 'e.id_portal as aprobador_portal', 'e.status as aprobador_status', 'e.eliminado as aprobador_eliminado']);
            // No suprimir un aprobador inactivo: eso podria reducir los niveles requeridos.
            if (!$tipoAutorizado || $aprobadoresPlantilla->isEmpty() || $aprobadoresPlantilla->contains(fn ($a) =>
                (int)$a->aprobador_portal !== (int)$employee->id_portal || (int)$a->aprobador_status !== 1 || (int)$a->aprobador_eliminado !== 0)) {
                throw ValidationException::withMessages(['tipo_evento_id' => 'No hay aprobadores activos para este tipo de evento en la politica vigente.']);
            }

            $extra = (int)$data['tipo_evento_id'] === 9;
            $resultadoExtra = null; $bloques = [];
            if ($extra) {
                if (Carbon::parse($data['fechaInicio'])->toDateString() !== Carbon::parse($data['fechaFin'])->toDateString()) {
                    throw ValidationException::withMessages(['fechaFin'=>'Las horas extra requieren una sola fecha. Separa los cruces de medianoche.']);
                }
                $fecha = Carbon::parse($data['fechaInicio'])->toDateString();
                $enMinutos = static fn(string $hora): int => 60*(int)substr($hora,0,2)+(int)substr($hora,3,2);
                $minutos = $enMinutos($data['hora_fin']) - $enMinutos($data['hora_inicio']);
                // La duracion es solicitada, no evidencia de checadas ni autorizacion.
                $resultadoExtra = app(\App\Services\ChecadorHorasExtraService::class)->registrar([
                    'id_usuario'=>null,'id_portal'=>(int)$employee->id_portal,'id_cliente'=>(int)$employee->id_cliente,
                    'fecha'=>$fecha,'hora_inicio'=>$data['hora_inicio'],'hora_fin'=>$data['hora_fin'],'minutos_aprobados'=>$minutos,
                    'modo_aprobacion'=>'flujo_aprobadores','impacta_prenomina'=>true,'descripcion'=>$data['comentario']??null,
                    'registrado_por'=>'empleado','registrado_desde'=>'miportal','registrado_por_empleado_id'=>(int)$employee->id,
                    'origen_evento'=>'checador','auto_aprobar_solicitante'=>false,
                ],$employee);
            } else {
                $calendario=app(\App\Services\Asistencia\CalendarioLaboralCompartido::class);
                $validos=$calendario::seleccionar($calendario->resolver((int)$employee->id_portal,(int)$employee->id_cliente,(int)$employee->id,$data['fechaInicio'],$data['fechaFin']));
                foreach ($validos as $fecha) {
                    $last=count($bloques)-1;
                    if ($last>=0 && Carbon::parse($bloques[$last]['fin'])->addDay()->toDateString()===$fecha) $bloques[$last]['fin']=$fecha;
                    else $bloques[]=['inicio'=>$fecha,'fin'=>$fecha];
                }
                if (!$bloques) throw ValidationException::withMessages(['fechaInicio'=>'Las fechas solicitadas no contienen dias laborables.']);
            }

            /* =========================
               SUBIR EVIDENCIA
            ========================= */

            $archivo = null;

            if ($request->hasFile('evidencia')) {

                $file             = $request->file('evidencia');
                $documentEmployee = Empleado::query()
                    ->find((int) $employee->id);

                if (! $documentEmployee) {
                    throw new RuntimeException(
                        'No se pudo resolver el empleado para almacenar la evidencia.'
                    );
                }

                $documentsPath = rtrim(
                    (string) config('paths.documents_path'),
                    '/\\'
                );

                if ($documentsPath === '') {
                    throw new RuntimeException(
                        'La infraestructura documental nueva no está configurada.'
                    );
                }

                $relativeDirectory = $this->documentPaths->uploadFolder(
                    self::DOCUMENT_CATEGORY,
                    $documentEmployee
                );

                $fileName = Str::uuid()
                . '.'
                . strtolower($file->getClientOriginalExtension());

                $archivo = $this->documentPaths->storedPath(
                    self::DOCUMENT_CATEGORY,
                    $documentEmployee,
                    $fileName
                );

                $fullPath = $documentsPath
                . DIRECTORY_SEPARATOR
                . str_replace(
                    '/',
                    DIRECTORY_SEPARATOR,
                    $relativeDirectory
                );

                if (
                    ! is_dir($fullPath)
                    && ! @mkdir($fullPath, 0775, true)
                    && ! is_dir($fullPath)
                ) {
                    throw new RuntimeException(
                        'No se pudo crear el directorio de incidencias.'
                    );
                }

                $file->move($fullPath, $fileName);
                $writtenFile = $fullPath . DIRECTORY_SEPARATOR . $fileName;

                @chmod(
                    $fullPath . DIRECTORY_SEPARATOR . $fileName,
                    0664
                );

            }

            if ($resultadoExtra !== null) {
                $eventoId=(int)$resultadoExtra['evento_id'];
                if ($archivo !== null) DB::connection($conn)->table('calendario_eventos')->where('id',$eventoId)->update(['archivo'=>$archivo]);
                DB::connection($conn)->commit();
                return response()->json(['success'=>true,'eventos'=>[$eventoId],'archivo'=>$archivo]);
            }
            /* =========================
               CREAR EVENTO
            ========================= */
            $eventos = [];

            foreach ($bloques as $bloque) {

                $dias = (int) Carbon::parse($bloque['inicio'])->diffInDays(Carbon::parse($bloque['fin']), true) + 1;

                $eventoId = DB::connection($conn)->table('calendario_eventos')->insertGetId([

                    'id_empleado'         => $employee->id,
                    'id_usuario'          => null,
                    'id_portal'           => (int) $employee->id_portal,
                    'id_cliente'          => (int) $employee->id_cliente,
                    'inicio'              => $bloque['inicio'],
                    'fin'                 => $bloque['fin'],
                    'dias_evento'         => $dias,
                    'descripcion'         => $data['comentario'] ?? null,
                    'archivo'             => $archivo,
                    'id_tipo'             => (int) $data['tipo_evento_id'],
                    'estado_aprobacion'   => 'pendiente',
                    'requiere_aprobacion' => 1,
                    'origen_evento'       => 'checador',
                    'estado'              => 1,
                    'eliminado'           => 0,
                    'created_at'          => now(),
                    'updated_at'          => now(),

                ]);

                $eventos[] = $eventoId;
            }

            /* =========================
               REGISTRAR APROBADORES
            ========================= */

            foreach ($eventos as $eventoId) {

                $nivel = 1;

                foreach ($aprobadoresPlantilla as $aprobador) {
                    DB::connection($conn)->table('checador_evento_aprobaciones')->insert([
                        'id_portal'               => (int) $employee->id_portal,
                        'id_cliente'              => (int) $employee->id_cliente,
                        'id_evento'               => $eventoId,
                        'tipo_evento_id'          => (int) $data['tipo_evento_id'],
                        'id_empleado_solicitante' => (int) $employee->id,
                        'id_empleado_aprobador'   => (int) $aprobador->id_empleado_aprobador,
                        'nivel'                   => (int) $aprobador->nivel,
                        'estatus'                 => 'pendiente',
                        'created_at'              => now(),
                        'updated_at'              => now(),
                    ]);
                }
            }

            DB::connection($conn)->commit();

            return response()->json([
                'success' => true,
                'eventos' => $eventos,
                'archivo' => $archivo,
            ]);

        } catch (ValidationException $e) {
            DB::connection($conn)->rollBack();
            if ($writtenFile && is_file($writtenFile)) @unlink($writtenFile);
            throw $e;
        } catch (\DomainException $e) {
            DB::connection($conn)->rollBack();
            if ($writtenFile && is_file($writtenFile)) @unlink($writtenFile);
            throw ValidationException::withMessages(['tipo_evento_id'=>$e->getMessage()]);
        } catch (\Throwable $e) {
            DB::connection($conn)->rollBack();
            if ($writtenFile && is_file($writtenFile)) @unlink($writtenFile);
            report($e);
            return response()->json(['error'=>true,'message'=>'No fue posible registrar la solicitud.'],500);

        }

    }
    public function index(Request $request)
    {
        $employee = $request->user();
        if (! $employee) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        $eventos = CalendarioEvento::with('tipo:id,name,color')
            ->where('id_empleado', $employee->id)
            ->where('id_portal', (int) $employee->id_portal)
            ->where('eliminado', 0)
            ->orderBy('inicio', 'desc')
            ->get();

        $extras = \App\Services\Asistencia\DetalleHorasExtraLectura::porEventos(
            $eventos->filter(fn ($evento) => (int) $evento->id_tipo === 9)->pluck('id')
        );
        $data = $eventos->map(function ($evento) use ($extras) {

            return [
                'id'                  => $evento->id,
                'tipo_evento_id'      => $evento->id_tipo,
                'detalle'             => $extras[$evento->id] ?? null,
                'tipo'                => $evento->tipo?->name,
                'color'               => $evento->tipo?->color,
                'fecha'               => $evento->inicio,
                'fechaFin'            => $evento->fin,
                'estado'              => $evento->estado_aprobacion ?: $this->mapEstado($evento->estado),
                'estado_operativo'    => $this->mapEstado($evento->estado),
                'estado_aprobacion'   => $evento->estado_aprobacion,
                'requiere_aprobacion' => (bool) $evento->requiere_aprobacion,
                'origen_evento'       => $evento->origen_evento,
                'comentario'          => $evento->descripcion,
                'archivo'             => $evento->archivo,
                'created_at'          => $evento->created_at,
            ];

        });

        return response()->json([
            'success' => true,
            'data'    => $data,
        ]);
    }
    private function mapEstado($estado)
    {
        return match ($estado) {
            1       => 'pendiente',
            2       => 'aprobado',
            3       => 'rechazado',
            default => 'pendiente',
        };
    }
    private function generarBloquesLaborales($inicio, $fin, $diasDescanso, $festivos)
    {
        $bloques = [];

        $fecha = Carbon::parse($inicio);
        $fin   = Carbon::parse($fin);

        $bloqueInicio = null;

        while ($fecha <= $fin) {

            $dow  = $fecha->dayOfWeek;
            $date = $fecha->toDateString();

            $esDescanso = in_array($dow, $diasDescanso, true);
            $esFestivo  = in_array($date, $festivos, true);

            if (! $esDescanso && ! $esFestivo) {

                if (! $bloqueInicio) {
                    $bloqueInicio = $date;
                }

            } else {

                if ($bloqueInicio) {

                    $bloques[] = [
                        'inicio' => $bloqueInicio,
                        'fin'    => $fecha->copy()->subDay()->toDateString(),
                    ];

                    $bloqueInicio = null;
                }

            }

            $fecha->addDay();
        }

        if ($bloqueInicio) {

            $bloques[] = [
                'inicio' => $bloqueInicio,
                'fin'    => $fin->toDateString(),
            ];
        }

        return $bloques;
    }
    private function getDiasDescansoEmpleado($employee)
    {
        $laborales = DB::connection('portal_main')
            ->table('laborales_empleado')
            ->where('id_empleado', (int) $employee->id)
            ->first(['dias_descanso']);

        if (! $laborales || $laborales->dias_descanso === null) {
            return [];
        }

        $dias = $laborales->dias_descanso;

        /*
     * Query Builder devuelve el JSON como string.
     * Lo convertimos a array antes de procesarlo.
     */
        if (is_string($dias)) {
            $dias = json_decode($dias, true);
        }

        if (! is_array($dias)) {
            return [];
        }

        $map = [
            'Domingo'   => 0,
            'Lunes'     => 1,
            'Martes'    => 2,
            'Miércoles' => 3,
            'Jueves'    => 4,
            'Viernes'   => 5,
            'Sábado'    => 6,
        ];

        $numeros = [];

        foreach ($dias as $dia) {
            if (isset($map[$dia])) {
                $numeros[] = $map[$dia];
            }
        }

        return array_values(array_unique($numeros));
    }

    private function politicaActiva(object $employee, object $asignacion): bool
    {
        return DB::connection('portal_main')->table('checador_checada_plantillas')
            ->where('id', (int) $asignacion->id_plantilla_checada)
            ->where('id_portal', (int) $employee->id_portal)
            ->where('id_cliente', (int) $employee->id_cliente)->where('activo', 1)->exists();
    }

    private function asignacionSolicitud(object $employee, string $inicio, string $fin): object
    {
        $resolver = app(ChecadorHorarioResolverService::class);
        $portal = (int) $employee->id_portal; $cliente = (int) $employee->id_cliente; $id = (int) $employee->id;
        $desde = Carbon::parse($inicio); $hasta = Carbon::parse($fin);
        $actual = $resolver->asignacionVigenteAhora($portal, $cliente, $id);
        $a = $resolver->asignacionEnFecha($portal, $cliente, $id, $desde);
        if (!$a || !$actual || (int)$a->id_plantilla_checada !== (int)$actual->id_plantilla_checada
            || !$this->politicaActiva($employee, $a)
            || ($a->fecha_fin !== null && substr((string)$a->fecha_fin, 0, 10) < $hasta->toDateString())) {
            throw ValidationException::withMessages(['fechaInicio' => 'La politica vigente no cubre todo el periodo solicitado. Consulta a Recursos Humanos.']);
        }
        $conflicto = DB::connection('portal_main')->table('checador_asignaciones')
            ->where('id_portal', $portal)->where('id_cliente', $cliente)->where('id_empleado', $id)
            ->where('activa', 1)->where('id_plantilla_checada', '<>', (int)$a->id_plantilla_checada)
            ->where('prioridad', '>=', (int)$a->prioridad)->where('fecha_inicio', '<=', $hasta->toDateString())
            ->where(fn ($q) => $q->whereNull('fecha_fin')->orWhere('fecha_fin', '>=', $desde->toDateString()))->exists();
        if ($conflicto) {
            throw ValidationException::withMessages(['fechaInicio' => 'El periodo incluye un cambio o conflicto de politica. Consulta a Recursos Humanos.']);
        }
        return $a;
    }

    public function contexto(Request $request)
    {
        $conn = 'portal_main';

        $employee = $request->user();

        if (! $employee) {
            return response()->json([
                'ok'      => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $idEmpleado = (int) $employee->id;
        $idPortal   = (int) $employee->id_portal;
        $idCliente  = (int) $employee->id_cliente;

        $asignacion = app(ChecadorHorarioResolverService::class)
            ->asignacionVigenteAhora($idPortal, $idCliente, $idEmpleado);

        if (! $asignacion || !$this->politicaActiva($employee, $asignacion)) {
            return response()->json([
                'ok'   => true,
                'data' => [
                    'eventos'     => [],
                    'aprobadores' => [],
                ],
            ]);
        }

        $tipoEventoIds = DB::connection($conn)
            ->table('checador_checada_plantilla_aprobadores as pa')
            ->leftJoin('empleados as e', 'e.id', '=', 'pa.id_empleado_aprobador')
            ->where('pa.id_plantilla', (int) $asignacion->id_plantilla_checada)
            ->where('pa.activo', 1)
            ->get(['pa.tipo_evento_id', 'e.id_portal as aprobador_portal', 'e.status as aprobador_status', 'e.eliminado as aprobador_eliminado'])
            ->groupBy('tipo_evento_id')->filter(fn ($grupo) => $grupo->every(fn ($a) =>
                (int)$a->aprobador_portal === $idPortal && (int)$a->aprobador_status === 1 && (int)$a->aprobador_eliminado === 0))
            ->keys()
            ->unique()
            ->values();

        $eventos = DB::connection($conn)
            ->table('eventos_option')
            ->whereIn('id', $tipoEventoIds)
            ->where(function ($query) use ($idPortal) {
                $query->whereNull('id_portal')
                    ->orWhere('id_portal', $idPortal);
            })
            ->select([
                'id',
                'name',
                'color',
                'id_crol',
            ])
            ->orderBy('name')
            ->get();

        $aprobadores = DB::connection($conn)
            ->table('checador_checada_plantilla_aprobadores as pa')
            ->join('empleados as e', 'e.id', '=', 'pa.id_empleado_aprobador')
            ->where('pa.id_plantilla', (int) $asignacion->id_plantilla_checada)
            ->where('pa.activo', 1)->where('e.id_portal', $idPortal)->where('e.status', 1)
            ->where(fn ($q) => $q->whereNull('e.eliminado')->orWhere('e.eliminado', 0))
            ->whereIn('pa.tipo_evento_id', $eventos->pluck('id'))
            ->select([
                'pa.id',
                'pa.tipo_evento_id',
                'pa.id_empleado_aprobador',
                'pa.nivel',
                'pa.obligatorio',
                'e.nombre',
                'e.paterno',
                'e.materno',
            ])
            ->orderBy('pa.tipo_evento_id')
            ->orderBy('pa.nivel')
            ->get();

        return response()->json([
            'ok'   => true,
            'data' => [
                'eventos'     => $eventos,
                'aprobadores' => $aprobadores,
            ],
        ]);
    }

    public function evidencia(Request $request, int $id)
    {
        $employee = $request->user();

        if (! $employee) {
            return response()->json([
                'message' => 'Unauthorized',
            ], 401);
        }

        $evento = DB::connection('portal_main')
            ->table('calendario_eventos')
            ->where('id', $id)
            ->where('id_empleado', (int) $employee->id)
            ->where('id_portal', (int) $employee->id_portal)
            ->where('id_cliente', (int) $employee->id_cliente)
            ->where('eliminado', 0)
            ->first();

        if (! $evento) {
            return response()->json([
                'message' => 'Incidencia no encontrada.',
            ], 404);
        }

        if (empty($evento->archivo)) {
            return response()->json([
                'message' => 'La incidencia no tiene evidencia.',
            ], 404);
        }

        try {
            $absolutePath = $this->documentPaths->absolutePath(
                self::DOCUMENT_CATEGORY,
                (string) $evento->archivo
            );
        } catch (\InvalidArgumentException  | \RuntimeException $e) {
            return response()->json([
                'message' => 'La ruta de la evidencia no es válida.',
            ], 422);
        }

        $realFile = realpath($absolutePath);

        if (
            $realFile === false ||
            ! is_file($realFile)
        ) {
            return response()->json([
                'message' => 'Evidencia no encontrada en el servidor.',
            ], 404);
        }

        $mime = mime_content_type($realFile)
            ?: 'application/octet-stream';

        $allowedMimeTypes = [
            'application/pdf',
            'image/jpeg',
            'image/png',
        ];

        if (! in_array($mime, $allowedMimeTypes, true)) {
            return response()->json([
                'message' => 'El tipo de evidencia no está permitido.',
            ], 415);
        }

        return response()->file(
            $realFile,
            [
                'Content-Type'        => $mime,
                'Content-Disposition' =>
                'inline; filename="' . basename($realFile) . '"',
            ]
        );
    }
    public function actualizarEvidencia(Request $request, int $id)
    {
        $employee = $request->user();

        if (! $employee) {
            return response()->json([
                'message' => 'Unauthorized',
            ], 401);
        }

        $request->validate([
            'evidencia' => 'required|file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);

        $evento = DB::connection('portal_main')
            ->table('calendario_eventos')
            ->where('id', $id)
            ->where('id_empleado', (int) $employee->id)
            ->where('id_portal', (int) $employee->id_portal)
            ->where('id_cliente', (int) $employee->id_cliente)
            ->where('eliminado', 0)
            ->first();

        if (! $evento) {
            return response()->json([
                'message' => 'Incidencia no encontrada.',
            ], 404);
        }

        if (
            strtolower(trim((string) $evento->estado_aprobacion))
            !== 'pendiente'
        ) {
            return response()->json([
                'message' => 'La evidencia solo puede modificarse mientras la incidencia está pendiente.',
            ], 409);
        }

        $documentEmployee = Empleado::query()
            ->find((int) $employee->id);

        if (! $documentEmployee) {
            return response()->json([
                'message' => 'No se pudo resolver el empleado.',
            ], 404);
        }

        $documentsPath = rtrim(
            (string) config('paths.documents_path'),
            '/\\'
        );

        if ($documentsPath === '') {
            return response()->json([
                'message' => 'La infraestructura documental nueva no está configurada.',
            ], 500);
        }

        $file = $request->file('evidencia');

        $relativeDirectory = $this->documentPaths->uploadFolder(
            self::DOCUMENT_CATEGORY,
            $documentEmployee
        );

        $extension = strtolower(
            $file->getClientOriginalExtension()
        );

        $fileName = Str::uuid()
            . ($extension !== '' ? '.' . $extension : '');

        $storedPath = $this->documentPaths->storedPath(
            self::DOCUMENT_CATEGORY,
            $documentEmployee,
            $fileName
        );

        $absoluteDirectory = $documentsPath
        . DIRECTORY_SEPARATOR
        . str_replace(
            '/',
            DIRECTORY_SEPARATOR,
            $relativeDirectory
        );

        if (
            ! is_dir($absoluteDirectory)
            && ! @mkdir($absoluteDirectory, 0775, true)
            && ! is_dir($absoluteDirectory)
        ) {
            return response()->json([
                'message' => 'No se pudo crear el directorio de incidencias.',
            ], 500);
        }

        $file->move(
            $absoluteDirectory,
            $fileName
        );

        $absoluteFile = $absoluteDirectory
            . DIRECTORY_SEPARATOR
            . $fileName;

        @chmod($absoluteFile, 0664);

        /*
     * Revalidamos el estado en el UPDATE.
     * Así, si un administrador acaba de aprobar/rechazar
     * mientras se estaba subiendo el archivo, no permitimos
     * sobrescribir la evidencia.
     */
        $updated = DB::connection('portal_main')
            ->table('calendario_eventos')
            ->where('id', $id)
            ->where('id_empleado', (int) $employee->id)
            ->where('id_portal', (int) $employee->id_portal)
            ->where('id_cliente', (int) $employee->id_cliente)
            ->where('estado_aprobacion', 'pendiente')
            ->where('eliminado', 0)
            ->update([
                'archivo'    => $storedPath,
                'updated_at' => now(),
            ]);

        if ($updated === 0) {
            @unlink($absoluteFile);

            return response()->json([
                'message' => 'La incidencia ya no está pendiente.',
            ], 409);
        }

        return response()->json([
            'success' => true,
            'archivo' => $storedPath,
        ]);
    }
}

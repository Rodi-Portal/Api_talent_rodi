<?php
namespace App\Http\Controllers\Api\Empleado;

use App\Http\Controllers\Controller;
use App\Models\Comunicacion360\Checador\Checada;
use App\Services\Checador\AttendanceAbsenceBackfillService;
use App\Services\Checador\ChecadaEvidencePathService;
use App\Services\Checador\ChecadaRegistroService;
use App\Services\Checador\ChecadaValidationService;
use App\Services\Checador\ChecadorQrValidationService;
use App\Services\Checador\ChecadorRegularizacionService;
use App\Services\Checador\ChecadorHorarioResolverService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class EmpleadoChecadorController extends Controller
{
    public function contexto(Request $request)
    {
        $empleado = $request->user();

        $idEmpleado = (int) $empleado->id;
        $idPortal   = (int) $empleado->id_portal;
        $idCliente  = (int) $empleado->id_cliente;

        $asignacion = app(ChecadorHorarioResolverService::class)
            ->asignacionVigenteAhora($idPortal, $idCliente, $idEmpleado);

        $plantilla = null;

        if ($asignacion && $asignacion->id_plantilla_checada) {
            $plantilla = DB::connection('portal_main')
                ->table('checador_checada_plantillas')
                ->where('id', (int) $asignacion->id_plantilla_checada)
                ->where('id_portal', $idPortal)
                ->where('id_cliente', $idCliente)
                ->where('activo', 1)
                ->first();
        }

        $metodos = [];

        if ($plantilla) {
            $metodos = DB::connection('portal_main')
                ->table('checador_checada_plantilla_metodos as pm')
                ->join('checador_metodos as m', 'm.id', '=', 'pm.id_metodo')
                ->where('pm.id_plantilla', (int) $plantilla->id)
                ->where('pm.activo', 1)
                ->where('m.activo', 1)
                ->orderBy('pm.orden')
                ->select([
                    'm.id',
                    'm.clave',
                    'm.nombre',
                    'm.descripcion',
                    'm.requiere_gps',
                    'm.requiere_qr',
                    'm.requiere_foto',
                    'pm.obligatorio',
                    'pm.orden',
                ])
                ->get();
        }
        $ubicaciones = [];

        if ($plantilla) {
            $ubicaciones = DB::connection('portal_main')
                ->table('checador_checada_plantilla_ubicaciones as pu')
                ->join('checador_ubicaciones as u', 'u.id', '=', 'pu.id_ubicacion')
                ->where('pu.id_plantilla', (int) $plantilla->id)
                ->where('pu.activo', 1)
                ->where('u.activa', 1)
                ->select([
                    'u.id',
                    'u.nombre',
                    'u.descripcion',
                    'u.tipo_zona',
                    'u.latitud',
                    'u.longitud',
                    'u.radio_metros',
                    'u.polygon_json',
                    'u.direccion',
                    'u.referencia',
                    'pu.obligatorio',
                ])
                ->get();
        }
        $horarios = [];

        if ($plantilla) {
            $horarios = DB::connection('portal_main')
                ->table('checador_checada_plantilla_horarios as ph')
                ->join('checador_horario_plantillas as h', 'h.id', '=', 'ph.id_horario_plantilla')
                ->where('ph.id_plantilla', (int) $plantilla->id)
                ->where('ph.activo', 1)
                ->where('h.activo', 1)
                ->select([
                    'h.id',
                    'h.nombre',
                    'h.descripcion',
                    'h.timezone',
                    'h.tolerancia_entrada_min',
                    'h.tolerancia_salida_min',
                    'h.permite_descanso',
                    'h.activo',
                    'ph.obligatorio',
                ])
                ->get()
                ->map(function ($horario) {
                    $horario->detalles = DB::connection('portal_main')
                        ->table('checador_horario_detalles')
                        ->where('id_plantilla', (int) $horario->id)
                        ->orderBy('dia_semana')
                        ->orderBy('orden')
                        ->select([
                            'id',
                            'id_plantilla',
                            'dia_semana',
                            'labora',
                            'hora_entrada',
                            'hora_salida',
                            'descanso_inicio',
                            'descanso_fin',
                            'orden',
                        ])
                        ->get();

                    return $horario;
                });
        }
        /*  $this->cerrarJornadaPendienteSiAplica(
            $idPortal,
            $idCliente,
            $idEmpleado,
            Carbon::now('America/Mexico_City')
        );
        */
        $horarioAsignado   = null;
        $timezoneOperativo = config('app.timezone', 'UTC');

        if ($asignacion && ! empty($asignacion->id_plantilla_horario)) {
            $horarioAsignado = DB::connection('portal_main')
                ->table('checador_horario_plantillas')
                ->where('id', (int) $asignacion->id_plantilla_horario)
                ->where('id_portal', $idPortal)
                ->where('id_cliente', $idCliente)
                ->where('activo', 1)
                ->first();

            if ($horarioAsignado && ! empty($horarioAsignado->timezone)) {
                $timezoneOperativo = $horarioAsignado->timezone;
            }
        }

        $hoy           = Carbon::now($timezoneOperativo)->toDateString();
        $ultimaChecada = DB::connection('portal_main')
            ->table('checadas')
            ->where('id_portal', $idPortal)
            ->where('id_cliente', $idCliente)
            ->where('id_empleado', $idEmpleado)
            ->whereDate('fecha', $hoy)
            ->orderByDesc('check_time')
            ->first();

        $movimientosPermitidos = $this->resolverMovimientosPermitidos($ultimaChecada, $horarios);
        if ($ultimaChecada && $ultimaChecada->tipo === 'out' && $horarioAsignado
            && app(ChecadaValidationService::class)->jornadaDiurnaCerrada([
                'id_portal' => $idPortal,
                'id_cliente' => $idCliente,
                'id_empleado' => $idEmpleado,
            ], (int) $horarioAsignado->id, Carbon::now($timezoneOperativo))) {
            $movimientosPermitidos = [];
        }
        return response()->json([
            'ok'      => true,
            'message' => 'Contexto de checador obtenido correctamente.',
            'data'    => [
                'empleado'               => [
                    'id'         => $idEmpleado,
                    'nombre'     => $empleado->nombre,
                    'paterno'    => $empleado->paterno,
                    'materno'    => $empleado->materno,
                    'id_portal'  => $idPortal,
                    'id_cliente' => $idCliente,
                ],
                'asignacion'             => $asignacion,
                'plantilla'              => $plantilla,
                'metodos'                => $metodos,
                'ubicaciones'            => $ubicaciones,
                'horarios'               => $horarios,
                'ultima_checada'         => $ultimaChecada,
                'movimientos_permitidos' => $movimientosPermitidos,
                'ventanas_checadas' => $asignacion && $plantilla ? app(\App\Services\Checador\ReglasLaboralesService::class)->ventanas($asignacion) : null,
            ],
        ]);
    }

    public function historialHoy(Request $request)
    {
        $empleado = $request->user();

        if (! $empleado) {
            return response()->json([
                'ok'      => false,
                'code'    => 'unauthenticated',
                'message' => 'unauthenticated',
            ], 401);
        }

        $idEmpleado = (int) $empleado->id;
        $idPortal   = (int) $empleado->id_portal;
        $idCliente  = (int) $empleado->id_cliente;

        $asignacion = app(ChecadorHorarioResolverService::class)
            ->asignacionVigenteAhora($idPortal, $idCliente, $idEmpleado);

        $timezoneOperativo = config('app.timezone', 'UTC');

        if ($asignacion && ! empty($asignacion->id_plantilla_horario)) {
            $horarioAsignado = DB::connection('portal_main')
                ->table('checador_horario_plantillas')
                ->where('id', (int) $asignacion->id_plantilla_horario)
                ->where('id_portal', $idPortal)
                ->where('id_cliente', $idCliente)
                ->where('activo', 1)
                ->first();

            if ($horarioAsignado && ! empty($horarioAsignado->timezone)) {
                $timezoneOperativo = $horarioAsignado->timezone;
            }
        }

        $hoy      = Carbon::now($timezoneOperativo)->toDateString();
        $checadas = Checada::where('id_portal', $idPortal)
            ->where('id_cliente', $idCliente)
            ->where('id_empleado', $idEmpleado)
            ->where('fecha', $hoy)
            ->orderBy('check_time')
            ->get([
                'id',
                'fecha',
                'check_time',
                'tipo',
                'clase',
                'metodo_validacion',
                'estatus_validacion',
                'distancia_metros',
                'precision_metros',
                'observacion',
                'id_ubicacion',
            ]);
        $ultima       = $checadas->last();
        $estadoActual = $this->resolverEstadoActualEmpleado($ultima);
        return response()->json([
            'ok'      => true,
            'message' => 'Historial de checadas obtenido correctamente.',
            'data'    => [
                'fecha'         => $hoy,
                'checadas'      => $checadas,
                'estado_actual' => $estadoActual,
            ],
        ]);
    }
    private function resolverEstadoActualEmpleado($ultimaChecada): array
    {
        if (! $ultimaChecada) {
            return [
                'clave'   => 'not_arrived',
                'label'   => 'No ha llegado',
                'variant' => 'muted',
            ];
        }

        if ($ultimaChecada->tipo === 'in') {
            return [
                'clave'   => 'working',
                'label'   => 'Trabajando',
                'variant' => 'success',
            ];
        }

        if ($ultimaChecada->tipo === 'out') {
            if ($ultimaChecada->clase === 'meal') {
                return [
                    'clave'   => 'meal',
                    'label'   => 'En comida',
                    'variant' => 'warning',
                ];
            }

            if ($ultimaChecada->clase === 'break') {
                return [
                    'clave'   => 'break',
                    'label'   => 'En descanso',
                    'variant' => 'warning',
                ];
            }

            if ($ultimaChecada->clase === 'personal') {
                return [
                    'clave'   => 'personal',
                    'label'   => 'Salida personal',
                    'variant' => 'warning',
                ];
            }

            if ($ultimaChecada->clase === 'work') {
                return [
                    'clave'   => 'finished',
                    'label'   => 'Jornada finalizada',
                    'variant' => 'neutral',
                ];
            }
        }

        return [
            'clave'   => 'unknown',
            'label'   => 'Estado desconocido',
            'variant' => 'muted',
        ];
    }

    public function registrar(Request $request)
    {

        $empleado = $request->user();
        $ip       = $request->ip();
        if (! $empleado) {
            return response()->json([
                'ok'      => false,
                'code'    => 'unauthenticated',
                'message' => 'unauthenticated',
            ], 401);
        }

        $validator = Validator::make($request->all(), [
            'tipo'             => 'required|string|in:in,out',
            'clase'            => 'required|string|in:work,meal,break,personal,transfer,other',
            'metodo'           => 'required|string',

            'check_time'       => 'required|date',

            'latitud'          => 'nullable|numeric|between:-90,90',
            'longitud'         => 'nullable|numeric|between:-180,180',
            'precision_metros' => 'nullable|numeric',

            'qr_token'         => 'nullable|string',
            'foto'             => 'nullable|image|mimes:jpg,jpeg,png|max:4096',
            'metadata'         => 'nullable|string',

            'timezone'         => 'nullable|string',
            'device_info'      => 'nullable|string',
        ]);
        $validationService      = app(ChecadaValidationService::class);
        $registroService        = app(ChecadaRegistroService::class);
        $qrValidationService    = app(ChecadorQrValidationService::class);
        $regularizacionService  = app(ChecadorRegularizacionService::class);
        $absenceBackfillService = app(AttendanceAbsenceBackfillService::class);

        if ($validator->fails()) {
            return response()->json([
                'ok'      => false,
                'code'    => 'invalid_request',
                'message' => 'invalid_request',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $idEmpleado = (int) $empleado->id;
        $idPortal   = (int) $empleado->id_portal;
        $idCliente  = (int) $empleado->id_cliente;

        $asignacion = app(ChecadorHorarioResolverService::class)
            ->asignacionVigenteAhora($idPortal, $idCliente, $idEmpleado);

        if (! $asignacion) {
            return response()->json([
                'ok'      => false,
                'code'    => 'attendance_template_not_assigned',
                'message' => 'attendance_template_not_assigned',
            ], 422);
        }
        $plantilla = DB::connection('portal_main')
            ->table('checador_checada_plantillas')
            ->where('id', (int) $asignacion->id_plantilla_checada)
            ->where('id_portal', $idPortal)
            ->where('id_cliente', $idCliente)
            ->where('activo', 1)
            ->first();

        if (! $plantilla) {
            return response()->json([
                'ok'      => false,
                'code'    => 'attendance_template_inactive',
                'message' => 'attendance_template_inactive',
            ], 422);
        }
        $metodoSeleccionado = DB::connection('portal_main')
            ->table('checador_checada_plantilla_metodos as pm')
            ->join('checador_metodos as m', 'm.id', '=', 'pm.id_metodo')
            ->where('pm.id_plantilla', (int) $plantilla->id)
            ->where('pm.activo', 1)
            ->where('m.activo', 1)
            ->where('m.clave', $request->metodo)
            ->select([
                'm.id',
                'm.clave',
                'm.requiere_gps',
                'm.requiere_qr',
                'm.requiere_foto',
            ])
            ->first();

        if (! $metodoSeleccionado) {
            return response()->json([
                'ok'      => false,
                'code'    => 'attendance_method_not_allowed',
                'message' => 'attendance_method_not_allowed',
            ], 422);
        }

        $metodoRequiereGps     = (int) $metodoSeleccionado->requiere_gps === 1;
        $plantillaPermiteLibre = DB::connection('portal_main')
            ->table('checador_checada_plantilla_metodos as pm')
            ->join('checador_metodos as m', 'm.id', '=', 'pm.id_metodo')
            ->where('pm.id_plantilla', (int) $plantilla->id)
            ->where('pm.activo', 1)
            ->where('m.activo', 1)
            ->where('m.clave', 'libre')
            ->exists();
        $horario = DB::connection('portal_main')
            ->table('checador_horario_plantillas')
            ->where('id', (int) $asignacion->id_plantilla_horario)
            ->where('id_portal', $idPortal)
            ->where('id_cliente', $idCliente)
            ->where('activo', 1)
            ->select([
                'id',
                'timezone',
                'tolerancia_entrada_min',
                'tolerancia_salida_min',
                'permite_descanso',
            ])
            ->first();

        if (! $horario || empty($horario->timezone)) {
            return response()->json([
                'ok'      => false,
                'code'    => 'attendance_timezone_not_configured',
                'message' => 'attendance_timezone_not_configured',
            ], 422);
        }
        $timezone = $horario->timezone;

        /*
        * La hora oficial la determina el servidor usando
        * la zona horaria configurada en la plantilla.
        */
        $fechaHoraServidor = Carbon::now($timezone);

        /*
        * La hora del dispositivo se utiliza solamente para detectar
        * una configuración incorrecta o un intento de manipulación.
        */
        $fechaHoraDispositivo = Carbon::parse($request->check_time)
            ->setTimezone($timezone);

        $desfaseSegundos = (int) abs($fechaHoraServidor->diffInSeconds($fechaHoraDispositivo, false));

        if ($desfaseSegundos > 300) {
            return response()->json([
                'ok'      => false,
                'code'    => 'device_time_not_synchronized',
                'message' => 'device_time_not_synchronized',
                'data'    => [
                    'server_time'          => $fechaHoraServidor->toIso8601String(),
                    'device_time'          => $fechaHoraDispositivo->toIso8601String(),
                    'operational_timezone' => $timezone,
                    'difference_seconds'   => $desfaseSegundos,
                ],
            ], 422);
        }

/*
 * Toda la validación y el registro utilizan la hora del servidor.
 */
        $fechaHora = $fechaHoraServidor;
        /*
        $this->cerrarJornadaPendienteSiAplica(
            $idPortal,
            $idCliente,
            $idEmpleado,
            $fechaHora
        );

        $this->registrarFaltaSiAplica(
            $idPortal,
            $idCliente,
            $idEmpleado,
            $fechaHora->copy()->subDay()
        );
     */
        $ultimaChecada = Checada::where('id_portal', $idPortal)
            ->where('id_cliente', $idCliente)
            ->where('id_empleado', $idEmpleado)
            ->where('fecha', $fechaHora->toDateString())
            ->orderByDesc('check_time')
            ->first();

        if (! $ultimaChecada && $request->tipo !== 'in') {
            return response()->json([
                'ok'      => false,
                'code'    => 'checkin_required_first',
                'message' => 'checkin_required_first',
            ], 422);
        }

        if ($ultimaChecada && $ultimaChecada->tipo === $request->tipo) {
            return response()->json([
                'ok'      => false,
                'code'    => $request->tipo === 'in'
                    ? 'checkin_already_registered'
                    : 'checkout_already_registered',
                'message' => $request->tipo === 'in'
                    ? 'checkin_already_registered'
                    : 'checkout_already_registered',
            ], 422);
        }

        $detalleHorario = DB::connection('portal_main')
            ->table('checador_horario_detalles')
            ->where('id_plantilla', (int) $horario->id)
            ->where('dia_semana', (int) $fechaHora->dayOfWeek)
            ->where('labora', 1)
            ->orderBy('orden')
            ->first();

        if (
            $request->tipo === 'in' &&
            $request->clase === 'work' &&
            ! $detalleHorario
        ) {
            return response()->json([
                'ok'      => false,
                'code'    => 'non_working_day',
                'message' => 'non_working_day',
            ], 422);
        }

        $ubicacionDetectada = null;
        $distanciaDetectada = null;
        $estatusValidacion = 'valida';
        $observacionGeocerca = null;
        if (!in_array($request->metodo, ['gps','libre'], true)) {
            $ubicacionesPermitidas = DB::connection('portal_main')
                ->table('checador_checada_plantilla_ubicaciones as pu')
                ->join('checador_ubicaciones as u', 'u.id', '=', 'pu.id_ubicacion')
                ->where('pu.id_plantilla', (int) $plantilla->id)
                ->where('pu.activo', 1)
                ->where('u.activa', 1)
                ->select([
                    'u.id',
                    'u.nombre',
                    'u.tipo_zona',
                    'u.latitud',
                    'u.longitud',
                    'u.radio_metros',
                    'u.polygon_json',
                    'pu.obligatorio',
                ])
                ->get();

            $ubicacionDetectada  = null;
            $distanciaDetectada  = null;
            $estaDentroGeocerca  = false;
            $ubicacionMasCercana = null;
            $distanciaMenor      = null;

            foreach ($ubicacionesPermitidas as $ubicacion) {

                if ($ubicacion->tipo_zona !== 'circle') {
                    continue;
                }

                if (
                    $ubicacion->latitud === null ||
                    $ubicacion->longitud === null ||
                    $ubicacion->radio_metros === null
                ) {
                    continue;
                }
                $distancia = $this->calcularDistanciaMetros(
                    (float) $request->latitud,
                    (float) $request->longitud,
                    (float) $ubicacion->latitud,
                    (float) $ubicacion->longitud
                );

                if ($distanciaMenor === null || $distancia < $distanciaMenor) {
                    $distanciaMenor      = $distancia;
                    $ubicacionMasCercana = $ubicacion;
                }

                if ($distancia <= (float) $ubicacion->radio_metros) {
                    $estaDentroGeocerca = true;

                    $ubicacionDetectada = $ubicacion;

                    $distanciaDetectada = round($distancia, 2);

                    break;
                }
            }

            if (! $estaDentroGeocerca && $distanciaMenor !== null) {
                $distanciaDetectada = round($distanciaMenor, 2);
                $ubicacionDetectada = $ubicacionMasCercana;
            }

            $estatusValidacion   = 'valida';
            $observacionGeocerca = null;

            if (
                (int) $plantilla->requiere_ubicacion === 1 &&
                ! $estaDentroGeocerca
            ) {
                if ($plantillaPermiteLibre) {
                    $estatusValidacion   = 'advertida';
                    $observacionGeocerca = 'Checada registrada fuera de ubicación permitida. Permitida porque la plantilla permite checada libre.';
                } elseif ($metodoRequiereGps && $plantilla->regla_fuera_ubicacion === 'bloquear') {
                    return response()->json([
                        'ok'      => false,
                        'code'    => 'outside_allowed_location',
                        'message' => 'outside_allowed_location',
                    ], 422);
                } elseif ($metodoRequiereGps && $plantilla->regla_fuera_ubicacion === 'advertir') {
                    $estatusValidacion   = 'advertida';
                    $observacionGeocerca = 'Checada registrada fuera de ubicación permitida.';
                } elseif ($metodoRequiereGps && $plantilla->regla_fuera_ubicacion === 'permitir') {
                    $estatusValidacion   = 'valida';
                    $observacionGeocerca = 'Checada registrada fuera de ubicación permitida, permitida por regla de plantilla.';
                }
            }
        }
        $payloadValidacion = [
            'id_portal'        => $idPortal,
            'id_cliente'       => $idCliente,
            'id_empleado'      => $idEmpleado,

            'tipo'             => $request->tipo,
            'clase'            => $request->clase,

            'check_time'       => $fechaHora->format('Y-m-d H:i:s'),

            'latitud'          => $request->latitud,
            'longitud'         => $request->longitud,
            'precision_metros' => $request->precision_metros,

            'qr_token'         => $request->qr_token,
            'foto_base64'      => $request->hasFile('foto') ? 'archivo_recibido' : null,
            'timezone'         => $timezone,

            'origen'           => 'geoloc',

            'metodo'           => $request->metodo,
        ];
        $resultadoQr = null;

        if ($request->metodo === 'qr') {
            $resultadoQr = $qrValidationService->validarParaRegistroEmpleado(
                (string) $request->qr_token,
                $idPortal,
                $idCliente,
                (int) $plantilla->id,
                $request->latitud,
                $request->longitud,
                $request->precision_metros
            );

            if (! $resultadoQr['ok']) {
                return response()->json([
                    'ok'                 => false,
                    'code'               => $resultadoQr['code'],
                    'message'            => $resultadoQr['message'],
                    'estatus_validacion' => 'rechazada',

                    'data'               => [
                        'id_ubicacion'     => $resultadoQr['id_ubicacion'] ?? null,
                        'distancia_metros' => $resultadoQr['distancia_metros'] ?? null,
                        'radio_metros'     => $resultadoQr['radio_metros'] ?? null,
                        'precision_metros' => $resultadoQr['precision_metros'] ?? null,
                    ],
                ], $resultadoQr['status'] ?? 422);
            }
        }

        $resultadoValidacion = $validationService->validar($payloadValidacion);

        if (! $resultadoValidacion['ok']) {
            $this->registrarRechazoVentana($resultadoValidacion, $payloadValidacion);
            return response()->json(array_merge([
                'ok'                 => false,
                'code'               => $resultadoValidacion['code'] ?? null,
                'message'            => $resultadoValidacion['motivo'],
                'estatus_validacion' => $resultadoValidacion['estatus_validacion'] ?? 'rechazada',
            ], $resultadoValidacion['extra'] ?? []), 422);
        }
        if ((int) ($resultadoValidacion['id_asignacion'] ?? 0) !== (int) $asignacion->id) {
            return response()->json(['ok'=>false, 'code'=>'attendance_assignment_changed', 'message'=>'attendance_assignment_changed'], 422);
        }

        if ($resultadoQr !== null) {
            $resultadoValidacion['id_ubicacion'] =
                $resultadoQr['id_ubicacion'];

            $resultadoValidacion['distancia_metros'] =
                $resultadoQr['distancia_metros'];

            $resultadoValidacion['precision_metros'] =
                $resultadoQr['precision_metros'];

            $resultadoValidacion['latitud'] =
                $resultadoQr['latitud'];

            $resultadoValidacion['longitud'] =
                $resultadoQr['longitud'];

            $resultadoValidacion['estatus_validacion'] = 'valida';
            $resultadoValidacion['motivo']             =
                'valid_qr_for_employee';
        }

        $minutosRetardo = 0;

        $esPrimeraEntradaLaboral = ! Checada::where('id_portal', $idPortal)
            ->where('id_cliente', $idCliente)
            ->where('id_empleado', $idEmpleado)
            ->where('fecha', $fechaHora->toDateString())
            ->where('tipo', 'in')
            ->where('clase', 'work')
            ->exists();

        if (
            $detalleHorario &&
            $request->tipo === 'in' &&
            $request->clase === 'work' &&
            $esPrimeraEntradaLaboral &&
            ! empty($detalleHorario->hora_entrada)
        ) {
            $horaEntrada = Carbon::parse(
                $fechaHora->toDateString() . ' ' . $detalleHorario->hora_entrada,
                $timezone
            );

            $limiteEntrada = $horaEntrada->copy()->addMinutes(
                (int) ($horario->tolerancia_entrada_min ?? 0)
            );

            if ($fechaHora->greaterThan($limiteEntrada)) {
                $minutosRetardo = (int) $limiteEntrada->diffInMinutes($fechaHora, true);
            }
        }
        if ($request->clase === 'break' && (int) $horario->permite_descanso !== 1) {
            return response()->json([
                'ok'      => false,
                'code'    => 'break_not_allowed',
                'message' => 'break_not_allowed',
            ], 422);
        }

        $requiereFoto = DB::connection('portal_main')
            ->table('checador_checada_plantilla_metodos as pm')
            ->join('checador_metodos as m', 'm.id', '=', 'pm.id_metodo')
            ->where('pm.id_plantilla', (int) $plantilla->id)
            ->where('pm.activo', 1)
            ->where('m.activo', 1)
            ->where(function ($query) {
                $query->where('m.clave', 'foto')
                    ->orWhere('m.requiere_foto', 1);
            })
            ->exists();

        $requiereFotoParaMovimiento = $requiereFoto && $request->clase === 'work';

        if ($requiereFotoParaMovimiento && ! $request->hasFile('foto')) {
            return response()->json([
                'ok'      => false,
                'code'    => 'photo_required',
                'message' => 'photo_required',
            ], 422);
        }
        $evidenciaFoto = $this->guardarSelfieFile(
            $request,
            $idPortal,
            $idCliente,
            $idEmpleado,
            $fechaHora->toDateString()
        );

        $metadata = null;

        if (! empty($request->metadata)) {
            $metadata = json_decode($request->metadata, true);

            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($metadata)) {
                $metadata = [];
            }
        } else {
            $metadata = [];
        }

        $metadata['timezone_operativo']       = $timezone;
        $metadata['utc_offset_operativo']     = $fechaHora->format('P');
        $metadata['check_time_iso_operativo'] = $fechaHora->toIso8601String();
        $metadata['check_time_utc_recibido']  = $request->check_time;
        $metadata['timezone_dispositivo']     = $request->timezone;
        $metadata['check_time_dispositivo']   =
        $fechaHoraDispositivo->toIso8601String();

        $metadata['check_time_servidor'] =
        $fechaHoraServidor->toIso8601String();

        $metadata['desfase_segundos'] = $desfaseSegundos;

        $payloadValidacion['dispositivo']       = 'web';
        $payloadValidacion['origen']            = 'geoloc';
        $payloadValidacion['metodo_validacion'] = $request->metodo;
        $payloadValidacion['foto_path']         = $evidenciaFoto;
        if ($request->metodo === 'qr' && $resultadoQr !== null) {
            /*
     * No almacenamos el token QR completo.
     * Guardamos únicamente su huella SHA-256.
     */
            $payloadValidacion['qr_token'] = $resultadoQr['token_hash'];

            $metadata['qr'] = [
                'modo'         => $resultadoQr['payload']['modo'],
                'ubicacion_id' => $resultadoQr['id_ubicacion'],
                'generated_at' => $resultadoQr['payload']['generated_at'],
                'expires_at'   => $resultadoQr['payload']['expires_at'],
                'token_hash'   => $resultadoQr['token_hash'],
                'validado_en'  => now()->toIso8601String(),
            ];
        } else {
            $payloadValidacion['qr_token'] = null;
        }

        $payloadValidacion['device_info'] = $request->device_info;
        $resultadoAtomico                 = DB::connection('portal_main')->transaction(
            function () use (
                $request,
                $idPortal,
                $idCliente,
                $idEmpleado,
                $asignacion,
                $plantilla,
                $fechaHora,
                $validationService,
                $qrValidationService,
                $registroService,
                $absenceBackfillService,
                $payloadValidacion,
                $metadata,
                $ubicacionDetectada,
                $distanciaDetectada,
                $estatusValidacion,
                $observacionGeocerca,
            ) {
                /*
         * Bloqueamos la asignación del colaborador.
         * Todas las checadas concurrentes de este empleado
         * deberán esperar a que termine esta transacción.
         */
                $asignacionBloqueada = DB::connection('portal_main')
                    ->table('checador_asignaciones')
                    ->where('id', (int) $asignacion->id)
                    ->where('id_portal', $idPortal)
                    ->where('id_cliente', $idCliente)
                    ->where('id_empleado', $idEmpleado)
                    ->where('activa', 1)
                    ->lockForUpdate()
                    ->first();

                if (! $asignacionBloqueada ||
                    (int) (app(ChecadorHorarioResolverService::class)->asignacionEnFecha($idPortal, $idCliente, $idEmpleado, $fechaHora)->id ?? 0) !== (int) $asignacion->id) {
                    return [
                        'ok'      => false,
                        'code'    => 'attendance_assignment_changed',
                        'message' => 'attendance_assignment_changed',
                        'status'  => 422,
                    ];
                }

                $resultadoQrAtomico = null;

                /*
         * Volvemos a validar el QR dentro de la transacción.
         * La ubicación queda bloqueada hasta insertar la checada.
         */
                if ($request->metodo === 'qr') {
                    $resultadoQrAtomico =
                    $qrValidationService->validarParaRegistroEmpleado(
                        (string) $request->qr_token,
                        $idPortal,
                        $idCliente,
                        (int) $plantilla->id,
                        $request->latitud,
                        $request->longitud,
                        $request->precision_metros,
                        true
                    );

                    if (! $resultadoQrAtomico['ok']) {
                        return [
                            'ok'                 => false,
                            'code'               => $resultadoQrAtomico['code'],
                            'message'            => $resultadoQrAtomico['message'],
                            'status'             => $resultadoQrAtomico['status'] ?? 422,
                            'estatus_validacion' => 'rechazada',
                            'extra'              => [
                                'id_ubicacion'     =>
                                $resultadoQrAtomico['id_ubicacion'] ?? null,
                                'distancia_metros' =>
                                $resultadoQrAtomico['distancia_metros'] ?? null,
                                'radio_metros'     =>
                                $resultadoQrAtomico['radio_metros'] ?? null,
                                'precision_metros' =>
                                $resultadoQrAtomico['precision_metros'] ?? null,
                            ],
                        ];
                    }
                }

                /*
         * Repetimos la validación de secuencia mientras la
         * asignación permanece bloqueada.
         */
                $resultadoValidacionAtomica =
                $validationService->validar($payloadValidacion);

                if (! $resultadoValidacionAtomica['ok']) {
                    return [
                        'ok'                 => false,
                        'code'               =>
                        $resultadoValidacionAtomica['code'] ?? null,
                        'message'            =>
                        $resultadoValidacionAtomica['motivo'],
                        'status'             => 422,
                        'estatus_validacion' =>
                        $resultadoValidacionAtomica['estatus_validacion'] ?? 'rechazada',
                        'extra'              =>
                        $resultadoValidacionAtomica['extra'] ?? [],
                    ];
                }

                /*
         * Para QR, la ubicación válida es la contenida en el QR,
         * no cualquiera de las ubicaciones cercanas.
         */
                if ((int) ($resultadoValidacionAtomica['id_asignacion'] ?? 0) !== (int) $asignacion->id) {
                    return ['ok'=>false, 'code'=>'attendance_assignment_changed', 'message'=>'attendance_assignment_changed', 'status'=>422];
                }

                if ($resultadoQrAtomico !== null) {
                    $resultadoValidacionAtomica['id_ubicacion'] =
                        $resultadoQrAtomico['id_ubicacion'];

                    $resultadoValidacionAtomica['distancia_metros'] =
                        $resultadoQrAtomico['distancia_metros'];

                    $resultadoValidacionAtomica['precision_metros'] =
                        $resultadoQrAtomico['precision_metros'];

                    $resultadoValidacionAtomica['latitud'] =
                        $resultadoQrAtomico['latitud'];

                    $resultadoValidacionAtomica['longitud'] =
                        $resultadoQrAtomico['longitud'];

                    $resultadoValidacionAtomica['estatus_validacion'] = 'valida';
                    $resultadoValidacionAtomica['motivo']             =
                        'valid_qr_for_employee';
                }

                /*
                * Conservar la ubicación autorizada más cercana
                * y la distancia GPS cuando la validación no
                * haya proporcionado esos datos.
                *
                * No modificar validaciones QR ni sus resultados.
                */
                if (
                    $request->metodo !== 'qr' &&
                    $ubicacionDetectada !== null &&
                    $distanciaDetectada !== null
                ) {
                    $resultadoValidacionAtomica['id_ubicacion'] ??=
                    (int) $ubicacionDetectada->id;

                    $resultadoValidacionAtomica['distancia_metros'] ??=
                    (float) $distanciaDetectada;
                }

                /*
                * Conservar el resultado de la geocerca en la checada.
                *
                * La validación atómica controla la secuencia de movimientos,
                * mientras que la validación de geocerca determina si existe
                * una advertencia adicional por ubicación.
                *
                * No modificar el resultado de las validaciones QR.
                */
                if ($request->metodo !== 'qr') {

                    // Una advertencia de geocerca no debe perderse.
                    if ($estatusValidacion === 'advertida') {
                        $resultadoValidacionAtomica['estatus_validacion'] = 'advertida';
                    }

                    // Conservar el motivo original y agregar el de ubicación.
                    if (! empty($observacionGeocerca)) {
                        $motivoActual = trim(
                            (string) ($resultadoValidacionAtomica['motivo'] ?? '')
                        );

                        if (! str_contains($motivoActual, $observacionGeocerca)) {
                            $resultadoValidacionAtomica['motivo'] = $motivoActual !== ''
                                ? $motivoActual . ' | ' . $observacionGeocerca
                                : $observacionGeocerca;
                        }
                    }
                }

                $excepcionVentana = $resultadoValidacionAtomica['excepcion_ventana'] ?? null;
                if ($excepcionVentana) {
                    // No confiar en metadata del dispositivo ni convertir evidencia en autorización.
                    $metadata['excepcion_ventana'] = $excepcionVentana;
                    $resultadoValidacionAtomica['estatus_validacion'] = 'advertida';
                    $resultadoValidacionAtomica['motivo'] = $excepcionVentana['codigo'];
                } else {
                    unset($metadata['excepcion_ventana']);
                }

                unset($metadata['geocerca']);
                if (in_array($request->metodo, ['gps','libre'], true)) {
                    $metadata['geocerca'] = $resultadoValidacionAtomica['geocerca'];
                    $metadata['metodo_solicitado'] = $request->metodo;
                    $metadata['metodo'] = $resultadoValidacionAtomica['metodo_efectivo'];
                    $payloadValidacion['metodo_validacion'] = $resultadoValidacionAtomica['metodo_efectivo'];
                    if (!empty($resultadoValidacionAtomica['aviso_geocerca'])) {
                        $resultadoValidacionAtomica['motivo'] .= ' | ' . $resultadoValidacionAtomica['aviso_geocerca'];
                    } elseif (($resultadoValidacionAtomica['metodo_efectivo'] ?? null) === 'libre'
                        && ($resultadoValidacionAtomica['geocerca']['dentro'] ?? null) === false) {
                        // Evidencia informativa, no una advertencia de validacion.
                        $resultadoValidacionAtomica['motivo'] .= ' | attendance_free_outside_geofence';
                    }
                }

                $idChecada = $registroService->insertar(
                    $payloadValidacion,
                    $resultadoValidacionAtomica,
                    $metadata
                );

                $faltasCreadas = $absenceBackfillService->registrarPendientes(
                    $idPortal,
                    $idCliente,
                    $idEmpleado,
                    $fechaHora
                );

                return [
                    'ok'             => true,
                    'id_checada'     => $idChecada,
                    'faltas_creadas' => $faltasCreadas,
                    'excepcion_ventana' => $excepcionVentana,
                    'aviso_geocerca' => $resultadoValidacionAtomica['aviso_geocerca'] ?? null,
                ];
            },
            3
        );
        if (! $resultadoAtomico['ok']) {
            $this->registrarRechazoVentana($resultadoAtomico, $payloadValidacion);
            return response()->json(
                array_merge([
                    'ok'                 => false,
                    'code'               => $resultadoAtomico['code'],
                    'message'            => $resultadoAtomico['message'],
                    'estatus_validacion' =>
                    $resultadoAtomico['estatus_validacion'] ?? 'rechazada',
                ], $resultadoAtomico['extra'] ?? []),
                $resultadoAtomico['status'] ?? 422
            );
        }

        $idChecada = (int) $resultadoAtomico['id_checada'];

        $checada         = Checada::find($idChecada);
        $eventoRetardoId = null;

        if ($minutosRetardo > 0) {
            $eventoRetardoId = DB::connection('portal_main')
                ->table('calendario_eventos')
                ->insertGetId([
                    'id_usuario'           => null,
                    'id_empleado'          => $idEmpleado,
                    'id_portal'            => $idPortal,
                    'id_cliente'           => $idCliente,
                    'inicio'               => $fechaHora->toDateString(),
                    'fin'                  => $fechaHora->toDateString(),
                    'dias_evento'          => 1,
                    'descripcion'          => 'Retardo de ' . $minutosRetardo . ' minutos.',
                    'archivo'              => null,
                    'id_tipo'              => 5,
                    'tipo_incapacidad_sat' => null,
                    'eliminado'            => 0,
                    'estado'               => 2,
                    'created_at'           => now(),
                    'updated_at'           => now(),
                ]);

            $observaciones = [];

            if (! empty($checada->observacion)) {
                $observaciones[] = $checada->observacion;
            }

            $observaciones[] = 'Retardo de ' . $minutosRetardo . ' minutos. Evento calendario #' . $eventoRetardoId;

            $checada->observacion        = implode(' | ', $observaciones);
            $checada->estatus_validacion = 'advertida';
            $checada->save();
        }

        $warnings = [];
        if (!empty($resultadoAtomico['aviso_geocerca'])) {
            $warnings[] = $resultadoAtomico['aviso_geocerca'];
        }

        if (!empty($resultadoAtomico['excepcion_ventana'])) {
            $warnings[] = $resultadoAtomico['excepcion_ventana']['codigo'];
        }

        if (! empty($observacionGeocerca)) {
            $warnings[] = $observacionGeocerca;
        }

        if ($minutosRetardo > 0) {
            $warnings[] = 'Retardo de ' . $minutosRetardo . ' minutos.';
        }
        return response()->json([
            'ok'       => true,
            'code'     => count($warnings) > 0
                ? 'attendance_registered_with_warnings'
                : 'attendance_registered_successfully',
            'message'  => count($warnings) > 0
                ? 'attendance_registered_with_warnings'
                : 'attendance_registered_successfully',
            'warnings' => $warnings,
            'data'     => [
                'id'                => $checada->id,
                'tipo'              => $checada->tipo,
                'clase'             => $checada->clase,
                'metodo'            => $checada->metodo_validacion,
                'fecha'             => $checada->fecha,
                'check_time'        => $checada->check_time,
                'timezone'          => $checada->timezone,
                'evidencia_foto'    => $checada->evidencia_foto,
                'minutos_retardo'   => $minutosRetardo,
                'evento_retardo_id' => $eventoRetardoId,
            ],
        ]);
    }
    public function previewRegularizacionSalidaPendiente(Request $request)
    {
        $empleado = $request->user();

        if (! $empleado) {
            return response()->json([
                'ok'      => false,
                'code'    => 'unauthenticated',
                'message' => 'unauthenticated',
            ], 401);
        }

        $validator = Validator::make($request->all(), [
            'checkin_id'       => 'required|integer|min:1',
            'timezone'         => 'nullable|string',
            'device_info'      => 'nullable|string',
            'latitud'          => 'nullable|numeric',
            'longitud'         => 'nullable|numeric',
            'precision_metros' => 'nullable|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'ok'      => false,
                'code'    => 'invalid_request',
                'message' => 'invalid_request',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $service = app(ChecadorRegularizacionService::class);

        $resultado = $service->preview([
            'id_portal'        => (int) $empleado->id_portal,
            'id_cliente'       => (int) $empleado->id_cliente,
            'id_empleado'      => (int) $empleado->id,
            'checkin_id'       => (int) $request->checkin_id,
            'confirmed_at'     => now()->toDateTimeString(),
            'ip_address'       => $request->ip(),
            'device_info'      => $request->device_info,
            'timezone'         => $request->timezone,
            'latitud'          => $request->latitud,
            'longitud'         => $request->longitud,
            'precision_metros' => $request->precision_metros,
        ]);

        return response()->json($resultado, $resultado['ok'] ? 200 : 422);
    }
    public function confirmarRegularizacionSalidaPendiente(Request $request)
    {
        $empleado = $request->user();

        if (! $empleado) {
            return response()->json([
                'ok'      => false,
                'code'    => 'unauthenticated',
                'message' => 'unauthenticated',
            ], 401);
        }

        $validator = Validator::make($request->all(), [
            'checkin_id'       => 'required|integer|min:1',
            'timezone'         => 'nullable|string',
            'device_info'      => 'nullable|string',
            'latitud'          => 'nullable|numeric',
            'longitud'         => 'nullable|numeric',
            'precision_metros' => 'nullable|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'ok'      => false,
                'code'    => 'invalid_request',
                'message' => 'invalid_request',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $service = app(ChecadorRegularizacionService::class);

        $resultado = $service->confirmar([
            'id_portal'        => (int) $empleado->id_portal,
            'id_cliente'       => (int) $empleado->id_cliente,
            'id_empleado'      => (int) $empleado->id,
            'checkin_id'       => (int) $request->checkin_id,
            'confirmed_at'     => now()->toDateTimeString(),
            'ip_address'       => $request->ip(),
            'device_info'      => $request->device_info,
            'timezone'         => $request->timezone,
            'latitud'          => $request->latitud,
            'longitud'         => $request->longitud,
            'precision_metros' => $request->precision_metros,
            'performed_by'     => [
                'type' => 'employee',
                'id'   => (int) $empleado->id,
            ],
        ]);

        return response()->json($resultado, $resultado['ok'] ? 200 : 422);
    }

    private function guardarSelfieBase64(
        ?string $selfie,
        ?string $mime,
        int $idPortal,
        int $idCliente,
        int $idEmpleado,
        string $fecha
    ): ?string {

        \Log::info('SELFIE DEBUG INICIO', [
            'has_selfie'    => ! empty($selfie),
            'selfie_length' => ! empty($selfie) ? strlen($selfie) : 0,
            'mime'          => $mime,
            'id_portal'     => $idPortal,
            'id_cliente'    => $idCliente,
            'id_empleado'   => $idEmpleado,
            'fecha'         => $fecha,
            'env'           => app()->environment(),
        ]);

        if (empty($selfie)) {
            \Log::warning('SELFIE DEBUG VACIA');
            return null;
        }

        $mime = strtolower((string) $mime);

        $extension = match ($mime) {
            'image/jpeg',
            'image/jpg' => 'jpg',
            'image/png' => 'png',
            default     => null,
        };

        if (! $extension) {
            \Log::warning('SELFIE DEBUG MIME NO SOPORTADO', [
                'mime' => $mime,
            ]);
            return null;
        }

        $imageData = base64_decode($selfie, true);

        if ($imageData === false) {
            \Log::warning('SELFIE DEBUG BASE64 INVALIDO');
            return null;
        }

        \Log::info('SELFIE DEBUG BASE64 OK', [
            'bytes'     => strlen($imageData),
            'extension' => $extension,
        ]);

        $mes = Carbon::parse($fecha)->format('Y-m');

        $evidencePaths = app(
            ChecadaEvidencePathService::class
        );

        $relativeDir = $evidencePaths
            ->newRelativeDirectory(
                $idPortal,
                $idCliente,
                $idEmpleado,
                $mes
            );

        try {
            $fullDir = $evidencePaths->newFullDirectory(
                $idPortal,
                $idCliente,
                $idEmpleado,
                $mes
            );

            if (! File::exists($fullDir)) {
                File::makeDirectory(
                    $fullDir,
                    0755,
                    true
                );
            }
        } catch (\Throwable $exception) {
            \Log::error(
                'No fue posible preparar el directorio de evidencia.',
                [
                    'id_portal'   => $idPortal,
                    'id_cliente'  => $idCliente,
                    'id_empleado' => $idEmpleado,
                    'message'     => $exception->getMessage(),
                ]
            );

            return null;
        }

        $filename = 'checada_' . now()->format('Ymd_His')
        . '_' . Str::random(10)
            . '.' . $extension;

        $fullPath = $fullDir . DIRECTORY_SEPARATOR . $filename;

        $bytesWritten = File::put($fullPath, $imageData);

        if ($bytesWritten === false) {
            \Log::error(
                'No fue posible escribir la evidencia de checada.',
                [
                    'id_portal'   => $idPortal,
                    'id_cliente'  => $idCliente,
                    'id_empleado' => $idEmpleado,
                ]
            );
            return null;
        }

        return $relativeDir . '/' . $filename;
    }

    private function calcularDistanciaMetros(
        float $lat1,
        float $lng1,
        float $lat2,
        float $lng2
    ): float {
        $earthRadius = 6371000;

        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a =
        sin($dLat / 2) * sin($dLat / 2) +
        cos(deg2rad($lat1)) *
        cos(deg2rad($lat2)) *
        sin($dLng / 2) *
        sin($dLng / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }

    private function resolverMovimientosPermitidos($ultimaChecada, $horarios): array
    {
        $permiteDescanso = true;

        if (! $ultimaChecada) {
            return [
                [
                    'tipo'      => 'in',
                    'clase'     => 'work',
                    'label'     => 'Entrada',
                    'label_key' => 'attendance.actions.check_in',
                    'accion'    => 'entrada',
                ],
            ];
        }

        if ($ultimaChecada->tipo === 'in') {
            return [
                [
                    'tipo'      => 'out',
                    'clase'     => 'work',
                    'label'     => 'Salida',
                    'label_key' => 'attendance.actions.check_out',
                    'accion'    => 'salida',
                ],
                [
                    'tipo'      => 'out',
                    'clase'     => 'meal',
                    'label'     => 'Salida a comida',
                    'label_key' => 'attendance.actions.meal_out',
                    'accion'    => 'meal',
                ],
                [
                    'tipo'      => 'out',
                    'clase'     => 'break',
                    'label'     => 'Salida a descanso',
                    'label_key' => 'attendance.actions.break_out',
                    'accion'    => 'break',
                ],
                [
                    'tipo'      => 'out',
                    'clase'     => 'personal',
                    'label'     => 'Salida personal',
                    'label_key' => 'attendance.actions.personal_out',
                    'accion'    => 'personal',
                ],
                [
                    'tipo'      => 'out',
                    'clase'     => 'transfer',
                    'label'     => 'Salida a traslado',
                    'label_key' => 'attendance.actions.transfer_out',
                    'accion'    => 'transfer',
                ],
            ];
        }

        if ($ultimaChecada->tipo === 'out') {
            return [
                [
                    'tipo'      => 'in',
                    'clase'     => $ultimaChecada->clase,
                    'label'     => match ($ultimaChecada->clase) {
                        'meal'     => 'Regreso de comida',
                        'break'    => 'Regreso de descanso',
                        'personal' => 'Regreso de salida personal',
                        'transfer' => 'Regreso de traslado',
                        default    => 'Entrada',
                    },
                    'label_key' => match ($ultimaChecada->clase) {
                        'meal'     => 'attendance.actions.meal_in',
                        'break'    => 'attendance.actions.break_in',
                        'personal' => 'attendance.actions.personal_in',
                        'transfer' => 'attendance.actions.transfer_in',
                        default    => 'attendance.actions.check_in',
                    },
                    'accion'    => $ultimaChecada->clase,
                ],
            ];
        }

        return [];
    }
    private function guardarSelfieFile(
        Request $request,
        int $idPortal,
        int $idCliente,
        int $idEmpleado,
        string $fecha
    ): ?string {
        if (! $request->hasFile('foto')) {
            return null;
        }

        $file = $request->file('foto');

        if (! $file || ! $file->isValid()) {
            return null;
        }

        $extension = strtolower($file->getClientOriginalExtension() ?: 'jpg');

        if (! in_array($extension, ['jpg', 'jpeg', 'png'], true)) {
            return null;
        }

        if ($extension === 'jpeg') {
            $extension = 'jpg';
        }

        $mes = Carbon::parse($fecha)->format('Y-m');

        $evidencePaths = app(
            ChecadaEvidencePathService::class
        );

        $relativeDir = $evidencePaths
            ->newRelativeDirectory(
                $idPortal,
                $idCliente,
                $idEmpleado,
                $mes
            );

        try {
            $fullDir = $evidencePaths->newFullDirectory(
                $idPortal,
                $idCliente,
                $idEmpleado,
                $mes
            );

            if (! File::exists($fullDir)) {
                File::makeDirectory(
                    $fullDir,
                    0755,
                    true
                );
            }
        } catch (\Throwable $exception) {
            \Log::error(
                'No fue posible preparar el directorio de evidencia.',
                [
                    'id_portal'   => $idPortal,
                    'id_cliente'  => $idCliente,
                    'id_empleado' => $idEmpleado,
                    'message'     => $exception->getMessage(),
                ]
            );

            return null;
        }

        $filename = 'checada_' . now()->format('Ymd_His')
        . '_' . Str::random(10)
            . '.' . $extension;

        $file->move($fullDir, $filename);

        return $relativeDir . '/' . $filename;
    }

    private function cerrarJornadaPendienteSiAplica(
        int $idPortal,
        int $idCliente,
        int $idEmpleado,
        Carbon $referencia
    ): void {
        $asignacion = DB::connection('portal_main')
            ->table('checador_asignaciones')
            ->where('id_portal', $idPortal)
            ->where('id_cliente', $idCliente)
            ->where('id_empleado', $idEmpleado)
            ->where('activa', 1)
            ->whereDate('fecha_inicio', '<=', $referencia->toDateString())
            ->where(function ($query) use ($referencia) {
                $query->whereNull('fecha_fin')
                    ->orWhereDate('fecha_fin', '>=', $referencia->toDateString());
            })
            ->orderByDesc('prioridad')
            ->orderByDesc('id')
            ->first();

        if (! $asignacion) {
            return;
        }

        $horario = DB::connection('portal_main')
            ->table('checador_horario_plantillas')
            ->where('id', (int) $asignacion->id_plantilla_horario)
            ->where('id_portal', $idPortal)
            ->where('id_cliente', $idCliente)
            ->where('activo', 1)
            ->first();

        if (! $horario || empty($horario->timezone)) {
            return;
        }

        $timezone = $horario->timezone;
        $fechaRef = $referencia->copy()->setTimezone($timezone);

        $detalle = DB::connection('portal_main')
            ->table('checador_horario_detalles')
            ->where('id_plantilla', (int) $horario->id)
            ->where('dia_semana', (int) $fechaRef->dayOfWeek)
            ->where('labora', 1)
            ->orderBy('orden')
            ->first();

        if (! $detalle || empty($detalle->hora_salida)) {
            return;
        }

        $fecha = $fechaRef->toDateString();

        $salidaProgramada = Carbon::parse(
            $fecha . ' ' . $detalle->hora_salida,
            $timezone
        );

        $limiteCierre = $salidaProgramada->copy()->addMinutes(
            (int) ($horario->tolerancia_salida_min ?? 0)
        );

        if ($fechaRef->lessThanOrEqualTo($limiteCierre)) {
            return;
        }

        $ultimaChecada = Checada::where('id_portal', $idPortal)
            ->where('id_cliente', $idCliente)
            ->where('id_empleado', $idEmpleado)
            ->where('fecha', $fecha)
            ->orderByDesc('check_time')
            ->first();

        if (! $ultimaChecada) {
            return;
        }

        if ($ultimaChecada->tipo !== 'in' || $ultimaChecada->clase !== 'work') {
            return;
        }

        $yaExisteSalidaWork = Checada::where('id_portal', $idPortal)
            ->where('id_cliente', $idCliente)
            ->where('id_empleado', $idEmpleado)
            ->where('fecha', $fecha)
            ->where('tipo', 'out')
            ->where('clase', 'work')
            ->exists();

        if ($yaExisteSalidaWork) {
            return;
        }

        Checada::create([
            'id_portal'          => $idPortal,
            'id_cliente'         => $idCliente,
            'id_empleado'        => $idEmpleado,
            'id_asignacion'      => (int) $asignacion->id,
            'id_ubicacion'       => null,

            'fecha'              => $fecha,
            'check_time'         => $salidaProgramada->format('Y-m-d H:i:s'),

            'tipo'               => 'out',
            'clase'              => 'work',

            'dispositivo'        => 'sistema',
            'origen'             => 'api',
            'metodo_validacion'  => 'auto_cierre',
            'estatus_validacion' => 'valida',

            'distancia_metros'   => null,
            'precision_metros'   => null,
            'latitud'            => null,
            'longitud'           => null,

            'observacion'        => 'Salida generada automáticamente por cierre de jornada.',
            'hash'               => sha1($idPortal . '|' . $idEmpleado . '|' . $salidaProgramada->format('Y-m-d H:i:s') . '|auto_cierre'),

            'evidencia_foto'     => null,
            'qr_token'           => null,
            'ip_address'         => null,
            'timezone'           => $timezone,
            'device_info'        => 'Sistema',
            'metadata'           => [
                'tipo'        => 'auto_cierre_jornada',
                'generado_en' => now()->toDateTimeString(),
            ],
        ]);
    }
    private function registrarFaltaSiAplica(
        int $idPortal,
        int $idCliente,
        int $idEmpleado,
        Carbon $fechaRef
    ): void {
        $fecha = $fechaRef->toDateString();

        $asignacion = DB::connection('portal_main')
            ->table('checador_asignaciones')
            ->where('id_portal', $idPortal)
            ->where('id_cliente', $idCliente)
            ->where('id_empleado', $idEmpleado)
            ->where('activa', 1)
            ->whereDate('fecha_inicio', '<=', $fecha)
            ->where(function ($query) use ($fecha) {
                $query->whereNull('fecha_fin')
                    ->orWhereDate('fecha_fin', '>=', $fecha);
            })
            ->orderByDesc('prioridad')
            ->orderByDesc('id')
            ->first();

        if (! $asignacion) {
            return;
        }

        $horario = DB::connection('portal_main')
            ->table('checador_horario_plantillas')
            ->where('id', (int) $asignacion->id_plantilla_horario)
            ->where('id_portal', $idPortal)
            ->where('id_cliente', $idCliente)
            ->where('activo', 1)
            ->first();

        if (! $horario || empty($horario->timezone)) {
            return;
        }

        $fechaHorario = $fechaRef->copy()->setTimezone($horario->timezone);

        $detalle = DB::connection('portal_main')
            ->table('checador_horario_detalles')
            ->where('id_plantilla', (int) $horario->id)
            ->where('dia_semana', (int) $fechaHorario->dayOfWeek)
            ->where('labora', 1)
            ->first();

        if (! $detalle) {
            return;
        }

        $salidaProgramada = Carbon::parse(
            $fechaHorario->toDateString() . ' ' . $detalle->hora_salida,
            $horario->timezone
        );

        $limiteRevision = $salidaProgramada->copy()->addMinutes(
            (int) ($horario->tolerancia_salida_min ?? 0)
        );

        if ($fechaHorario->lessThanOrEqualTo($limiteRevision)) {
            return;
        }

        $hayChecadas = Checada::where('id_portal', $idPortal)
            ->where('id_cliente', $idCliente)
            ->where('id_empleado', $idEmpleado)
            ->where('fecha', $fechaHorario->toDateString())
            ->exists();

        if ($hayChecadas) {
            return;
        }

        $hayJustificacion = DB::connection('portal_main')
            ->table('calendario_eventos')
            ->where('id_portal', $idPortal)
            ->where('id_cliente', $idCliente)
            ->where('id_empleado', $idEmpleado)
            ->where('eliminado', 0)
            ->whereIn('id_tipo', [1, 2, 3, 10])
            ->whereDate('inicio', '<=', $fechaHorario->toDateString())
            ->whereDate('fin', '>=', $fechaHorario->toDateString())
            ->exists();

        if ($hayJustificacion) {
            return;
        }

        $yaExisteFalta = DB::connection('portal_main')
            ->table('calendario_eventos')
            ->where('id_portal', $idPortal)
            ->where('id_cliente', $idCliente)
            ->where('id_empleado', $idEmpleado)
            ->where('eliminado', 0)
            ->where('id_tipo', 4)
            ->whereDate('inicio', '<=', $fechaHorario->toDateString())
            ->whereDate('fin', '>=', $fechaHorario->toDateString())
            ->exists();

        if ($yaExisteFalta) {
            return;
        }

        DB::connection('portal_main')
            ->table('calendario_eventos')
            ->insert([
                'id_usuario'           => null,
                'id_empleado'          => $idEmpleado,
                'id_portal'            => $idPortal,
                'id_cliente'           => $idCliente,
                'inicio'               => $fechaHorario->toDateString(),
                'fin'                  => $fechaHorario->toDateString(),
                'dias_evento'          => 1,
                'descripcion'          => 'Falta por ausencia de checadas en día laborable.',
                'archivo'              => null,
                'id_tipo'              => 4,
                'tipo_incapacidad_sat' => null,
                'eliminado'            => 0,
                'estado'               => 2,
                'created_at'           => now(),
                'updated_at'           => now(),
            ]);
    }

    public function horarioSemanal(Request $request)
    {
        $empleado = $request->user();

        if (! $empleado) {
            return response()->json([
                'ok'      => false,
                'code'    => 'unauthenticated',
                'message' => 'unauthenticated',
            ], 401);
        }

        $asignacion = app(ChecadorHorarioResolverService::class)->asignacionVigenteAhora(
            (int) $empleado->id_portal, (int) $empleado->id_cliente, (int) $empleado->id
        );

        if (! $asignacion || empty($asignacion->id_plantilla_horario)) {
            return response()->json([
                'ok'   => true,
                'data' => [
                    'horario'  => null,
                    'detalles' => [],
                ],
            ]);
        }

        $horario = DB::connection('portal_main')
            ->table('checador_horario_plantillas')
            ->where('id', (int) $asignacion->id_plantilla_horario)
            ->where('id_portal', (int) $empleado->id_portal)
            ->where('id_cliente', (int) $empleado->id_cliente)
            ->where('activo', 1)
            ->select([
                'id',
                'nombre',
                'descripcion',
                'timezone',
                'tolerancia_entrada_min',
                'tolerancia_salida_min',
                'permite_descanso',
            ])
            ->first();

        if (! $horario) {
            return response()->json([
                'ok'   => true,
                'data' => [
                    'horario'  => null,
                    'detalles' => [],
                ],
            ]);
        }

        $detalles = DB::connection('portal_main')
            ->table('checador_horario_detalles')
            ->where('id_plantilla', (int) $horario->id)
            ->orderBy('dia_semana')
            ->orderBy('orden')
            ->select([
                'dia_semana',
                'labora',
                'hora_entrada',
                'hora_salida',
                'descanso_inicio',
                'descanso_fin',
                'orden',
            ])
            ->get();

        return response()->json([
            'ok'   => true,
            'data' => [
                'horario'  => $horario,
                'detalles' => $detalles,
            ],
        ]);
    }

    /** Evidencia tecnica de intentos rechazados, separada del historial de asistencia. */
    private function registrarRechazoVentana(array $resultado, array $data): void
    {
        $codigo = $resultado['code'] ?? null;
        if (!in_array($codigo, ['attendance_entry_before_window', 'attendance_exit_after_window'], true)) {
            return;
        }
        $ventana = $resultado['extra']['ventana_checadas'] ?? [];
        // No registrar coordenadas, tokens QR, imagenes ni metadata enviada por el dispositivo.
        \Illuminate\Support\Facades\Log::warning('attendance_window_rejected', [
            'id_portal' => (int) $data['id_portal'],
            'id_cliente' => (int) $data['id_cliente'],
            'id_empleado' => (int) $data['id_empleado'],
            'id_politica' => $ventana['id_politica'] ?? null,
            'fecha_jornada' => $ventana['fecha_jornada'] ?? null,
            'hora_real_servidor' => $data['check_time'],
            'timezone' => $data['timezone'] ?? null,
            'limite' => $ventana['limite'] ?? null,
            'tipo' => $data['tipo'],
            'metodo_solicitado' => $data['metodo'],
            'codigo' => $codigo,
            'horas_extra_autorizadas' => false,
        ]);
    }
}

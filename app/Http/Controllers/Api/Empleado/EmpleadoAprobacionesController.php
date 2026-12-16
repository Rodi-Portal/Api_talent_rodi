<?php
namespace App\Http\Controllers\Api\Empleado;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmpleadoAprobacionesController extends Controller
{
    public function pendientes(Request $request)
    {
        $conn = 'portal_main';

        $employee = $request->user();

        if (! $employee) {
            return response()->json([
                'ok'      => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $pendientes = DB::connection($conn)
            ->table('checador_evento_aprobaciones as a')
            ->join('calendario_eventos as ce', 'ce.id', '=', 'a.id_evento')
            ->leftJoin('checador_evento_detalles as ced', 'ced.id_evento', '=', 'ce.id')
            ->join('eventos_option as eo', 'eo.id', '=', 'a.tipo_evento_id')
            ->leftJoin('empleados as s', 's.id', '=', 'a.id_empleado_solicitante')
            ->where('a.id_empleado_aprobador', (int) $employee->id)
            ->where('a.estatus', 'pendiente')
            ->where('ce.eliminado', 0)
            ->where('ce.estado_aprobacion', 'pendiente')
            ->select([
                'a.id as aprobacion_id',
                'a.id_evento',
                'a.tipo_evento_id',
                'a.nivel',
                'a.estatus',
                'a.created_at',

                'ce.inicio',
                'ce.fin',
                'ce.dias_evento',
                'ce.descripcion',
                'ce.archivo',
                'ce.estado_aprobacion',
                'ce.origen_evento',
                'ced.hora_inicio',
                'ced.hora_fin',
                'ced.minutos_aprobados',
                'ced.minutos_pagables',
                'ced.minutos_detectados',
                'eo.name as evento_nombre',
                'eo.color as evento_color',

                's.id as solicitante_id',
                's.id_empleado as solicitante_clave',
                's.nombre as solicitante_nombre',
                's.paterno as solicitante_paterno',
                's.materno as solicitante_materno',
            ])
            ->orderBy('a.created_at', 'desc')
            ->get()
            ->map(function ($item) {
                return [
                    'aprobacion_id'     => $item->aprobacion_id,
                    'evento_id'         => $item->id_evento,
                    'tipo_evento_id'    => $item->tipo_evento_id,
                    'tipo_evento'       => [
                        'nombre' => $item->evento_nombre,
                        'color'  => $item->evento_color,
                    ],
                    'solicitante'       => [
                        'id'     => $item->solicitante_id,
                        'clave'  => $item->solicitante_clave,
                        'nombre' => trim(collect([
                            $item->solicitante_nombre,
                            $item->solicitante_paterno,
                            $item->solicitante_materno,
                        ])->filter()->implode(' ')),
                    ],
                    'periodo'           => [
                        'inicio' => $item->inicio,
                        'fin'    => $item->fin,
                        'dias'   => $item->dias_evento,
                    ],
                    'detalle'           => [
                        'hora_inicio'        => $item->hora_inicio,
                        'hora_fin'           => $item->hora_fin,
                        'minutos_aprobados'  => $item->minutos_aprobados,
                        'minutos_pagables'   => $item->minutos_pagables,
                        'minutos_detectados' => $item->minutos_detectados,
                    ],
                    'comentario'        => $item->descripcion,
                    'archivo'           => $item->archivo,
                    'nivel'             => $item->nivel,
                    'estatus'           => $item->estatus,
                    'estado_aprobacion' => $item->estado_aprobacion,
                    'origen_evento'     => $item->origen_evento,
                    'creado_en'         => $item->created_at,
                ];
            });

        return response()->json([
            'ok'   => true,
            'data' => $pendientes,
        ]);
    }
    public function aprobar(Request $request, int $id)
    {
        $conn = 'portal_main';

        $employee = $request->user();

        if (! $employee) {
            return response()->json([
                'ok'      => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $data = $request->validate([
            'comentario' => 'nullable|string|max:1000',
        ]);

        DB::connection($conn)->beginTransaction();

        try {
            $aprobacion = $this->bloquearRespuesta($id, $employee);

            if (! $aprobacion) {
                DB::connection($conn)->rollBack();

                return response()->json([
                    'ok'      => false,
                    'message' => 'Aprobación no encontrada.',
                ], 404);
            }

            if ($aprobacion->estatus !== 'pendiente') {
                DB::connection($conn)->rollBack();

                return response()->json([
                    'ok'      => false,
                    'message' => 'Esta solicitud ya fue respondida.',
                ], 422);
            }

            DB::connection($conn)
                ->table('checador_evento_aprobaciones')
                ->where('id', $aprobacion->id)
                ->update([
                    'estatus'         => 'aprobado',
                    'comentario'      => $data['comentario'] ?? null,
                    'fecha_respuesta' => now(),
                    'updated_at'      => now(),
                ]);

            $this->recalcularEstadoEvento(
                (int) $aprobacion->id_evento
            );

            DB::connection($conn)->commit();

            return response()->json([
                'ok'      => true,
                'message' => 'Solicitud aprobada correctamente.',
            ]);

        } catch (\DomainException $e) {
            DB::connection($conn)->rollBack();

            return response()->json([
                'ok'      => false,
                'message' => $e->getMessage(),
            ], 422);

        } catch (\Throwable $e) {
            DB::connection($conn)->rollBack();

            report($e);
            return response()->json([
                'ok'      => false,
                'message' => 'No fue posible aprobar la solicitud.',
            ], 500);
        }
    }
    /** Serializar las respuestas por colaborador y evento, no por cada aprobador. */
    private function bloquearRespuesta(int $id, object $actor): ?object
    {
        $db = DB::connection('portal_main');
        $candidate = $db->table('checador_evento_aprobaciones as a')
            ->join('calendario_eventos as e', 'e.id', '=', 'a.id_evento')
            ->where('a.id', $id)->where('a.id_empleado_aprobador', (int)$actor->id)
            ->where('a.id_portal', (int)$actor->id_portal)
            ->whereColumn('a.id_portal', 'e.id_portal')->whereColumn('a.id_cliente', 'e.id_cliente')
            ->whereColumn('a.tipo_evento_id', 'e.id_tipo')
            ->first(['e.id as evento_id', 'e.id_empleado', 'e.id_portal', 'e.id_cliente']);
        if (!$candidate) return null;
        $employee = $db->table('empleados')->where('id', (int)$candidate->id_empleado)
            ->where('id_portal', (int)$candidate->id_portal)->lockForUpdate()->first(['id']);
        if (!$employee) throw new \DomainException('No se encontro el colaborador del evento.');
        $event = $db->table('calendario_eventos')->where('id', (int)$candidate->evento_id)
            ->where('id_portal', (int)$candidate->id_portal)->where('id_cliente', (int)$candidate->id_cliente)
            ->where('id_empleado', (int)$candidate->id_empleado)->lockForUpdate()->first();
        if (!$event || (int)$event->eliminado !== 0 || $event->estado_aprobacion !== 'pendiente'
            || (int)$event->requiere_aprobacion !== 1) {
            throw new \DomainException('La solicitud ya no esta pendiente de aprobacion.');
        }
        $active = $db->table('empleados')->where('id', (int)$actor->id)->where('id_portal', (int)$event->id_portal)
            ->where('status', 1)->where(fn($q) => $q->whereNull('eliminado')->orWhere('eliminado', 0))
            ->sharedLock()->first(['id']);
        if (!$active) throw new \DomainException('El aprobador ya no esta activo.');
        return $db->table('checador_evento_aprobaciones')->where('id', $id)
            ->where('id_evento', (int)$event->id)->where('id_portal', (int)$event->id_portal)
            ->where('id_cliente', (int)$event->id_cliente)->where('tipo_evento_id', (int)$event->id_tipo)
            ->where('id_empleado_aprobador', (int)$actor->id)->lockForUpdate()->first();
    }

    private function recalcularEstadoEvento(int $eventoId): void
    {
        $conn = 'portal_main';

        /*
    |--------------------------------------------------------------------------
    | BLOQUEAR EVENTO
    |--------------------------------------------------------------------------
    | Permite saber si realmente está pasando de pendiente a aprobado
    | y evita que dos procesos descuenten vacaciones al mismo tiempo.
    */
        $evento = DB::connection($conn)
            ->table('calendario_eventos')
            ->where('id', $eventoId)
            ->lockForUpdate()
            ->first();

        if (! $evento) {
            throw new \RuntimeException('El evento asociado a la aprobación no existe.');
        }

        $estadoAnterior = (string) $evento->estado_aprobacion;

        $aprobaciones = DB::connection($conn)
            ->table('checador_evento_aprobaciones')
            ->where('id_evento', $eventoId)
            ->lockForUpdate()
            ->get();

        if ($aprobaciones->isEmpty() || $estadoAnterior !== 'pendiente' || (int)$evento->eliminado !== 0
            || $aprobaciones->contains(fn($a) => (int)$a->id_portal !== (int)$evento->id_portal
                || (int)$a->id_cliente !== (int)$evento->id_cliente || (int)$a->tipo_evento_id !== (int)$evento->id_tipo
                || !in_array($a->estatus, ['pendiente','aprobado','rechazado'], true))) {
            throw new \DomainException('La cadena de aprobacion requiere revision.');
        }

        $hayRechazada = $aprobaciones->contains(function ($item) {
            return $item->estatus === 'rechazado';
        });

        $hayPendiente = $aprobaciones->contains(function ($item) {
            return $item->estatus === 'pendiente';
        });

        if ($hayRechazada) {
            $estadoAprobacion = 'rechazado';
            $estadoOperativo  = 3;
        } elseif (! $hayPendiente) {
            $estadoAprobacion = 'aprobado';
            $estadoOperativo  = 2;
        } else {
            $estadoAprobacion = 'pendiente';
            $estadoOperativo  = 1;
        }

        /*
    |--------------------------------------------------------------------------
    | DESCONTAR VACACIONES
    |--------------------------------------------------------------------------
    | Vacaciones = id_tipo 1.
    |
    | Únicamente se descuentan cuando el evento cambia por primera vez
    | de un estado distinto de aprobado a aprobado.
    */
        if ((int)$evento->id_tipo === 9 && $estadoAprobacion === 'aprobado') {
            $details = DB::connection($conn)->table('checador_evento_detalles')
                ->where('id_evento', $eventoId)->lockForUpdate()->get();
            $d = $details->first();
            if ($details->count() !== 1 || $d->tipo_operativo !== 'horas_extra'
                || $d->modo_aprobacion !== 'flujo_aprobadores' || (int)$d->minutos_detectados <= 0
                || (int)$d->minutos_aprobados !== 0 || (int)$d->minutos_pagables !== 0) {
                throw new \DomainException('Las horas extra requieren un intervalo y minutos pendientes validos.');
            }
            try {
                $reservation = (object)array_merge((array)$d, [
                    'inicio'=>$evento->inicio, 'fin'=>$evento->fin, 'estado_aprobacion'=>'pendiente',
                ]);
                \App\Services\Asistencia\LimitesHorasExtrasService::minutosExistentes($reservation);
            } catch (\InvalidArgumentException $e) {
                throw new \DomainException('El intervalo de horas extra requiere revision.');
            }
        }

        $esVacaciones = (int) $evento->id_tipo === 1;

        $transicionaAAprobado =
            $estadoAprobacion === 'aprobado'
            && $estadoAnterior !== 'aprobado';

        if ($esVacaciones && $transicionaAAprobado) {

            $diasSolicitados = (int) $evento->dias_evento;

            if ($diasSolicitados <= 0) {
                throw new \DomainException(
                    'La solicitud de vacaciones no contiene días válidos para descontar.'
                );
            }

            $laborales = DB::connection($conn)
                ->table('laborales_empleado')
                ->where('id_empleado', (int) $evento->id_empleado)
                ->lockForUpdate()
                ->first();

            if (! $laborales) {
                throw new \DomainException(
                    'No se encontró la información laboral del colaborador.'
                );
            }

            $vacacionesDisponibles = (int) ($laborales->vacaciones_disponibles ?? 0);

            if ($vacacionesDisponibles < $diasSolicitados) {
                throw new \DomainException(
                    'El colaborador no cuenta con días de vacaciones disponibles suficientes para aprobar esta solicitud.'
                );
            }

            $nuevoSaldo = $vacacionesDisponibles - $diasSolicitados;

            DB::connection($conn)
                ->table('laborales_empleado')
                ->where('id', (int) $laborales->id)
                ->update([
                    'vacaciones_disponibles' => $nuevoSaldo,
                ]);
        }

        DB::connection($conn)
            ->table('calendario_eventos')
            ->where('id', $eventoId)
            ->update([
                'estado_aprobacion' => $estadoAprobacion,
                'estado'            => $estadoOperativo,
                'updated_at'        => now(),
            ]);

        $detalle = DB::connection($conn)
            ->table('checador_evento_detalles')
            ->where('id_evento', $eventoId)
            ->first();

        if (!$detalle || (int)$evento->id_tipo !== 9 || $detalle->tipo_operativo !== 'horas_extra') {
            return;
        }

        if ($estadoAprobacion === 'aprobado') {

            $ultimoAprobador = DB::connection($conn)
                ->table('checador_evento_aprobaciones')
                ->where('id_evento', $eventoId)
                ->where('estatus', 'aprobado')
                ->orderByDesc('fecha_respuesta')
                ->orderByDesc('id')
                ->first();

            $minutosPagables = (int) $detalle->impacta_prenomina === 1
                ? (int) $detalle->minutos_detectados
                : 0;

            DB::connection($conn)
                ->table('checador_evento_detalles')
                ->where('id_evento', $eventoId)
                ->update([
                    'minutos_aprobados' => (int) $detalle->minutos_detectados,
                    'minutos_pagables'  => $minutosPagables,
                    'aprobado_por_tipo' => 'empleado_aprobador',
                    'aprobado_por_id'   => $ultimoAprobador?->id_empleado_aprobador,
                    'aprobado_at'       => now(),
                    'updated_at'        => now(),
                ]);
        }

        if ($estadoAprobacion === 'rechazado') {
            DB::connection($conn)
                ->table('checador_evento_detalles')
                ->where('id_evento', $eventoId)
                ->update([
                    'minutos_aprobados' => 0,
                    'minutos_pagables'  => 0,
                    'aprobado_por_tipo' => null,
                    'aprobado_por_id'   => null,
                    'aprobado_at'       => null,
                    'updated_at'        => now(),
                ]);
        }
    }
    public function rechazar(Request $request, int $id)
    {
        $conn = 'portal_main';

        $employee = $request->user();

        if (! $employee) {
            return response()->json([
                'ok'      => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $data = $request->validate([
            'comentario' => 'required|string|max:1000',
        ]);

        DB::connection($conn)->beginTransaction();

        try {
            $aprobacion = $this->bloquearRespuesta($id, $employee);

            if (! $aprobacion) {
                DB::connection($conn)->rollBack();

                return response()->json([
                    'ok'      => false,
                    'message' => 'Aprobación no encontrada.',
                ], 404);
            }

            if ($aprobacion->estatus !== 'pendiente') {
                DB::connection($conn)->rollBack();

                return response()->json([
                    'ok'      => false,
                    'message' => 'Esta solicitud ya fue respondida.',
                ], 422);
            }

            DB::connection($conn)
                ->table('checador_evento_aprobaciones')
                ->where('id', $aprobacion->id)
                ->update([
                    'estatus'         => 'rechazado',
                    'comentario'      => $data['comentario'],
                    'fecha_respuesta' => now(),
                    'updated_at'      => now(),
                ]);

            $this->recalcularEstadoEvento((int) $aprobacion->id_evento);

            DB::connection($conn)->commit();

            return response()->json([
                'ok'      => true,
                'message' => 'Solicitud rechazada correctamente.',
            ]);

        } catch (\DomainException $e) {
            DB::connection($conn)->rollBack();
            return response()->json(['ok'=>false, 'message'=>$e->getMessage()], 422);
        } catch (\Throwable $e) {
            DB::connection($conn)->rollBack();
            report($e);
            return response()->json([
                'ok'      => false,
                'message' => 'No fue posible rechazar la solicitud.',
            ], 500);
        }
    }
    public function historial(Request $request)
    {
        $conn = 'portal_main';

        $employee = $request->user();

        if (! $employee) {
            return response()->json([
                'ok'      => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $data = $request->validate([
            'fecha_inicio'   => 'nullable|date',
            'fecha_fin'      => 'nullable|date|after_or_equal:fecha_inicio',
            'estatus'        => 'nullable|in:aprobado,rechazado,todos',
            'tipo_evento_id' => 'nullable|integer|exists:portal_main.eventos_option,id',
        ]);

        $query = DB::connection($conn)
            ->table('checador_evento_aprobaciones as cea')
            ->join('calendario_eventos as ce', 'ce.id', '=', 'cea.id_evento')
            ->leftJoin('eventos_option as eo', 'eo.id', '=', 'ce.id_tipo')
            ->leftJoin('empleados as e', 'e.id', '=', 'ce.id_empleado')
            ->where('cea.id_empleado_aprobador', (int) $employee->id)
            ->whereIn('cea.estatus', ['aprobado', 'rechazado'])
            ->where('ce.eliminado', 0);

        if (! empty($data['fecha_inicio'])) {
            $query->whereDate('ce.inicio', '>=', $data['fecha_inicio']);
        }

        if (! empty($data['fecha_fin'])) {
            $query->whereDate('ce.fin', '<=', $data['fecha_fin']);
        }

        if (! empty($data['estatus']) && $data['estatus'] !== 'todos') {
            $query->where('cea.estatus', $data['estatus']);
        }

        if (! empty($data['tipo_evento_id'])) {
            $query->where('ce.id_tipo', (int) $data['tipo_evento_id']);
        }

        $items = $query
            ->orderByDesc('cea.fecha_respuesta')
            ->orderByDesc('cea.updated_at')
            ->select([
                'cea.id',
                'cea.estatus',
                'cea.nivel',
                'cea.comentario',
                'cea.fecha_respuesta',

                'ce.id as evento_id',
                'ce.id_tipo',
                'ce.inicio',
                'ce.fin',
                'ce.dias_evento',
                'ce.descripcion',
                'ce.archivo',
                'ce.estado_aprobacion',
                'ce.origen_evento',

                'eo.name as tipo_nombre',
                'eo.color as tipo_color',

                'e.id as empleado_id',
                'e.id_empleado as empleado_clave',
                'e.nombre',
                'e.paterno',
                'e.materno',
            ])
            ->get();

        $extras = \App\Services\Asistencia\DetalleHorasExtraLectura::porEventos(
            $items->filter(fn ($item) => (int) $item->id_tipo === 9)->pluck('evento_id')
        );
        $response = $items->map(function ($item) use ($extras) {
            return [
                'aprobacion_id'     => $item->id,
                'evento_id'         => $item->evento_id,
                'tipo_evento_id'    => $item->id_tipo,
                'detalle'           => $extras[$item->evento_id] ?? null,

                'tipo_evento'       => [
                    'nombre' => $item->tipo_nombre,
                    'color'  => $item->tipo_color,
                ],

                'solicitante'       => [
                    'id'     => $item->empleado_id,
                    'clave'  => $item->empleado_clave,
                    'nombre' => trim(collect([
                        $item->nombre,
                        $item->paterno,
                        $item->materno,
                    ])->filter()->join(' ')),
                ],

                'periodo'           => [
                    'inicio' => $item->inicio,
                    'fin'    => $item->fin,
                    'dias'   => $item->dias_evento,
                ],

                'comentario'        => $item->descripcion,
                'archivo'           => $item->archivo,
                'nivel'             => $item->nivel,
                'estatus'           => $item->estatus,
                'estado_aprobacion' => $item->estado_aprobacion,
                'origen_evento'     => $item->origen_evento,

                'respuesta'         => [
                    'comentario' => $item->comentario,
                    'fecha'      => $item->fecha_respuesta,
                ],
            ];
        });

        return response()->json([
            'ok'      => true,
            'data'    => $response,
            'filters' => [
                'fecha_inicio'   => $data['fecha_inicio'] ?? null,
                'fecha_fin'      => $data['fecha_fin'] ?? null,
                'estatus'        => $data['estatus'] ?? 'todos',
                'tipo_evento_id' => $data['tipo_evento_id'] ?? null,
            ],
        ]);
    }
    public function resumen(Request $request)
    {
        $conn = 'portal_main';

        $employee = $request->user();

        if (! $employee) {
            return response()->json([
                'ok'      => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $pendingCount = DB::connection($conn)
            ->table('checador_evento_aprobaciones as a')
            ->join('calendario_eventos as ce', 'ce.id', '=', 'a.id_evento')
            ->where('a.id_empleado_aprobador', (int) $employee->id)
            ->where('a.estatus', 'pendiente')
            ->where('ce.eliminado', 0)
            ->where('ce.estado_aprobacion', 'pendiente')
            ->count();

        $historyCount = DB::connection($conn)
            ->table('checador_evento_aprobaciones as a')
            ->join('calendario_eventos as ce', 'ce.id', '=', 'a.id_evento')
            ->where('a.id_empleado_aprobador', (int) $employee->id)
            ->whereIn('a.estatus', ['aprobado', 'rechazado'])
            ->where('ce.eliminado', 0)
            ->count();
        $myRequestsCount = DB::connection($conn)
            ->table('calendario_eventos')
            ->where('id_empleado', (int) $employee->id)
            ->where('eliminado', 0)
            ->where('origen_evento', 'checador')
            ->where('requiere_aprobacion', 1)
            ->count();

        return response()->json([
            'ok'   => true,
            'data' => [
                'can_approve'       => ($pendingCount + $historyCount) > 0,
                'pending_count'     => $pendingCount,
                'history_count'     => $historyCount,
                'my_requests_count' => $myRequestsCount,
            ],
        ]);
    }

    public function misSolicitudes(Request $request)
    {
        $conn = 'portal_main';

        $employee = $request->user();

        if (! $employee) {
            return response()->json([
                'ok'      => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $items = DB::connection($conn)
            ->table('calendario_eventos as ce')
            ->leftJoin('eventos_option as eo', 'eo.id', '=', 'ce.id_tipo')
            ->where('ce.id_empleado', (int) $employee->id)
            ->where('ce.eliminado', 0)
            ->where('ce.origen_evento', 'checador')
            ->where('ce.requiere_aprobacion', 1)
            ->whereIn('ce.estado_aprobacion', [
                'pendiente',
                'aprobado',
                'rechazado',
            ])
            ->select([
                'ce.id',
                'ce.id_tipo',
                'ce.inicio',
                'ce.fin',
                'ce.dias_evento',
                'ce.descripcion',
                'ce.archivo',
                'ce.estado_aprobacion',
                'ce.origen_evento',
                'ce.created_at',

                'eo.name as tipo_nombre',
                'eo.color as tipo_color',
            ])
            ->orderByDesc('ce.created_at')
            ->get();

        $extras = \App\Services\Asistencia\DetalleHorasExtraLectura::porEventos(
            $items->filter(fn ($item) => (int) $item->id_tipo === 9)->pluck('id')
        );
        $response = $items->map(function ($item) use ($extras) {
            return [
                'id'             => $item->id,

                'tipo_evento_id' => $item->id_tipo,
                'detalle'           => $extras[$item->id] ?? null,

                'tipo_evento'    => [
                    'nombre' => $item->tipo_nombre,
                    'color'  => $item->tipo_color,
                ],

                'solicitante'    => null,

                'periodo'        => [
                    'inicio' => $item->inicio,
                    'fin'    => $item->fin,
                    'dias'   => $item->dias_evento,
                ],

                'comentario'     => $item->descripcion,
                'archivo'        => $item->archivo,

                'estatus'        => $item->estado_aprobacion ?? 'pendiente',

                'origen_evento'  => $item->origen_evento,

                'creado_en'      => $item->created_at,
            ];
        });

        return response()->json([
            'ok'   => true,
            'data' => $response,
        ]);
    }
}

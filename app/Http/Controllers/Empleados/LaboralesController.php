<?php
namespace App\Http\Controllers\Empleados;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use App\Models\Empleado;
use App\Models\LaboralesEmpleado;
use App\Models\PeriodoNomina;
use App\Models\PreNominaEmpleado;
use App\Services\Auth\AdminClientScopeService;
use App\Services\Nomina\PrenominaCalculator;
use App\Services\Empleados\LaboralesEscrituraService;
use App\Services\Nomina\PrenominaDiasPago;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class LaboralesController extends Controller
{
    public function __construct(
        private AdminClientScopeService $clientScope
    ) {}

    private function administrator(Request $request): AdministradorAuth
    {
        $administrator = $request->user('sanctum');

        if (! $administrator instanceof AdministradorAuth) {
            throw new AuthorizationException(
                'No existe una sesión administrativa válida.'
            );
        }

        return $administrator;
    }

    private function authorizeEmployee(
        Request $request,
        int $employeeId
    ): Empleado {
        $administrator = $this->administrator($request);

        $employee = Empleado::query()
            ->where('id', $employeeId)
            ->where('id_portal', (int) $administrator->id_portal)
            ->firstOrFail();

        $this->clientScope->authorizeRequestedClients(
            $administrator,
            [(int) $employee->id_cliente]
        );

        return $employee;
    }

    private function normalizeClientIds(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);

            $value = json_last_error() === JSON_ERROR_NONE && is_array($decoded)
                ? $decoded
                : explode(',', $value);
        }

        return collect((array) $value)
            ->map(fn($id) => (int) $id)
            ->filter(fn($id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }
    /**
     * Obtener los datos laborales del empleado junto con sus relaciones.
     *
     * @param  int  $id_empleado
     * @return \Illuminate\Http\Response
     */
    public function obtenerDatosLaborales(
        Request $request,
        $id_empleado
    ) {
        $this->authorizeEmployee($request, (int) $id_empleado);
        // Usamos el modelo Empleado para obtener los datos y relaciones
        $empleado = Empleado::obtenerEmpleadoConRelacionados($id_empleado);

        // Verificamos si el empleado existe
        if (! $empleado) {
            return response()->json([
                'message' => 'Empleado no encontrado',
            ], 404);
        }

        // Devolvemos la información del empleado con las relaciones
        return response()->json($empleado, 200);
    }

    /**
     * Guardar datos laborales de un empleado.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function guardarDatosLaborales(Request $request)
    {

        // Validación
        try {
            $request->validate([
                'id_empleado'           => 'required|exists:portal_main.empleados,id',
                'grupoNomina'           => 'string|max:255',
                'horasDia'              => 'numeric|min:0',
                'horasSemana'           => 'sometimes|nullable|numeric|min:0|max:168|decimal:0,2',
                'diasAguinaldo'         => 'numeric|min:0',
                'descuentoAusencia'     => 'numeric|min:0',
                'descuentoAusenciaA'    => 'nullable|numeric|min:0',
                'primaVacacional'       => 'numeric|min:0',
                'otroTipoContrato'      => 'nullable|string|max:255',
                'pagoDiaFestivo'        => 'nullable|numeric|min:0',
                'pagoDiaFestivoA'       => 'nullable|numeric|min:0',
                'pagoHoraExtra'         => 'nullable|numeric|min:0',
                'pagoHoraExtraA'        => 'nullable|numeric|min:0',
                'prestamoPendiente'     => 'nullable|numeric|min:0',
                'periodicidadPago'      => 'string|max:255',
                'sueldoDiario'          => 'nullable|numeric|min:0',
                'sueldoDiarioAsimilado' => 'nullable|numeric|min:0',
                'sueldoMes'             => 'required|numeric|min:0',
                'tipoContrato'          => 'nullable|string|max:255',
                'tipoJornada'           => 'string|max:255',
                'tipoRegimen'           => 'string|max:255',
                // Claves SAT (no obligatorias por ahora)
                'tipoContratoSat'       => 'nullable|string|size:2|exists:portal_main.sat_tipo_contrato,clave',
                'tipoRegimenSat'        => 'nullable|string|size:2',
                'tipoJornadaSat'        => 'nullable|string|size:2',
                'periodicidadPagoSat'   => 'nullable|string|size:2',
                'vacacionesDisponibles' => 'required|numeric|min:0',
                'diasDescanso'          => 'array|min:0',
                'diasDescanso.*'        => 'string|in:Lunes,Martes,Miércoles,Jueves,Viernes,Sábado,Domingo',
                'sindicato'             => 'string|max:255',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::error('Error de validación en guardarDatosLaborales', [
                'errores' => $e->errors(),
            ]);
            return response()->json(['message' => 'Error de validación', 'errors' => $e->errors()], 422);
        }

        // Buscar empleado
        $empleado = $this->authorizeEmployee(
            $request,
            (int) $request->id_empleado
        );
        if (! $empleado) {
            \Log::warning('Empleado no encontrado', ['id_empleado' => $request->id_empleado]);
            return response()->json(['message' => 'Empleado no encontrado'], 404);
        }

        try {
            // Guardar datos laborales
            app(LaboralesEscrituraService::class)->guardar(
                $this->administrator($request), (int) $empleado->id, (int) $empleado->id_cliente, [
                'id_empleado'            => $request->id_empleado,
                'grupo_nomina'           => $request->grupoNomina,
                'horas_dia'              => $request->horasDia,
                ...($request->exists('horasSemana') ? ['horas_semana' => $request->input('horasSemana')] : []),
                'dias_aguinaldo'         => $request->diasAguinaldo,
                'descuento_ausencia'     => $request->descuentoAusencia,
                'descuento_ausencia_a'   => $request->descuentoAusenciaA ?? null,
                'prima_vacacional'       => $request->primaVacacional,
                'otro_tipo_contrato'     => $request->otroTipoContrato,
                'pago_dia_festivo'       => $request->pagoDiaFestivo,
                'pago_dia_festivo_a'     => $request->pagoDiaFestivoA ?? null,
                'pago_hora_extra'        => $request->pagoHoraExtra,
                'pago_hora_extra_a'      => $request->pagoHoraExtraA ?? null,
                'periodicidad_pago'      => $request->periodicidadPago,
                'prestamo_pendiente'     => $request->prestamoPendiente,
                'sueldo_diario'          => $request->sueldoDiario,
                'sueldo_asimilado'       => $request->sueldoDiarioAsimilado,
                'sueldo_mes'             => $request->sueldoMes,
                'tipo_contrato'          => $request->tipoContrato,
                'tipo_jornada'           => $request->tipoJornada,
                'tipo_regimen'           => $request->tipoRegimen,

                'tipo_contrato_sat'      => $request->tipoContratoSat ?? null,
                'tipo_regimen_sat'       => $request->tipoRegimenSat ?? null,
                'tipo_jornada_sat'       => $request->tipoJornadaSat ?? null,
                'periodicidad_pago_sat'  => $request->periodicidadPagoSat ?? null,

                'sindicato'              => $request->sindicato,
                'vacaciones_disponibles' => $request->vacacionesDisponibles,
                'dias_descanso'          => json_encode($request->diasDescanso), // Guardar los días de descanso como un JSON
            ], 'individual', 'crear', $request);
            \Log::info('Datos laborales guardados correctamente para empleado', ['id_empleado' => $request->id_empleado]);
            return response()->json(['message' => 'Datos laborales guardados correctamente'], 201);

        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface | AuthorizationException | \Illuminate\Validation\ValidationException $ex) {
            throw $ex;
        } catch (\Throwable $ex) {
            \Log::error('Error guardando datos laborales', [
                'id_empleado' => $request->id_empleado,
                'error_tipo'  => get_class($ex),
            ]);
            return response()->json(['message' => 'Error interno al guardar datos laborales'], 500);
        }
    }

    /**
     * Actualizar datos laborales de un empleado.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id_empleado
     * @return \Illuminate\Http\Response
     */
    public function actualizarDatosLaborales(Request $request, $id_empleado)
    {
        $request->validate([
            'id_empleado'           => 'required|exists:portal_main.empleados,id',
            'grupoNomina'           => 'string|max:255',
            'horasDia'              => 'required|numeric|min:0',
            'horasSemana'           => 'sometimes|nullable|numeric|min:0|max:168|decimal:0,2',
            'diasAguinaldo'         => 'required|numeric|min:0',
            'descuentoAusencia'     => 'required|numeric|min:0',
            'descuentoAusenciaA'    => 'nullable|numeric|min:0',
            'primaVacacional'       => 'required|numeric|min:0',
            'otroTipoContrato'      => 'nullable|string|max:255',
            'pagoDiaFestivo'        => 'required|numeric|min:0',
            'pagoDiaFestivoA'       => 'nullable|numeric|min:0',
            'pagoHoraExtra'         => 'required|numeric|min:0',
            'pagoHoraExtraA'        => 'nullable|numeric|min:0',
            'periodicidadPago'      => 'string|max:255',
            'sueldoDiario'          => 'nullable|numeric|min:0',
            'sueldoDiarioAsimilado' => 'nullable|numeric|min:0',
            'sueldoMes'             => 'required|numeric|min:0',
            'tipoContrato'          => 'nullable|string|max:255',
            'tipoJornada'           => 'string|max:255',
            'tipoRegimen'           => 'string|max:255',
            // Claves SAT (no obligatorias por ahora)
            'tipoContratoSat'       => 'nullable|string|size:2|exists:portal_main.sat_tipo_contrato,clave',
            'tipoRegimenSat'        => 'nullable|string|size:2',
            'tipoJornadaSat'        => 'nullable|string|size:2',
            'periodicidadPagoSat'   => 'nullable|string|size:2',

            'sindicato'             => 'string|max:255',
            'vacacionesDisponibles' => 'required|numeric|min:0',
            'diasDescanso'          => 'array|min:0',
            'diasDescanso.*'        => 'string|in:Lunes,Martes,Miércoles,Jueves,Viernes,Sábado,Domingo',
        ]);
        if ((int) $request->id_empleado !== (int) $id_empleado) {
            return response()->json([
                'message' => 'El empleado enviado no coincide con la ruta.',
            ], 422);
        }
        $empleado = $this->authorizeEmployee(
            $request,
            (int) $id_empleado
        );

        if (! $empleado) {
            return response()->json(['message' => 'Empleado no encontrado'], 404);
        }

        $values = [
            'id_empleado'            => $request->id_empleado,
            'grupo_nomina'           => $request->grupoNomina,
            'horas_dia'              => $request->horasDia,
            ...($request->exists('horasSemana') ? ['horas_semana' => $request->input('horasSemana')] : []),
            'dias_aguinaldo'         => $request->diasAguinaldo,
            'descuento_ausencia'     => $request->descuentoAusencia,
            'descuento_ausencia_a'   => $request->descuentoAusenciaA ?? null,
            'prima_vacacional'       => $request->primaVacacional,
            'otro_tipo_contrato'     => $request->otroTipoContrato,
            'pago_dia_festivo'       => $request->pagoDiaFestivo,
            'pago_dia_festivo_a'     => $request->pagoDiaFestivoA ?? null,
            'pago_hora_extra'        => $request->pagoHoraExtra,
            'pago_hora_extra_a'      => $request->pagoHoraExtraA ?? null,
            'periodicidad_pago'      => $request->periodicidadPago,
            'sueldo_diario'          => $request->sueldoDiario,
            'sueldo_asimilado'       => $request->sueldoDiarioAsimilado,
            'sueldo_mes'             => $request->sueldoMes,
            'tipo_contrato'          => $request->tipoContrato,
            'tipo_jornada'           => $request->tipoJornada,
            'tipo_contrato_sat'      => $request->input("tipoContratoSat"),
            'tipo_regimen_sat'       => $request->tipoRegimenSat,
            'tipo_jornada_sat'       => $request->tipoJornadaSat,
            'periodicidad_pago_sat'  => $request->periodicidadPagoSat,

            'prestamo_pendiente'     => $request->prestamoPendiente,
            'tipo_regimen'           => $request->tipoRegimen,
            'sindicato'              => $request->sindicato,
            'vacaciones_disponibles' => $request->vacacionesDisponibles,
            'dias_descanso'          => json_encode($request->diasDescanso),
        ];
        if (!array_key_exists('tipoContratoSat', $request->all())) {
            unset($values['tipo_contrato_sat']);
        }
        foreach (['tipo_regimen_sat', 'tipo_jornada_sat', 'periodicidad_pago_sat'] as $key) {
            if ($values[$key] === null) {
                unset($values[$key]);
            }
        }
        try {
            app(LaboralesEscrituraService::class)->guardar(
                $this->administrator($request), (int) $empleado->id, (int) $empleado->id_cliente,
                $values, 'individual', 'actualizar', $request
            );
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface | AuthorizationException | \Illuminate\Validation\ValidationException $ex) {
            throw $ex;
        } catch (\Throwable $ex) {
            Log::error('Error actualizando datos laborales', ['error_tipo' => get_class($ex)]);
            return response()->json(['message' => 'No se pudieron actualizar los datos laborales.'], 500);
        }
        return response()->json(['message' => 'Datos laborales actualizados correctamente'], 200);
    }

    // El periodo se bloquea dentro de la transacción para serializar guardados
    // individuales y masivos. Guardar nunca cambia saldos ni incidencias.
    private function lockPrenominaPeriod(int $periodoId, int $portalId): PeriodoNomina
    {
        return PeriodoNomina::query()
            ->where('id', $periodoId)
            ->where('id_portal', $portalId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function persistPrenomina(int $employeeId, PeriodoNomina $periodo, array $values, LaboralesEmpleado $laborales, string $codigoEmpleado): PreNominaEmpleado
    {
        $matches = PreNominaEmpleado::query()
            ->where('id_empleado', $employeeId)
            ->where('id_periodo_nomina', $periodo->id)
            ->lockForUpdate()
            ->limit(2)
            ->get();

        if ($matches->count() > 1) {
            abort(409, 'Existen registros duplicados de prenómina para un empleado del periodo.');
        }

        $registro = $matches->first() ?? new PreNominaEmpleado([
            'id_empleado' => $employeeId,
            'id_periodo_nomina' => $periodo->id,
            'creacion' => now(),
        ]);
        // El sueldo del periodo es una referencia protegida, no un concepto editable.
        // Si ya existe, conservar el importe histórico. En registros nuevos,
        // usar los días base de pago que también devuelve la consulta de la hoja.
        if (! $periodo->fecha_inicio || ! $periodo->fecha_fin || $periodo->fecha_fin->lt($periodo->fecha_inicio)) {
            abort(422, 'Las fechas del periodo no son válidas.');
        }
        $dias = PrenominaDiasPago::calcular(
            $periodo->fecha_inicio, $periodo->fecha_fin,
            (string) ($laborales->periodicidad_pago_sat ?: $laborales->periodicidad_pago),
            (string) $periodo->tipo_nomina
        );
        foreach (['sueldo_base' => 'sueldo_diario', 'sueldo_asimilado' => 'sueldo_asimilado'] as $column => $laboral) {
            $expected = round((float) ($registro->$column ?? ((float) ($laborales->$laboral ?? 0) * $dias)), 2);
            if (array_key_exists($column, $values) && round((float) $values[$column], 2) !== $expected) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    $column => ['El sueldo del periodo no puede modificarse desde prenómina. Vuelva a cargar los datos del empleado.'],
                ]);
            }
            $values[$column] = $expected;
        }
        try {
            $values = PrenominaCalculator::prepare($values, $registro->getAttributes(), $laborales->getAttributes());
        } catch (\InvalidArgumentException | \JsonException $e) {
            $message = $e instanceof \JsonException ? 'Revise los conceptos previamente guardados.' : $e->getMessage();
            throw \Illuminate\Validation\ValidationException::withMessages([
                'prenomina' => ["Empleado {$codigoEmpleado}: {$message}"],
            ]);
        }
        $registro->fill($values);
        $registro->edicion = now();
        if (! $registro->save()) {
            throw new \RuntimeException('No se pudo persistir la prenómina.');
        }

        return $registro;
    }

    public function guardarPrenomina(Request $request)
    {
        $validated = $request->validate([
            'idEmpleado'         => 'required|integer|min:1',
            'idPeriodo'          => 'required|integer|min:1',
            'sueldoBase'         => 'required|numeric',
            'sueldoAsimilado'    => 'nullable|numeric',
            'horasExtras'        => 'nullable|numeric',
            'horasExtrasTriples' => 'nullable|numeric|min:0',
            'pagoHorasExtras'    => 'nullable|numeric',
            'pagoHorasExtrasA'   => 'nullable|numeric',
            'diasFestivos'       => 'nullable|numeric',
            'pagoDiasFestivos'   => 'nullable|numeric',
            'pagoDiasFestivosA'  => 'nullable|numeric',
            'diasAusencias'      => 'nullable|numeric',
            'aguinaldo'          => 'nullable|numeric',
            'aguinaldoA'         => 'nullable|numeric',
            'vacaciones'         => 'nullable|numeric',
            'pagoVacaciones'     => 'nullable|numeric',
            'pagoVacacionesA'    => 'nullable|numeric',
            'primaVacacional'    => 'required|numeric',
            'descuentoAusencia'  => 'nullable|numeric',
            'descuentoAusenciaA' => 'nullable|numeric',
            'prestamos'          => 'nullable|numeric',
            'deduccionesExtras'  => 'nullable|json',
            'prestacionesExtras' => 'nullable|json',
            'totalPagar'         => 'required|numeric',
            'totalPagarA'        => 'required|numeric',
            'totalPagarT'        => 'required|numeric',
        ]);

        $employeeId = (int) $validated['idEmpleado'];
        $periodoId = (int) $validated['idPeriodo'];
        $administrator = $this->administrator($request);

        return DB::connection('portal_main')->transaction(function () use ($request, $validated, $employeeId, $periodoId, $administrator) {
            $periodo = $this->lockPrenominaPeriod($periodoId, (int) $administrator->id_portal);
            $empleado = $this->authorizeEmployee($request, $employeeId);

            if ($periodo->id_cliente !== null && (int) $periodo->id_cliente !== (int) $empleado->id_cliente) {
                throw new AuthorizationException('El periodo no corresponde al cliente del empleado.');
            }
            if ($periodo->estatus !== 'pendiente') {
                abort(409, 'El periodo no está pendiente y no permite modificar la prenómina.');
            }

            $campos = [
                'sueldo_base' => 'sueldoBase',
                'sueldo_asimilado' => 'sueldoAsimilado',
                'horas_extras' => 'horasExtras',
                'horas_extras_triples' => 'horasExtrasTriples',
                'pago_horas_extra' => 'pagoHorasExtras',
                'pago_horas_extra_a' => 'pagoHorasExtrasA',
                'dias_festivos' => 'diasFestivos',
                'pago_dias_festivos' => 'pagoDiasFestivos',
                'pago_dias_festivos_a' => 'pagoDiasFestivosA',
                'dias_ausencia' => 'diasAusencias',
                'descuento_ausencias' => 'descuentoAusencia',
                'descuento_ausencias_a' => 'descuentoAusenciaA',
                'aguinaldo' => 'aguinaldo',
                'aguinaldo_a' => 'aguinaldoA',
                'dias_vacaciones' => 'vacaciones',
                'pago_vacaciones' => 'pagoVacaciones',
                'pago_vacaciones_a' => 'pagoVacacionesA',
                'prima_vacacional' => 'primaVacacional',
                'prestamos' => 'prestamos',
                'deducciones_extra' => 'deduccionesExtras',
                'prestaciones_extra' => 'prestacionesExtras',
                'sueldo_total' => 'totalPagar',
                'sueldo_total_a' => 'totalPagarA',
                'sueldo_total_t' => 'totalPagarT',
            ];
            $values = [];
            foreach ($campos as $column => $field) {
                if (! array_key_exists($field, $validated)) {
                    continue;
                }
                $value = $validated[$field];
                if (in_array($column, ['deducciones_extra', 'prestaciones_extra'], true) && $value !== null) {
                    $isList = str_starts_with(ltrim($value), '[');
                    $value = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
                    if (! $isList || ! is_array($value) || ! array_is_list($value)) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            $field => ['Los conceptos deben ser una lista JSON.'],
                        ]);
                    }
                }
                $values[$column] = $value;
            }
            $laborales = LaboralesEmpleado::query()->where('id_empleado', $employeeId)->firstOrFail();
            $this->persistPrenomina($employeeId, $periodo, $values, $laborales, (string) $empleado->id_empleado);

            return response()->json([
                'message' => 'Datos registrados o actualizados correctamente.',
            ], 201);
        });
    }

    public function empleadosMasivoPrenomina(Request $request)
    {
        $administrator = $this->administrator($request);
        $idPortal      = (int) $administrator->id_portal;
        $idPeriodo     = $request->filled('id_periodo')
            ? (int) $request->input('id_periodo')
            : null;
        $idClientes = $this->normalizeClientIds(
            $request->input('id_cliente')
        );
        $periodicidad = $request->input('periodicidad_pago');

        if ($idClientes === []) {
            return response()->json([
                'message' => 'Faltan sucursales válidas.',
            ], 422);
        }

        $idClientes = $this->clientScope->authorizeRequestedClients(
            $administrator,
            $idClientes
        );

        $periodo = null;
        if ($idPeriodo !== null) {
            $periodo = PeriodoNomina::query()
                ->where('id', $idPeriodo)
                ->where('id_portal', $idPortal)
                ->firstOrFail();

            if (
                $periodo->id_cliente !== null
                && ! in_array(
                    (int) $periodo->id_cliente,
                    $idClientes,
                    true
                )
            ) {
                throw new AuthorizationException(
                    'El periodo no corresponde a las sucursales solicitadas.'
                );
            }
        }
        $cn = DB::connection('portal_main');

        /**
         * 🔑 SUBQUERY:
         * - Con periodo: prenómina de ese periodo
         * - Sin periodo: subquery “vacía” (para forzar traer TODO de laborales)
         */
        if ($idPeriodo) {
            $sub = $cn->table('pre_nomina_empleados')->where('id_periodo_nomina', $idPeriodo);
        } else {
            // Fuerza que no haya match y por tanto todo vaya a laborales (sin arrastrar última prenómina)
            $sub = $cn->table('pre_nomina_empleados')->whereRaw('1=0');
        }

        $q = $cn->table('empleados as e')
            ->join('laborales_empleado as l', 'l.id_empleado', '=', 'e.id')
            ->join('cliente as c', 'c.id', '=', 'e.id_cliente')
            ->leftJoinSub($sub, 'p', function ($join) {
                $join->on('p.id_empleado', '=', 'e.id');
            })
            ->where('e.status', 1)
            ->where('e.eliminado', 0)
            ->whereIn('e.id_cliente', $idClientes)
            ->where('e.id_portal', $idPortal);

        if ($periodicidad) {
            $q->where('l.periodicidad_pago_sat', $periodicidad);
        }

        /**
         * 🧠 Reglas:
         * - Sueldos base: COALESCE(p, cálculo por periodicidad desde laborales)
         * - Tarifas (pagos/desc): COALESCE(p, laborales)
         * - Contadores y montos variables (horas/días/aguinaldo/…): COALESCE(p, 0)
         * - JSONs: se decodifican abajo (si vienen null, quedan como [])
         */
        $rows = $q->select([
            'e.id',
            'e.id_empleado',
            $cn->raw("CONCAT_WS(' ', e.nombre, e.paterno, e.materno) AS nombre_completo"),

            // Laborales útiles (referencia)
            'l.horas_dia',
            'l.vacaciones_disponibles',
            'l.periodicidad_pago',
            'l.periodicidad_pago_sat',
            'l.sueldo_diario',
            'l.sueldo_asimilado as sueldo_asimilado_diario',
            'l.pago_hora_extra  as tarifa_hora_extra',
            'l.pago_hora_extra_a as tarifa_hora_extra_a',
            'l.pago_dia_festivo as tarifa_dia_festivo',
            'l.pago_dia_festivo_a as tarifa_dia_festivo_a',
            'l.descuento_ausencia  as tarifa_desc_ausencia',
            'l.descuento_ausencia_a as tarifa_desc_ausencia_a',
            'l.dias_aguinaldo',
            'p.id as prenomina_id',
            'p.sueldo_base as sueldo_base_guardado',
            'p.sueldo_asimilado as sueldo_asimilado_guardado',
            'p.pago_vacaciones as pago_vacaciones_guardado',
            'p.pago_vacaciones_a as pago_vacaciones_a_guardado',
            'p.sueldo_total as sueldo_total_guardado',
            'p.sueldo_total_a as sueldo_total_a_guardado',
            'p.sueldo_total_t as sueldo_total_t_guardado',

            // Sueldo base / asimilado
            $cn->raw('COALESCE(
                p.sueldo_base,
                CASE l.periodicidad_pago
                    WHEN "01" THEN l.sueldo_diario * 1
                    WHEN "02" THEN l.sueldo_diario * 7
                    WHEN "03" THEN l.sueldo_diario * 14
                    WHEN "04" THEN l.sueldo_diario * 15
                    WHEN "05" THEN l.sueldo_diario * 30
                    WHEN "06" THEN l.sueldo_diario * 60
                    WHEN "10" THEN l.sueldo_diario * 10
                    ELSE l.sueldo_diario
                END
            ) AS sueldo_base'),
            $cn->raw('COALESCE(
                p.sueldo_asimilado,
                CASE l.periodicidad_pago
                    WHEN "01" THEN l.sueldo_asimilado * 1
                    WHEN "02" THEN l.sueldo_asimilado * 7
                    WHEN "03" THEN l.sueldo_asimilado * 14
                    WHEN "04" THEN l.sueldo_asimilado * 15
                    WHEN "05" THEN l.sueldo_asimilado * 30
                    WHEN "06" THEN l.sueldo_asimilado * 60
                    WHEN "10" THEN l.sueldo_asimilado * 10
                    ELSE l.sueldo_asimilado
                END
            ) AS sueldo_asimilado'),

            // Tarifas (prioriza periodo; si no hay, laborales)
            $cn->raw('COALESCE(p.pago_horas_extra,     l.pago_hora_extra)    AS pago_hora_extra'),
            $cn->raw('COALESCE(p.pago_horas_extra_a,   l.pago_hora_extra_a)  AS pago_hora_extra_a'),
            $cn->raw('COALESCE(p.pago_dias_festivos,   l.pago_dia_festivo)   AS pago_dia_festivo'),
            $cn->raw('COALESCE(p.pago_dias_festivos_a, l.pago_dia_festivo_a) AS pago_dia_festivo_a'),
            $cn->raw('COALESCE(p.descuento_ausencias,   l.descuento_ausencia)   AS descuento_ausencias'),
            $cn->raw('COALESCE(p.descuento_ausencias_a, l.descuento_ausencia_a) AS descuento_ausencias_a'),
            $cn->raw('COALESCE(p.prima_vacacional, l.prima_vacacional) AS prima_vacacional'),

            // Contadores / montos variables (prioriza periodo; si no hay, 0)
            $cn->raw('COALESCE(p.horas_extras,    0) AS horas_extras'),
            'p.horas_extras_dobles',
            'p.horas_extras_triples',
            'p.pago_horas_extra_triple',
            'p.pago_horas_extra_triple_a',
            $cn->raw('COALESCE(p.dias_festivos,   0) AS dias_festivos'),
            $cn->raw('COALESCE(p.dias_ausencia,   0) AS dias_ausencia'),
            $cn->raw('COALESCE(p.dias_vacaciones, 0) AS vacaciones'),

            $cn->raw('COALESCE(p.pago_vacaciones,   0) AS pago_vacaciones'),
            $cn->raw('COALESCE(p.pago_vacaciones_a, 0) AS pago_vacaciones_a'),

            $cn->raw('COALESCE(p.aguinaldo,   0) AS aguinaldo'),
            $cn->raw('COALESCE(p.aguinaldo_a, 0) AS aguinaldo_a'),

            $cn->raw('COALESCE(p.prestamos,   0) AS prestamo'),

            // JSONs
            'p.prestaciones_extra',
            'p.deducciones_extra',
            'p.prestaciones_extra_a',
            'p.deducciones_extra_a',

            // Totales (si no hay, 0)
            $cn->raw('COALESCE(p.sueldo_total,0)   AS sueldo_total'),
            $cn->raw('COALESCE(p.sueldo_total_a,0) AS sueldo_total_a'),
            $cn->raw('COALESCE(p.sueldo_total_t,
                  COALESCE(p.sueldo_total,0)+COALESCE(p.sueldo_total_a,0)) AS sueldo_total_t'),

            'c.nombre as nombre_cliente',
        ])->get();

        // Una única regla de días de pago para lectura y persistencia.
        // Las cantidades guardadas no se modifican al abrir periodos históricos.
        if ($periodo && (! $periodo->fecha_inicio || ! $periodo->fecha_fin || $periodo->fecha_fin->lt($periodo->fecha_inicio))) {
            abort(422, 'Las fechas del periodo no son válidas.');
        }
        $diasPorPeriodicidad = [];
        // Decodificar JSONs con seguridad
        $rows = collect($rows)->map(function ($e) use ($periodo, &$diasPorPeriodicidad) {
            if ($periodo) {
                $clave = (string) ($e->periodicidad_pago_sat ?: $e->periodicidad_pago);
                $dias = $diasPorPeriodicidad[$clave] ??= PrenominaDiasPago::calcular(
                    $periodo->fecha_inicio, $periodo->fecha_fin, $clave, (string) $periodo->tipo_nomina
                );
                $e->dias_base_pago = $dias;
                $e->sueldo_base = $e->sueldo_base_guardado ?? round((float) $e->sueldo_diario * $dias, 2);
                $e->sueldo_asimilado = $e->sueldo_asimilado_guardado ?? round((float) $e->sueldo_asimilado_diario * $dias, 2);
            }
            foreach (['prestaciones_extra', 'deducciones_extra', 'prestaciones_extra_a', 'deducciones_extra_a'] as $k) {
                $v     = $e->$k ?? '[]';
                $e->$k = is_string($v) ? (json_decode($v, true) ?: []): (is_array($v) ? $v : []);
            }
            return $e;
        })->values();

        // Mantener el contrato de lista para los consumidores existentes.
        if ($request->boolean('incluir_resumen')) {
            $resumen = [
                'sin_periodicidad' => 0,
                'sin_periodicidad_y_sueldo' => 0,
            ];

            if ($periodicidad) {
                // Un solo agregado, con el mismo alcance autorizado de portal y clientes.
                $faltantes = $cn->table('empleados as e')
                    ->leftJoin('laborales_empleado as l', 'l.id_empleado', '=', 'e.id')
                    ->join('cliente as c', 'c.id', '=', 'e.id_cliente')
                    ->where('e.status', 1)
                    ->where('e.eliminado', 0)
                    ->whereIn('e.id_cliente', $idClientes)
                    ->where('e.id_portal', $idPortal)
                    ->whereNotExists(function ($q) use ($periodicidad) {
                        $q->selectRaw('1')
                            ->from('laborales_empleado as lp')
                            ->whereColumn('lp.id_empleado', 'e.id')
                            ->where('lp.periodicidad_pago_sat', $periodicidad);
                    })
                    ->where(function ($q) {
                        $q->whereNull('l.periodicidad_pago_sat')
                            ->orWhereRaw("TRIM(l.periodicidad_pago_sat) = ''");
                    })
                    ->selectRaw('COUNT(DISTINCT e.id) AS sin_periodicidad')
                    ->selectRaw('COUNT(DISTINCT CASE WHEN l.sueldo_diario IS NULL OR l.sueldo_diario <= 0 THEN e.id END) AS sin_periodicidad_y_sueldo')
                    ->first();

                $resumen = [
                    'sin_periodicidad' => (int) $faltantes->sin_periodicidad,
                    'sin_periodicidad_y_sueldo' => (int) $faltantes->sin_periodicidad_y_sueldo,
                ];
            }

            return response()->json([
                'empleados' => $rows,
                'resumen' => $resumen,
            ]);
        }

        return response()->json($rows);
    }
    public function obtenerPeriodicidadesDisponibles(Request $request)
    {
        $administrator = $this->administrator($request);
        $idPortal      = (int) $administrator->id_portal;
        $idClientes    = $this->normalizeClientIds(
            $request->query('id_cliente', [])
        );

        if ($idClientes === []) {
            return response()->json([]);
        }

        $idClientes = $this->clientScope->authorizeRequestedClients(
            $administrator,
            $idClientes
        );

        $cn = DB::connection('portal_main');

        $rows = $cn->table('empleados as e')
            ->join('laborales_empleado as l', 'l.id_empleado', '=', 'e.id')
            ->join('sat_periodicidad_pago as s', 's.clave', '=', 'l.periodicidad_pago_sat')
            ->where('e.status', 1)
            ->where('e.eliminado', 0)
            ->whereIn('e.id_cliente', $idClientes)
            ->where('e.id_portal', $idPortal)
            ->whereNotNull('l.periodicidad_pago_sat')
            ->where('l.periodicidad_pago_sat', '<>', '')
            ->select([
                's.clave as id',
                's.descripcion',
            ])
            ->distinct()
            ->orderBy('s.clave')
            ->get();

        return response()->json($rows);
    }

    /*  traer prenomina   anterior
        public function empleadosMasivoPrenomina(Request $request)
        {
        $idPortal     = (int) $request->input('id_portal');
        $idPeriodo    = $request->filled('id_periodo') ? (int) $request->input('id_periodo') : null;
        $idClienteStr = (string) $request->input('id_cliente');
        $periodicidad = $request->input('periodicidad_pago');

        if (! $idClienteStr || ! $idPortal) {
        return response()->json(['message' => 'Faltan parámetros.'], 400);
        }

        $idClientes = array_filter(array_map('intval', explode(',', $idClienteStr)));

        $cn = DB::connection('portal_main');

        // Subquery seguro
        if ($idPeriodo) {
        $sub = $cn->table('pre_nomina_empleados')->where('id_periodo_nomina', $idPeriodo);
        } else {
        $sub = $cn->table('pre_nomina_empleados as p1')
        ->select('p1.*')
        ->join($cn->raw('(SELECT id_empleado, MAX(id) AS max_id FROM pre_nomina_empleados GROUP BY id_empleado) p2'),
        function ($j) {
        $j->on('p1.id_empleado', '=', 'p2.id_empleado')
        ->on('p1.id', '=', 'p2.max_id');
        });
        }

        $q = $cn->table('empleados as e')
        ->join('laborales_empleado as l', 'l.id_empleado', '=', 'e.id')
        ->join('cliente as c', 'c.id', '=', 'e.id_cliente')
        ->leftJoinSub($sub, 'p', function ($join) {
        $join->on('p.id_empleado', '=', 'e.id');
        })
        ->where('e.status', 1)
        ->where('e.eliminado', 0)
        ->whereIn('e.id_cliente', $idClientes)
        ->where('e.id_portal', $idPortal);

        if ($periodicidad) {
        $q->where('l.periodicidad_pago', $periodicidad);
        }

        $rows = $q->select([
        'e.id',
        'e.id_empleado',
        $cn->raw("CONCAT_WS(' ', e.nombre, e.paterno, e.materno) AS nombre_completo"),

        // Info laboral útil para defaults/tarifas
        'l.horas_dia',
        'l.vacaciones_disponibles',
        'l.periodicidad_pago',
        'l.sueldo_diario',
        'l.sueldo_asimilado as sueldo_asimilado_diario',
        'l.pago_hora_extra  as tarifa_hora_extra',
        'l.pago_hora_extra_a as tarifa_hora_extra_a',
        'l.pago_dia_festivo as tarifa_dia_festivo',
        'l.pago_dia_festivo_a as tarifa_dia_festivo_a',
        'l.descuento_ausencia  as tarifa_desc_ausencia',
        'l.descuento_ausencia_a as tarifa_desc_ausencia_a',

        // Sueldos calculados o guardados
        $cn->raw('COALESCE(p.sueldo_base,
        CASE l.periodicidad_pago
        WHEN "02" THEN l.sueldo_diario*7
        WHEN "03" THEN l.sueldo_diario*15
        WHEN "04" THEN l.sueldo_diario*30
        WHEN "05" THEN l.sueldo_diario*60
        ELSE l.sueldo_diario
        END
        ) AS sueldo_base'),

        $cn->raw('COALESCE(p.sueldo_asimilado,
        CASE l.periodicidad_pago
        WHEN "02" THEN l.sueldo_asimilado*7
        WHEN "03" THEN l.sueldo_asimilado*15
        WHEN "04" THEN l.sueldo_asimilado*30
        WHEN "05" THEN l.sueldo_asimilado*60
        ELSE l.sueldo_asimilado
        END
        ) AS sueldo_asimilado'),

        // Campos guardados en prenómina (alias a nombres de UI)
        'p.horas_extras                 as horas_extras',
        'p.pago_horas_extra             as pago_hora_extra',
        'p.pago_horas_extra_a           as pago_hora_extra_a',

        'p.dias_festivos                as dias_festivos',
        'p.pago_dias_festivos           as pago_dia_festivo',
        'p.pago_dias_festivos_a         as pago_dia_festivo_a',

        'p.dias_ausencia                as dias_ausencia',
        'p.descuento_ausencias          as descuento_ausencias',
        'p.descuento_ausencias_a        as descuento_ausencias_a',

        // Si tu UI usa 'vacaciones' en vez de 'dias_vacaciones', cambia el alias:
        'p.dias_vacaciones              as vacaciones', // <-- cámbialo a "vacaciones" si es necesario
        'p.pago_vacaciones              as pago_vacaciones',
        'p.pago_vacaciones_a            as pago_vacaciones_a',
        'p.prima_vacacional             as prima_vacacional',

        'p.prestamos                    as prestamo', // <-- aquí el singular para la UI

        'p.aguinaldo                    as aguinaldo',
        'p.aguinaldo_a                  as aguinaldo_a',

        'p.prestaciones_extra',
        'p.deducciones_extra',
        'p.prestaciones_extra_a',
        'p.deducciones_extra_a',

        $cn->raw('COALESCE(p.sueldo_total,0)  as sueldo_total'),
        $cn->raw('COALESCE(p.sueldo_total_a,0) as sueldo_total_a'),
        $cn->raw('COALESCE(p.sueldo_total_t, COALESCE(p.sueldo_total,0)+COALESCE(p.sueldo_total_a,0)) as sueldo_total_t'),

        'c.nombre as nombre_cliente',
        ])
        ->get();

        // Log: cuántos y primera fila
        if ($rows->count()) {
        $first = (array) $rows->first();
        Log::info('empleadosMasivoPrenomina', [
        'count'      => $rows->count(),
        'first_keys' => array_keys($first),
        'first_row'  => $first,
        ]);
        }

        // Decodificar JSONs
        $rows = collect($rows)->map(function ($e) {
        foreach (['prestaciones_extra', 'deducciones_extra', 'prestaciones_extra_a', 'deducciones_extra_a'] as $k) {
        $v     = $e->$k ?? '[]';
        $e->$k = is_string($v) ? (json_decode($v, true) ?: []): (is_array($v) ? $v : []);
        }
        return $e;
        })->values();

        return response()->json($rows);
        }
 */
    // use Illuminate\Http\Request;
    // use Illuminate\Support\Facades\{Log, DB, Validator};
    // use App\Models\{PreNominaEmpleado, LaboralesEmpleado};

    public function guardarPrenominaMasiva(Request $request)
    {
        /* ===== Helpers ===== */
        $num = static fn ($v) => (float) ($v ?? 0);
        $jsonArr = function ($v, string $field) {
            if ($v === null || $v === '') {
                return [];
            }
            $decoded = is_string($v) ? json_decode($v, true) : $v;
            if (! is_array($decoded) || ! array_is_list($decoded) || (is_string($v) && ! str_starts_with(ltrim($v), '['))) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    $field => ['Los conceptos deben ser una lista JSON válida.'],
                ]);
            }
            return $decoded;
        };

        /* ===== Validación ===== */
        $validator = Validator::make($request->all(), [
            'id_periodo_nomina'       => 'required|integer|exists:portal_main.periodos_nomina,id',
            'datos'                   => 'required|array|min:1',

            // PK real de empleados (guardada en pre_nomina_empleados.id_empleado)
            'datos.*.id'              => 'required|integer|min:1|distinct|exists:portal_main.empleados,id',

            // Totales mínimos
            'datos.*.sueldo_base'     => 'required|numeric|min:0',
            'datos.*.sueldo_total'    => 'required|numeric|min:0',
            'datos.*.sueldo_total_a'  => 'required|numeric|min:0',
            'datos.*.sueldo_total_t'  => 'required|numeric|min:0',

            'datos.*.sueldo_asimilado' => 'nullable|numeric',
            'datos.*.horas_extras' => 'nullable|numeric',
            'datos.*.horas_extras_triples' => 'nullable|numeric|min:0',
            'datos.*.pago_hora_extra' => 'nullable|numeric',
            'datos.*.pago_hora_extra_a' => 'nullable|numeric',
            'datos.*.dias_festivos' => 'nullable|numeric',
            'datos.*.pago_dia_festivo' => 'nullable|numeric',
            'datos.*.pago_dia_festivo_a' => 'nullable|numeric',
            'datos.*.dias_ausencia' => 'nullable|numeric',
            'datos.*.descuento_ausencias' => 'nullable|numeric',
            'datos.*.descuento_ausencias_a' => 'nullable|numeric',
            'datos.*.dias_vacaciones' => 'nullable|numeric',
            'datos.*.prima_vacacional' => 'nullable|numeric',
            'datos.*.pago_vacaciones' => 'nullable|numeric',
            'datos.*.pago_vacaciones_a' => 'nullable|numeric',
            'datos.*.aguinaldo' => 'nullable|numeric',
            'datos.*.aguinaldo_a' => 'nullable|numeric',
            'datos.*.prestamo' => 'nullable|numeric',

            // Alias opcionales
            'datos.*.codigo_empleado' => 'nullable|string',
            'datos.*.id_empleado'     => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Datos inválidos',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $idPeriodoNomina = (int) $request->input('id_periodo_nomina');
        $datos           = $request->input('datos', []);
        $administrator   = $this->administrator($request);
        $idPortal        = (int) $administrator->id_portal;

        return DB::connection('portal_main')->transaction(function () use ($datos, $idPeriodoNomina, $administrator, $idPortal, $num, $jsonArr) {
            $periodo = $this->lockPrenominaPeriod($idPeriodoNomina, $idPortal);
            $employeeIds = collect($datos)
                ->pluck('id')
                ->map(fn($id) => (int) $id)
                ->filter(fn($id) => $id > 0)
                ->unique()
                ->values();

            $employees = Empleado::query()
                ->whereIn('id', $employeeIds->all())
                ->where('id_portal', $idPortal)
                ->get(['id', 'id_cliente', 'id_empleado']);

            if ($employees->count() !== $employeeIds->count()) {
                throw new AuthorizationException(
                    'Uno o más empleados no pertenecen al portal autenticado.'
                );
            }

            $this->clientScope->authorizeRequestedClients(
                $administrator,
                $employees
                    ->pluck('id_cliente')
                    ->map(fn($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all()
            );

            if (
                $periodo->id_cliente !== null
                && $employees->contains(
                    fn($employee) =>
                    (int) $employee->id_cliente !==
                    (int) $periodo->id_cliente
                )
            ) {
                throw new AuthorizationException(
                    'Uno o más empleados no corresponden al cliente del periodo.'
                );
            }
            if ($periodo->estatus !== 'pendiente') {
                abort(409, 'El periodo no está pendiente y no permite modificar la prenómina.');
            }

            // Una consulta para las referencias salariales de todo el lote.
            $laborales = LaboralesEmpleado::query()
                ->whereIn('id_empleado', $employeeIds->all())
                ->get(['id_empleado', 'sueldo_diario', 'sueldo_asimilado', 'periodicidad_pago', 'periodicidad_pago_sat',
                    'pago_hora_extra', 'pago_hora_extra_a', 'pago_dia_festivo', 'pago_dia_festivo_a',
                    'descuento_ausencia', 'descuento_ausencia_a', 'prima_vacacional']);
            if ($laborales->count() !== $employeeIds->count() || $laborales->pluck('id_empleado')->unique()->count() !== $employeeIds->count()) {
                abort(422, 'Uno o más empleados no tienen una referencia laboral única.');
            }
            $laborales = $laborales->keyBy('id_empleado');
            $employees = $employees->keyBy('id');
            $procesados = [];
            $creados = 0;
            $actualizados = 0;

            foreach ($datos as $index => $item) {
                $empleadoIdPk = (int) $item['id'];
                $codigoEmpleado = (string) $employees->get($empleadoIdPk)->id_empleado;

                $datosEmpleado = [
                    'sueldo_base'           => $num($item['sueldo_base'] ?? 0),
                    'sueldo_asimilado'      => $num($item['sueldo_asimilado'] ?? 0),

                    'horas_extras'          => $num($item['horas_extras'] ?? 0),
                    'pago_horas_extra'      => $num($item['pago_hora_extra'] ?? 0),
                    'pago_horas_extra_a'    => $num($item['pago_hora_extra_a'] ?? 0),

                    'dias_festivos'         => $num($item['dias_festivos'] ?? 0),
                    'pago_dias_festivos'    => $num($item['pago_dia_festivo'] ?? 0),
                    'pago_dias_festivos_a'  => $num($item['pago_dia_festivo_a'] ?? 0),

                    'dias_ausencia'         => $num($item['dias_ausencia'] ?? 0),
                    'descuento_ausencias'   => $num($item['descuento_ausencias'] ?? 0),
                    'descuento_ausencias_a' => $num($item['descuento_ausencias_a'] ?? 0),

                    'dias_vacaciones'       => $num($item['dias_vacaciones'] ?? 0),
                    'prima_vacacional'      => $num($item['prima_vacacional'] ?? 0),
                    'pago_vacaciones'       => $num($item['pago_vacaciones'] ?? 0),
                    'pago_vacaciones_a'     => $num($item['pago_vacaciones_a'] ?? 0),

                    'aguinaldo'             => $num($item['aguinaldo'] ?? 0),
                    'aguinaldo_a'           => $num($item['aguinaldo_a'] ?? 0),

                    // FE manda "prestamo" => columna "prestamos"
                    'prestamos'             => $num($item['prestamo'] ?? 0),

                    // JSON (el modelo los castea a array)
                    'prestaciones_extra'    => $jsonArr($item['prestaciones_extra'] ?? [], "datos.{$index}.prestaciones_extra"),
                    'deducciones_extra'     => $jsonArr($item['deducciones_extra'] ?? [], "datos.{$index}.deducciones_extra"),
                    'prestaciones_extra_a'  => $jsonArr($item['prestaciones_extra_a'] ?? [], "datos.{$index}.prestaciones_extra_a"),
                    'deducciones_extra_a'   => $jsonArr($item['deducciones_extra_a'] ?? [], "datos.{$index}.deducciones_extra_a"),

                    'sueldo_total'          => $num($item['sueldo_total'] ?? 0),
                    'sueldo_total_a'        => $num($item['sueldo_total_a'] ?? 0),
                    'sueldo_total_t'        => $num($item['sueldo_total_t'] ?? (
                        $num($item['sueldo_total'] ?? 0) + $num($item['sueldo_total_a'] ?? 0)
                    )),
                ];

                if (array_key_exists('horas_extras_triples', $item)) {
                    $datosEmpleado['horas_extras_triples'] = $item['horas_extras_triples'];
                }
                $registro = $this->persistPrenomina($empleadoIdPk, $periodo, $datosEmpleado, $laborales->get($empleadoIdPk), $codigoEmpleado);
                if ($registro->wasRecentlyCreated) {
                    $creados++;
                } else {
                    $actualizados++;
                }
                $procesados[] = [
                    'empleado_pk' => $empleadoIdPk,
                    'codigo_empleado' => $codigoEmpleado,
                    'accion' => $registro->wasRecentlyCreated ? 'creado' : 'actualizado',
                    'id_registro' => $registro->id,
                ];
            }

            return response()->json([
                'success' => true,
                'message' => 'Prenómina procesada exitosamente',
                'data' => [
                    'creados' => $creados,
                    'actualizados' => $actualizados,
                    'errores' => 0,
                    'procesados' => $procesados,
                    'errores_detalle' => [],
                ],
            ], 200);
        });
    }

}

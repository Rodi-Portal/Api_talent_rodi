<?php
namespace App\Http\Controllers\Empleados;

use App\Exports\CargaMasivaPlantillaExport;
use App\Exports\EmpleadosGeneralExport;
use App\Exports\EmpleadosLaboralesExport;
use App\Exports\EmpleadosMedicalExport;
use App\Http\Controllers\Controller;
use App\Imports\EmpleadosGeneralImport;
use App\Imports\EmpleadosImport;
use App\Imports\EmpleadosLaboralesImport;
use App\Imports\MedicalInfoImport;
use App\Models\Auth\AdministradorAuth;
use App\Models\Departamento;
use App\Models\Empleado;
use App\Models\PuestoEmpleado;
use App\Services\Auth\AdminClientScopeService;
use App\Services\Auth\AdminEmployeeScopeService;
use App\Services\SatCatalogosService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Excel as ExcelExcel;
use Maatwebsite\Excel\Facades\Excel;

// Importa correctamente el controlador base

class CsvController extends Controller
{
    public function downloadTemplate()
    {
        // Aquí defines los encabezados para la descarga de Excel
        $encabezados = [
            'ID Empleado',
            'Nombre*',
            'Apellido Paterno*',
            'Apellido Materno',
            'Teléfono*',
            'Correo Electrónico',
            'Puesto',
            'Departamento',
            'Fecha de Nacimiento',
            'CURP',
            'NSS',
            'RFC',
            'Calle',
            'Número Exterior',
            'Número Interior',
            'Colonia',
            'Ciudad',
            'Estado',
            'País',
            'Código Postal',
            'Fecha de Ingreso',
        ];

        // Llamar a la clase de exportación para la plantilla
        return Excel::download(new CargaMasivaPlantillaExport($encabezados), 'plantilla_carga_masiva.xlsx');
    }

    public function import(Request $request)
    {
        $errors = [];

        $validator = Validator::make($request->all(), [
            'file'       => 'required|file|mimes:xlsx,csv',
            'creacion'   => 'required|date',
            'edicion'    => 'required|date',
            'id_portal'  => 'required|numeric',
            'id_usuario' => 'required|numeric',
            'id_cliente' => 'required|numeric',
        ]);

        if (! $request->hasFile('file')) {
            \Log::error('No se detectó archivo en la solicitud.');
            return response()->json([
                'success' => false,
                'message' => 'No se detectó archivo en la solicitud.',
            ], 422);
        }

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Errores de validación.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $file = $request->file('file');

        $generalData = [
            'creacion'   => $request->input('creacion'),
            'edicion'    => $request->input('edicion'),
            'id_portal'  => $request->input('id_portal'),
            'id_usuario' => $request->input('id_usuario'),
            'id_cliente' => $request->input('id_cliente'),
        ];

        try {
            // Leer las cabeceras del archivo
            $rawHeadings = Excel::toArray(
                new class implements \Maatwebsite\Excel\Concerns\Import {},
                $file
            )[0][0] ?? [];

            // Filtrar solo cabeceras que sean strings y no estén vacías
            $filteredRawHeadings = array_filter($rawHeadings, function ($item) {
                return is_string($item) && trim($item) !== '';
            });

            $headings = array_map('strtolower', array_map('trim', $filteredRawHeadings));

            // Cabeceras esperadas
            $expectedHeadings = [
                'nombre*',
                'apellido paterno*',
                'apellido materno',
                'teléfono*',
                'correo electrónico',
                'puesto',
                'departamento',
                'curp',
                'nss',
                'rfc',
                'id empleado',
                'calle',
                'número exterior',
                'colonia',
                'ciudad',
                'estado',
                'país',
                'código postal',
                'fecha de nacimiento',
                'Fecha de ingreso',
            ];

            $normalizeHeaders = function ($headers) {
                return array_map(function ($header) {
                    return strtolower(trim($header));
                }, $headers);
            };

            $normalizedHeadings         = $normalizeHeaders($headings);
            $normalizedExpectedHeadings = $normalizeHeaders($expectedHeadings);

            // Detectar diferencias
            $extraHeadings   = array_diff($normalizedHeadings, $normalizedExpectedHeadings);
            $missingHeadings = array_diff($normalizedExpectedHeadings, $normalizedHeadings);

            // Verificamos si hay diferencia
            if (! empty($missingHeadings)) {
                \Log::error('Faltan cabeceras obligatorias.', [
                    'cabeceras_detectadas' => $headings,
                    'cabeceras_esperadas'  => $expectedHeadings,
                    'cabeceras_faltantes'  => $missingHeadings,
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Faltan columnas obligatorias en el archivo.',
                    'errors'  => ['file' => 'El archivo no contiene todas las columnas requeridas.'],
                ], 422);
            }

            // Importar los datos
            $import = new EmpleadosImport($generalData);
            Excel::import($import, $file);

            $duplicados      = $import->getDuplicados();
            $totalInsertados = $import->getInsertados();

            return response()->json([
                'success'          => true,
                'message'          => $totalInsertados . ' Empleados importados correctamente',
                'total_duplicados' => count($duplicados),
                'duplicados'       => $duplicados,
            ], 200);
        } catch (\Exception $e) {
            \Log::error('Error al importar el archivo:', ['mensaje' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Error al importar el archivo: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function downloadTemplateMedical(Request $request)
    {
        $empleadoId = $request->query('empleado_id');
        // Log::info('ID recibido desde el frontend:', ['empleado_id' => $empleadoId]);

        if (! $empleadoId) {
            Log::warning('No se proporcionó ID de empleado en la solicitud');
            return response()->json(['error' => 'ID de empleado no proporcionado'], 400);
        }

        $request->validate(['empleado_id' => 'required|integer|min:1']);
        $administrator = $request->user();
        abort_unless($administrator instanceof AdministradorAuth, 403);

        $empleado = app(AdminEmployeeScopeService::class)->authorizeEmployee(
            $administrator,
            (int) $empleadoId
        );
        // Log::info('Empleado encontrado:', $empleado->toArray());

        $cliente = $empleado->cliente;
        // Log::info('Cliente del empleado:', $cliente ? $cliente->toArray() : 'No encontrado');

        if (! $cliente) {
            return response()->json(['error' => 'Cliente no encontrado para el empleado'], 404);
        }

        // Obtener empleados del mismo cliente con la información médica
        $empleados = DB::connection('portal_main')->table('empleados')
            ->leftJoin('medical_info', 'empleados.id', '=', 'medical_info.id_empleado')
            ->where('empleados.id_portal', (int) $administrator->id_portal)
            ->where('empleados.id_cliente', $cliente->id)
            ->where('empleados.status', 1)
            ->where('empleados.eliminado', 0)
            ->select([
                'empleados.id',
                'empleados.id_empleado',
                DB::raw("CONCAT_WS(' ', empleados.nombre, empleados.paterno, empleados.materno) as nombre_completo"),
                // Campos de medical_info excepto creacion y edicion
                'medical_info.id_empleado',
                'medical_info.peso',
                'medical_info.edad',
                'medical_info.alergias_medicamentos',
                'medical_info.alergias_alimentos',
                'medical_info.enfermedades_cronicas',
                'medical_info.cirugias',
                'medical_info.tipo_sangre',
                'medical_info.contacto_emergencia',
                'medical_info.medicamentos_frecuentes',
                'medical_info.lesiones',
                'medical_info.otros_padecimientos',
                'medical_info.otros_padecimientos2',
            ])
            ->get();
        //Log::info('Datos médicos de empleados:', $empleados->toArray());

        return Excel::download(new EmpleadosMedicalExport($empleados), 'plantilla_informacion_medica.xlsx');
    }

    public function downloadTemplateGeneral(Request $request)
    {
        $empleadoId = $request->query('empleado_id');
        if (! $empleadoId) {
            return response()->json(['error' => 'ID de empleado no proporcionado'], 400);
        }

        // Empleado de referencia para obtener ámbito portal/cliente
        $empleado  = Empleado::with('cliente')->findOrFail($empleadoId);
        $portalId  = (int) $empleado->id_portal;
        $clienteId = (int) $empleado->id_cliente;

        // Empleados activos del mismo cliente (con relaciones necesarias para el export)
        $empleados = Empleado::on('portal_main')
            ->with([
                'camposExtra:id,id_empleado,nombre,valor',
                'domicilioEmpleado:id,pais,estado,ciudad,colonia,calle,num_int,num_ext,cp',
                'depto:id,nombre',
                'puestoRel:id,nombre',
            ])
            ->where('id_cliente', $clienteId)
            ->where('status', 1)
            ->where('eliminado', 0)
            ->get([
                'id',
                'id_empleado',
                'id_domicilio_empleado', // necesario para relación
                'id_portal',
                'id_cliente',
                'id_departamento',
                'id_puesto',
                'nombre',
                'paterno',
                'materno',
                'telefono',
                'correo',
                'rfc',
                'curp',
                'nss',
                'departamento', // legacy
                'puesto',       // legacy
                'fecha_nacimiento',
                'fecha_ingreso',
            ]);

        // Catálogos por ámbito (portal/cliente) para listas desplegables
        $deps = Departamento::on('portal_main')
            ->where('id_portal', $portalId)
            ->where('id_cliente', $clienteId)
            ->where('status', 1)
            ->orderBy('nombre')
            ->pluck('nombre')
            ->map(fn($n) => trim((string) $n))
            ->filter(fn($n) => $n !== '')
            ->unique()
            ->values()
            ->all();

        $puestos = PuestoEmpleado::on('portal_main')
            ->where('id_portal', $portalId)
            ->where('id_cliente', $clienteId)
            ->where('status', 1)
            ->orderBy('nombre')
            ->pluck('nombre')
            ->map(fn($n) => trim((string) $n))
            ->filter(fn($n) => $n !== '')
            ->unique()
            ->values()
            ->all();
        \Log::info('Export — deps=' . count($deps) . ' puestos=' . count($puestos));

        // Descarga del Excel (el export ya pinta columnas Selección/Otro y valida con dropdown)
        return Excel::download(
            new EmpleadosGeneralExport($empleados, $deps, $puestos),
            'plantilla_general_info.xlsx'
        );
    }

    public function importGeneralInfo(Request $request)
    {
        $request->validate([
            'file'       => 'required|file|mimes:xlsx,xls,csv',
            'id_cliente' => 'required|integer',
        ]);

        $idCliente = (int) $request->input('id_cliente');

        $idPortal = Empleado::on('portal_main')
            ->where('id_cliente', $idCliente)
            ->whereNotNull('id_portal')
            ->value('id_portal');

        if (! $idPortal) {
            return response()->json([
                'error' => 'No fue posible identificar el portal asociado a la sucursal.',
            ], 422);
        }

        try {
            Excel::import(
                new EmpleadosGeneralImport((int) $idPortal, $idCliente),
                $request->file('file')
            );

            return response()->json([
                'success' => 'Información actualizada e importada correctamente',
            ]);
        } catch (\Throwable $e) {
            Log::error('Error al importar información general', [
                'id_portal'  => $idPortal,
                'id_cliente' => $idCliente,
                'mensaje'    => $e->getMessage(),
                'trace'      => $e->getTraceAsString(),
            ]);

            return response()->json([
                'error' => 'Error al procesar el archivo: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function uploadMedicalInfo(Request $request)
    {
        $request->validate([
            'file'   => 'required|mimes:xlsx,xls',
            'id_rol' => 'required|integer',
        ]);
        if (! $request->hasFile('file')) {
            return response()->json(['error' => 'No se proporcionó un archivo'], 400);
        }
        if (! $request->has('id_cliente')) {
            return response()->json(['error' => 'No esta  asociado a una sucursal refresque la  pagina  e intentelo nuevamente'], 400);
        }
        $request->validate(['id_cliente' => 'required|integer|min:1']);
        $administrator = $request->user();
        abort_unless($administrator instanceof AdministradorAuth, 403);

        $clientIds = app(AdminClientScopeService::class)->authorizeRequestedClients(
            $administrator,
            [(int) $request->input('id_cliente')]
        );
        $id_cliente = (int) $clientIds[0];
        $idPortal = (int) $administrator->id_portal;

        try {
            DB::connection('portal_main')->transaction(function () use ($request, $id_cliente, $idPortal) {
                Excel::import(new MedicalInfoImport($id_cliente, $idPortal), $request->file('file'));
            });

            return response()->json(['message' => 'Información médica actualizada correctamente.']);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Error al procesar el archivo: ' . $e->getMessage()], 500);
        }
    }

    public function downloadTemplateLaboral(Request $request)
    {
        $request->validate(['id_cliente' => 'required|integer|min:1']);
        $administrator = $request->user('sanctum');
        abort_unless($administrator instanceof AdministradorAuth, 403);
        $id_cliente = (int) $request->query('id_cliente');
        $ids = app(AdminClientScopeService::class)->authorizeRequestedClients($administrator, [$id_cliente]);
        abort_unless(in_array($id_cliente, array_map('intval', $ids), true), 403);

        $empleados = DB::connection('portal_main')->table('empleados')
            ->leftJoin('laborales_empleado as LAB', 'empleados.id', '=', 'LAB.id_empleado')
            ->where('empleados.id_portal', (int) $administrator->id_portal)
            ->where('empleados.id_cliente', $id_cliente)
            ->where('empleados.status', 1)
            ->where('empleados.eliminado', 0)
            ->select([
                'empleados.id',
                'empleados.id_empleado',
                DB::raw("CONCAT_WS(' ', empleados.nombre, empleados.paterno, empleados.materno) as nombre_completo"),

                // Legacy (se quedan para referencia en la plantilla)
                'LAB.tipo_contrato',
                'LAB.otro_tipo_contrato',
                'LAB.tipo_regimen',
                'LAB.tipo_jornada',
                'LAB.horas_dia',
                'LAB.horas_semana',
                'LAB.grupo_nomina',
                'LAB.periodicidad_pago',
                'LAB.sindicato',
                'LAB.dias_descanso',
                'LAB.vacaciones_disponibles',
                'LAB.sueldo_diario',
                'LAB.sueldo_asimilado',
                'LAB.pago_dia_festivo',
                'LAB.pago_dia_festivo_a',
                'LAB.pago_hora_extra',
                'LAB.pago_hora_extra_a',
                'LAB.dias_aguinaldo',
                'LAB.prima_vacacional',
                'LAB.prestamo_pendiente',
                'LAB.descuento_ausencia',
                'LAB.descuento_ausencia_a',

                // ✅ Claves SAT (para que el export pueda mostrar descripciones correctas)
                'LAB.tipo_contrato_sat',
                'LAB.tipo_regimen_sat',
                'LAB.tipo_jornada_sat',
                'LAB.periodicidad_pago_sat',
            ])
            ->get();

        $sat = new SatCatalogosService();
        return Excel::download(new EmpleadosLaboralesExport($empleados, $sat), 'plantilla_informacion_laboral.xlsx');
    }

    public function uploadLaboralesInfo(Request $request)
    {
        $request->validate([
            'file'       => 'required|file|mimes:xlsx,xls,csv',
            'id_cliente' => 'required|integer|min:1',
        ]);

        if (! $request->hasFile('file')) {
            return response()->json(['error' => 'No se proporcionó un archivo'], 400);
        }

        $idCliente = (int) $request->input('id_cliente');
        $administrator = $request->user('sanctum');
        abort_unless($administrator instanceof AdministradorAuth, 403);
        $ids = app(AdminClientScopeService::class)->authorizeRequestedClients($administrator, [$idCliente]);
        abort_unless(in_array($idCliente, array_map('intval', $ids), true), 403);

        $request->attributes->set('auditoria_request_id', (string) \Illuminate\Support\Str::uuid());

        try {
            // Mejor por el contenedor (respeta bindings/config)
            $sat = app(SatCatalogosService::class);

            DB::connection('portal_main')->transaction(function () use ($idCliente, $sat, $administrator, $request) {
                Excel::import(
                    new EmpleadosLaboralesImport($idCliente, $sat, $administrator, $request),
                    $request->file('file'),
                    ExcelExcel::XLSX
                );
            });

            return response()->json(['message' => 'Importación completada correctamente.'], 200);

        } catch (\Throwable $e) {
            Log::error('uploadLaboralesInfo error', ['error_tipo' => get_class($e)]);
            if ($e instanceof \Illuminate\Validation\ValidationException && isset($e->errors()['horasSemana'])) {
                return response()->json(['error' => $e->errors()['horasSemana'][0]], 422);
            }
            if ($e->getMessage() === 'import_employee_identifier_mismatch') {
                return response()->json(['error' => 'import_employee_identifier_mismatch'], 422);
            }
            return response()->json(['error' => 'No se pudo completar la importación. No se guardaron los cambios.'], 422);
        }
    }

}

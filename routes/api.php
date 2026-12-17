<?php
use App\Http\Controllers\ApiCandidatoConProyectoPrevioController;
use App\Http\Controllers\ApiCandidatoSinEseController;
use App\Http\Controllers\ApiClientesController;
use App\Http\Controllers\ApiGetArea;
use App\Http\Controllers\ApiGetCandidatosByCliente;
use App\Http\Controllers\ApiGetDopingDetalles;
use App\Http\Controllers\ApiGetMedicoDetalles;
use App\Http\Controllers\Api\Admin\AdminAuthBridgeController;
use App\Http\Controllers\Api\Comunicacion360\AccesosAsistenciaSucursalController;
use App\Http\Controllers\Api\Comunicacion360\AccesosChecadorController;
use App\Http\Controllers\Api\Comunicacion360\AccesosChecadorGestionController;
use App\Http\Controllers\Api\Comunicacion360\AccesosChecadorReportesController;
use App\Http\Controllers\Api\Comunicacion360\AccesosController;
use App\Http\Controllers\Api\Comunicacion360\AccesosIpController;
use App\Http\Controllers\Api\Comunicacion360\AccesosTareasController;
use App\Http\Controllers\Api\Comunicacion360\ChecadorEventosController;
use App\Http\Controllers\Api\Comunicacion360\Checador\ChecadaDispositivoController;
use App\Http\Controllers\Api\Comunicacion360\Checador\ChecadorAsignacionController;
use App\Http\Controllers\Api\Comunicacion360\Checador\ChecadorChecadaPlantillaController;
use App\Http\Controllers\Api\Comunicacion360\Checador\ChecadorChecadasMasivasController;
use App\Http\Controllers\Api\Comunicacion360\Checador\ChecadorHorarioPlantillaController;
use App\Http\Controllers\Api\Comunicacion360\Checador\ChecadorImportExportController;
use App\Http\Controllers\Api\Comunicacion360\Checador\ChecadorIncidenciasMasivasController;
use App\Http\Controllers\Api\Comunicacion360\Checador\ChecadorMetodoController;
use App\Http\Controllers\Api\Comunicacion360\Checador\ChecadorQrController;
use App\Http\Controllers\Api\Comunicacion360\Checador\ChecadorUbicacionesController;
use App\Http\Controllers\Api\Comunicacion360\Checador\ChecadorValidacionController;
use App\Http\Controllers\Api\Comunicacion360\EmployeeProfileAnalysisController;
use App\Http\Controllers\Api\Comunicacion360\Incidencias\IncidenciasCalendarioController;
//use App\Http\Controllers\Api\Comunicacion360\Checador\HikvisionEventController;
use App\Http\Controllers\Api\Comunicacion360\PlantillasController;
use App\Http\Controllers\Api\Empleado\AuthController;
use App\Http\Controllers\Api\Empleado\EmpleadoApproversController;
use App\Http\Controllers\Api\Empleado\EmpleadoAprobacionesController;
use App\Http\Controllers\Api\Empleado\EmpleadoChecadorController;
use App\Http\Controllers\Api\Empleado\EmpleadoDashboardController;
use App\Http\Controllers\Api\Empleado\EmpleadoDocumentoCorporativoController;
use App\Http\Controllers\Api\Empleado\EmpleadoEventoConfirmacionesController;
use App\Http\Controllers\Api\Empleado\EmpleadoHorasExtraController;
use App\Http\Controllers\Api\Empleado\EmpleadoIncidenciasController;
use App\Http\Controllers\Api\Empleado\EmpleadoRenovacionArchivoController;
use App\Http\Controllers\Api\Empleado\EmpleadoSucursalController;
use App\Http\Controllers\Api\Empleado\EmpleadoTareasController;
use App\Http\Controllers\Api\Empleado\ProfileController;
use App\Http\Controllers\Api\PreEmpleado\PreEmpleadoDocumentoController;
use App\Http\Controllers\Api\Reclutamiento\BolsaDocumentoController;
use App\Http\Controllers\Api\Rodi\ReporteBecasController;
use App\Http\Controllers\Api\Rodi\RodiCandidateDocumentController;
use App\Http\Controllers\Auth\PermissionController;
use App\Http\Controllers\Comunicacion\CalendarioController;
use App\Http\Controllers\Comunicacion\ChecadasController;
use App\Http\Controllers\Comunicacion\ChecadorController;
use App\Http\Controllers\Comunicacion\PoliticasAsistenciaController;
use App\Http\Controllers\Comunicacion\RecordatorioController;
use App\Http\Controllers\ConfiguracionColumnasController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Dashboard\OrganigramaController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\Empleados\ApiEmpleadoController;
use App\Http\Controllers\Empleados\CatalogosController;
use App\Http\Controllers\Empleados\ClienteInformacionInternaController;
use App\Http\Controllers\Empleados\CsvController;
use App\Http\Controllers\Empleados\CursosController;
use App\Http\Controllers\Empleados\DocumentoInternoController;
use App\Http\Controllers\Empleados\DocumentOptionController;
use App\Http\Controllers\Empleados\EmpleadoArchivoController;
use App\Http\Controllers\Empleados\EmpleadoCompartidoController;
use App\Http\Controllers\Empleados\EmpleadoController;
use App\Http\Controllers\Empleados\EmpleadoMatrizRequisitoController;
use App\Http\Controllers\Empleados\EvaluacionController;
use App\Http\Controllers\Empleados\EviarEmpleadoRodi;
use App\Http\Controllers\Empleados\IncidenciasController;
use App\Http\Controllers\Empleados\LaboralesController;
use App\Http\Controllers\Empleados\MedicalInfoController;
use App\Http\Controllers\Empleados\MensajeriaController;
use App\Http\Controllers\Empleados\NotificacionController;
use App\Http\Controllers\Empleados\SolicitudRenovacionArchivoController;
use App\Http\Controllers\EmployeePhotoController;
use App\Http\Controllers\ExEmpleados\FormerEmpleadoController;
use App\Http\Controllers\ImageController;
use App\Http\Controllers\PeriodoNominaController;
use App\Http\Controllers\Plantillas\PlantillaController;
use App\Http\Controllers\PreEmpleado\PreEmpleadoController;
use App\Http\Controllers\ProyectosHistorialController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\Sat\SatCatalogosController;
use App\Http\Controllers\TestController;
use App\Http\Controllers\WhatsAppController;
use App\Modules\AuthCore\Controllers\AdminRecoveryController;
use App\Modules\AuthCore\Controllers\EmpleadoRecoveryController;
use Illuminate\Http\Request;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
 */
//  rutas  para  envio de  mensajes  de  whatsssApp
Route::prefix('rodi')->group(function () {
    Route::get('/reportes/becas/{id_candidato}', [ReporteBecasController::class, 'show']);
});

Route::prefix('empleado/auth')->group(function () {
    Route::post('/recovery/send', [EmpleadoRecoveryController::class, 'sendOtp']);
    Route::post('/recovery/verify', [EmpleadoRecoveryController::class, 'verifyOtp']);
    Route::post('/recovery/reset', [EmpleadoRecoveryController::class, 'resetPassword']);
    Route::post('recovery/check-user', [EmpleadoRecoveryController::class, 'checkUser']);
    Route::post('/recovery/verify-phone', [EmpleadoRecoveryController::class, 'verifyPhone']);
});

Route::prefix('admin/auth')->group(function () {
    Route::post(
        '/exchange',
        [AdminAuthBridgeController::class, 'exchange']
    )->middleware('throttle:20,1');

    Route::post(
        '/logout',
        [AdminAuthBridgeController::class, 'logout']
    )->middleware('auth:sanctum');
    Route::post('/recovery/check-user', [AdminRecoveryController::class, 'checkUser']);
    Route::post('/recovery/send', [AdminRecoveryController::class, 'sendOtp']);
    Route::post('/recovery/verify-phone', [AdminRecoveryController::class, 'verifyPhone']);
    Route::post('/recovery/verify', [AdminRecoveryController::class, 'verifyOtp']);
    Route::post('/recovery/reset', [AdminRecoveryController::class, 'resetPassword']);
});

Route::middleware(['api'])->group(function () {
    Route::get(
        '/usuarios/{idUsuario}/sucursales-permitidas',
        [EmpleadoSucursalController::class, 'sucursalesPermitidas']
    );
    Route::post(
        '/empleados/{idEmpleado}/cambiar-sucursal',
        [EmpleadoSucursalController::class, 'cambiarSucursal']
    );
    //// */ rutas  para  el organigrama
    Route::prefix('organigrama')
        ->middleware(['auth:sanctum', 'admin.session'])
        ->group(function () {

            /*
            * Lectura del organigrama.
            */
            Route::get('/root', [OrganigramaController::class, 'getRoot'])
                ->middleware('admin.permission:dashboards.organigrama.ver');

            Route::get('/children', [OrganigramaController::class, 'getChildren'])
                ->middleware('admin.permission:dashboards.organigrama.ver');

            Route::get('/', [OrganigramaController::class, 'index'])
                ->middleware('admin.permission:dashboards.organigrama.ver');

            Route::get(
                '/primer-cliente-con-datos',
                [OrganigramaController::class, 'primerClienteConDatos']
            )->middleware('admin.permission:dashboards.organigrama.ver');

            Route::get('/options', [OrganigramaController::class, 'options'])
                ->middleware('admin.permission:dashboards.organigrama.ver');

            /*
            * Crear nodos.
            */
            Route::post('/', [OrganigramaController::class, 'store'])
                ->middleware('admin.permission:dashboards.organigrama.crear');
            Route::post(
                '/{id}/insertar-superior',
                [OrganigramaController::class, 'insertAbove']
            )->middleware([
                'admin.permission:dashboards.organigrama.crear',
                'admin.permission:dashboards.organigrama.editar',
            ]);
            /*
            * Editar nodos.
            */
            Route::put('/{id}', [OrganigramaController::class, 'update'])
                ->middleware('admin.permission:dashboards.organigrama.editar');

            /*
            * Eliminar nodos / ramas.
            */
            Route::delete('/{id}', [OrganigramaController::class, 'destroy'])
                ->middleware('admin.permission:dashboards.organigrama.eliminar');

            /*
            * Operaciones relacionadas con asignación de empleados.
            */
            Route::get(
                '/empleados-disponibles',
                [OrganigramaController::class, 'empleadosDisponibles']
            )->middleware([
                'admin.permission:dashboards.organigrama.ver',
                'admin.permission:dashboards.organigrama.asignar_empleados',
            ]);

            Route::put(
                '/{id}/remove-employee',
                [OrganigramaController::class, 'removeEmployee']
            )->middleware(
                'admin.permission:dashboards.organigrama.asignar_empleados'
            );

            /*
            * Crear varios nodos + asignar empleados.
            * Requiere las dos capacidades.
            */
            Route::post(
                '/bulk-children',
                [OrganigramaController::class, 'storeBulkChildren']
            )->middleware([
                'admin.permission:dashboards.organigrama.crear',
                'admin.permission:dashboards.organigrama.asignar_empleados',
            ]);
        });

    Route::middleware(['auth:sanctum', 'admin.session'])
        ->group(function () {
            Route::get(
                '/admin/clientes-permitidos',
                [\App\Http\Controllers\Api\Admin\AdminClientCatalogController::class, 'index']
            );


            Route::get(
                '/dashboard/summary',
                [DashboardController::class, 'summary']
            );

            Route::get(
                '/dashboard/kpi-detail',
                [DashboardController::class, 'kpiDetail']
            );
        });
    Route::post('/send-message', [WhatsAppController::class, 'sendMessage']);
    Route::post('/send-message-movimiento', [WhatsAppController::class, 'sendMessage_movimiento_aspirante']);
    Route::post('/send-message-comentario-reclu', [WhatsAppController::class, 'sendMessage_comentario_reclu']);
    Route::post('/send-message-comentario-cliente', [WhatsAppController::class, 'sendMessage_comentario_cliente']);
    Route::post('/send-message-requisicion-cliente', [WhatsAppController::class, 'sendMessage_requisicion_cliente']);

    //// */ ruta  de  examen  medico
    Route::get('/medico/{id}', [ApiGetMedicoDetalles::class, 'getDatosMedico']);
    Route::get('/test', [TestController::class, 'testPost']);

    Route::get('file/{path}', [ImageController::class, 'getFile'])->where('path', '.*');
    Route::post('/upload', [DocumentController::class, 'upload']);

    Route::post(
        '/integraciones/rodi/documentos',
        [RodiCandidateDocumentController::class, 'store']
    );

    Route::get(
        '/integraciones/portal/clientes/documentos/{documentId}',
        [RodiCandidateDocumentController::class, 'showForClient']
    );

    Route::get(
        '/integraciones/portal/clientes/candidatos/{candidateId}/documentos/zip',
        [RodiCandidateDocumentController::class, 'downloadZipForClient']
    );
    /// */  rutas    para  candidatos  socioeconomicos  y doping
    Route::post('/candidatos', [ApiCandidatoSinEseController::class, 'store']);
    Route::post('/existe-cliente', [ApiClientesController::class, 'VerificarCliente']);
    Route::get('candidato-sync/{id_cliente_talent}', [ApiGetCandidatosByCliente::class, 'getByClienteTalent']);
    Route::post('/candidatoconprevio', [ApiCandidatoConProyectoPrevioController::class, 'store']);
    Route::get('doping/{id}', [ApiGetDopingDetalles::class, 'getDatosDoping']);
    Route::get('doping-detalles/{id}', [ApiGetDopingDetalles::class, 'getDopingDetalles']);

    // ruta  para  cargar
    Route::get('area/{nombre}', [ApiGetArea::class, 'getArea']);

    // EndPoints bgv  reportes
    Route::get('/report/{id_candidato}', [ReportController::class, 'getReport']);

    // Emdpoints Empleados
    Route::get('empleados', [ApiEmpleadoController::class, 'index']);
    Route::post('empleados/{id}/foto', [ApiEmpleadoController::class, 'updateProfilePicture']);
    Route::get('/empleados/{id}/foto', [ApiEmpleadoController::class, 'getProfilePicture'])
        ->withoutMiddleware('throttle:api');

    Route::get('/documentos/{carpeta}/{archivo}', [ApiEmpleadoController::class, 'verDocumento']);

    Route::get(
        '/empleados/compartidos/resumen',
        [EmpleadoCompartidoController::class, 'summary']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.compartidos_admin.ver',
    ]);
    Route::get(
        '/empleados/{empleado}/compartidos',
        [EmpleadoCompartidoController::class, 'index']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.compartidos_admin.ver',
    ]);
    Route::get(
        '/empleados/aprobaciones',
        [SolicitudRenovacionArchivoController::class, 'index']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.aprobaciones.ver',
    ]);
    Route::get(
        '/empleados/aprobaciones/{solicitud}/archivo-propuesto',
        [SolicitudRenovacionArchivoController::class, 'proposedFile']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.aprobaciones.ver',
    ]);
    Route::post(
        '/empleados/aprobaciones/{solicitud}/rechazar',
        [SolicitudRenovacionArchivoController::class, 'reject']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.aprobaciones.rechazar',
    ]);
    Route::post(
        '/empleados/aprobaciones/{solicitud}/aprobar',
        [SolicitudRenovacionArchivoController::class, 'approve']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.aprobaciones.aprobar',
    ]);
    Route::get(
        '/empleados/archivos/documentos/{id}',
        [EmpleadoArchivoController::class, 'document']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.documentos.ver',
    ]);

    Route::get(
        '/empleados/archivos/cursos/{id}',
        [EmpleadoArchivoController::class, 'course']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.cursos.ver',
    ]);

    Route::get(
        '/empleados/archivos/examenes/{id}',
        [EmpleadoArchivoController::class, 'exam']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.bgv_examenes.ver',
    ]);
    Route::get(
        '/exempleados/documentos-salida/{id}/archivo',
        [EmpleadoArchivoController::class, 'formerDocument']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:exempleados.expediente.documentos_salida.ver',
    ]);
    // Expediente histórico de exempleados.
    // Documentos, cursos y exámenes almacenados en TalentSafe.

    Route::get(
        '/exempleados/archivos/documentos/{id}',
        [EmpleadoArchivoController::class, 'formerExpedientDocument']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:exempleados.expediente.documentos.ver',
    ]);

    Route::get(
        '/exempleados/archivos/cursos/{id}',
        [EmpleadoArchivoController::class, 'formerCourse']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:exempleados.expediente.documentos.ver',
    ]);

    Route::get(
        '/exempleados/archivos/examenes/{id}',
        [EmpleadoArchivoController::class, 'formerExam']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:exempleados.expediente.documentos.ver',
    ]);

    // ----- opciones  documentos, examenes y cursos ----- //

    Route::middleware([
        'auth:sanctum',
        'admin.session',
    ])->group(function () {
        Route::get(
            '/document-options',
            [DocumentOptionController::class, 'index']
        )->middleware(
            'admin.permission:empleados.expediente.documentos.ver,empleados.expediente.documentos.subir,empleados.expediente.documentos.editar,empleados.cursos.ver,empleados.cursos.agregar_interno,empleados.cursos.editar,empleados.expediente.bgv_examenes.ver,empleados.expediente.bgv_examenes.subir,empleados.expediente.bgv_examenes.editar'
        );

        Route::post(
            '/document-options/save',
            [DocumentOptionController::class, 'guardarOpcion']
        )->middleware(
            'admin.permission:empleados.expediente.documentos.editar,empleados.cursos.editar,empleados.expediente.bgv_examenes.editar'
        );

        Route::delete(
            '/document-options/delete',
            [DocumentOptionController::class, 'eliminarOpcion']
        )->middleware(
            'admin.permission:empleados.expediente.documentos.editar,empleados.cursos.editar,empleados.expediente.bgv_examenes.editar'
        );
    });
    Route::get(
        '/empleados/compartidos/{type}/{id}/archivo',
        [EmpleadoCompartidoController::class, 'file']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.compartidos_admin.descargar',
    ]);
    // ----- opciones documentos, examenes y cursos ----- //

    // ----- opciones  documentos, examenes y cursos ---- //

    Route::get('/download-template', [CsvController::class, 'downloadTemplate']);                // plantilla para  carga   desde 0
    Route::get('/download-template-medical', [CsvController::class, 'downloadTemplateMedical'])->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.medica.exportar_plantilla',
    ]); // plantilla  para   carga  y actualizacion de medical info
    Route::post('/upload-medical-info', [CsvController::class, 'uploadMedicalInfo'])->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.medica.carga_masiva',
    ]);            // cargar plantilla medical info
    Route::get('/download-template-general', [CsvController::class, 'downloadTemplateGeneral']); // plantilla  para   carga  y actualizacion de general info
    Route::post('/upload-general-info', [CsvController::class, 'importGeneralInfo']);            // cargar plantilla general info  uploadLaboralesInfo

    Route::get('/download-template-laborales', [CsvController::class, 'downloadTemplateLaboral'])->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.laborales.descargar_plantilla',
    ]); // cargar plantilla laborales
    Route::post('/upload-laborales-info', [CsvController::class, 'uploadLaboralesInfo'])->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.laborales.carga_masiva',
    ]);

    // Ruta para la importación de empleados desde un archivo CSV o Excel
    Route::post('/empleados/importar', [CsvController::class, 'import']);
    // ruta para eliminar EMpleados
    Route::delete('/delempleados/{id}', [EmpleadoController::class, 'deleteEmpleado']);

    /**************** Ruta para los laborales del empleado ****************/

    Route::get(
        '/empleado/{id_empleado}/laborales',
        [LaboralesController::class, 'obtenerDatosLaborales']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.laborales.ver',
    ]);

    Route::post(
        '/empleados/laborales',
        [LaboralesController::class, 'guardarDatosLaborales']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.laborales.crear',
    ]);

    Route::put(
        '/empleados/laborales/{id_empleado}',
        [LaboralesController::class, 'actualizarDatosLaborales']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.laborales.editar',
    ]);

    // Periodos de nómina

    Route::post(
        '/periodos-nomina-get',
        [PeriodoNominaController::class, 'index']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:comunicacion.nomina.periodos.ver',
    ]);

    Route::post(
        '/periodos-nomina-con-datos',
        [PeriodoNominaController::class, 'periodosConPrenomina']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:comunicacion.nomina.historial.ver',
    ]);

    Route::post(
        '/periodos-nomina',
        [PeriodoNominaController::class, 'store']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.laborales.prenomina_editar,comunicacion.nomina.periodos.crear',
    ]);

    Route::put(
        '/periodos-nomina/{id}',
        [PeriodoNominaController::class, 'update']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.laborales.prenomina_editar,comunicacion.nomina.periodos.editar',
    ]);

    Route::get(
        '/periodos-nomina-pre-nomina-registro',
        [PeriodoNominaController::class, 'obtenerPeriodosPendientes']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.laborales.prenomina_ver,comunicacion.nomina.prenomina.ver',
    ]);

    // Prenómina de empleados

    Route::post(
        '/empleados/registro_prenomina',
        [LaboralesController::class, 'guardarPrenomina']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.laborales.prenomina_editar',
    ]);

    Route::get(
        '/empleados/obtener_prenomina_masiva_ultima',
        [LaboralesController::class, 'empleadosMasivoPrenomina']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.laborales.prenomina_ver,comunicacion.nomina.prenomina.ver',
    ]);

    Route::get(
        '/empleados/periodicidades-disponibles',
        [LaboralesController::class, 'obtenerPeriodicidadesDisponibles']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:comunicacion.nomina.prenomina.ver',
    ]);

    Route::post(
        '/empleados/registro_prenomina_masiva',
        [LaboralesController::class, 'guardarPrenominaMasiva']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.laborales.prenomina_editar,comunicacion.nomina.prenomina.modificar_celdas',
    ]);

    // Incidencias de prenómina

    Route::post(
        '/incidencias/preview',
        [IncidenciasController::class, 'preview']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:comunicacion.nomina.prenomina.ver',
    ]);

    /**************** Fin para los laborales del empleado ****************/

    //***************  Inicio para  los  catalogos del SAT ********************/

    Route::prefix('sat')->group(function () {
        Route::get('/catalogos', [SatCatalogosController::class, 'all']); // todos en una sola llamada
        Route::get('/contratos', [SatCatalogosController::class, 'contratos']);
        Route::get('/regimenes', [SatCatalogosController::class, 'regimenes']);
        Route::get('/jornadas', [SatCatalogosController::class, 'jornadas']);
        Route::get('/periodicidades', [SatCatalogosController::class, 'periodicidades']);

        Route::get('percepciones', [SatCatalogosController::class, 'percepciones']);
        Route::get('deducciones', [SatCatalogosController::class, 'deducciones']);
        Route::get('incapacidades', [SatCatalogosController::class, 'incapacidades']);
    });

    //***************  Fin para  los  catalogos del SAT ************************/

    //***************  Inicio para  los  catalogos del Puestos y Departamentos ************************/

    Route::get('catalogos/departamentos', [CatalogosController::class, 'departamentos']);
    Route::get('catalogos/puestos', [CatalogosController::class, 'puestos']);
    Route::post('catalogos/departamentos', [CatalogosController::class, 'crearDepartamento']); // opcional
    Route::post('catalogos/puestos', [CatalogosController::class, 'crearPuesto']);
    //***************  Fin para  los  catalogos del Puestos y Departamentos ************************/

    //***************  Rutas de Mensajería interna ************************/

    Route::middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:module.comunicacion.ver',
    ])->group(function () {
        Route::get(
            '/plantillas',
            [PlantillaController::class, 'listar']
        )->middleware(
            'admin.permission:comunicacion.mensajeria.crear_plantilla,comunicacion.mensajeria.actualizar_plantilla'
        );

        Route::post(
            '/plantillas/vista-previa',
            [PlantillaController::class, 'vistaPrevia']
        )->middleware(
            'admin.permission:comunicacion.mensajeria.crear_plantilla,comunicacion.mensajeria.actualizar_plantilla'
        );

        Route::get(
            '/mensajeria/empleados',
            [MensajeriaController::class, 'obtenerEmpleados']
        )->middleware(
            'admin.permission:comunicacion.mensajeria.ver'
        );

        Route::post(
            '/mensajeria/enviar-correos',
            [MensajeriaController::class, 'enviarCorreos']
        )->middleware(
            'admin.permission:comunicacion.mensajeria.enviar_masivo'
        );

        Route::get(
            '/mensajeria/plantillas',
            [PlantillaController::class, 'index']
        )->middleware(
            'admin.permission:comunicacion.mensajeria.ver'
        );

        /*
         * El middleware permite entrar con crear o actualizar.
         * PlantillaController debe validar el permiso exacto según exista
         * o no el campo id. Lo implementaremos en el siguiente paso.
         */
        Route::post(
            '/mensajeria/plantillas',
            [PlantillaController::class, 'store']
        )->middleware(
            'admin.permission:comunicacion.mensajeria.crear_plantilla,comunicacion.mensajeria.actualizar_plantilla'
        );

        Route::get(
            '/mensajeria/configuracion/columnas',
            [ConfiguracionColumnasController::class, 'obtenerMensajeria']
        )->middleware(
            'admin.permission:comunicacion.mensajeria.ver'
        );

        Route::post(
            '/mensajeria/configuracion/columnas',
            [ConfiguracionColumnasController::class, 'guardarMensajeria']
        )->middleware(
            'admin.permission:comunicacion.mensajeria.configurar_columnas'
        );
    });

    /*
     * Se mantienen temporalmente fuera del grupo hasta revisar cómo se
     * consumen como recursos:
     */
    Route::get(
        '/descargar-adjunto/{id}',
        [PlantillaController::class, 'descargarAdjunto']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:comunicacion.mensajeria.ver',
    ]);

    Route::get(
        'plantillas/{plantilla}/logo',
        [PlantillaController::class, 'mostrarLogo']
    );

    //***************  Fin de Mensajería interna ************************/

    //***************  Ruta para  los  Configuracion Columnas  del empleado ****************/

    Route::get('/configuracion/columnas', [ConfiguracionColumnasController::class, 'obtener']);
    Route::post('/configuracion/columnas', [ConfiguracionColumnasController::class, 'guardar']);

    //***************  Ruta para  los  Configuracion Columnas del empleado ******************/

    //*************** Ruta para Calendario ************************/

    Route::middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:module.comunicacion.ver',
        'admin.permission:comunicacion.calendario',
    ])->group(function () {
        Route::get(
            '/colaboradores-por-sucursal',
            [CalendarioController::class, 'colaboradoresPorSucursal']
        )->middleware(
            'admin.permission:comunicacion.calendario.ver_meses,comunicacion.calendario.registrar_evento,comunicacion.calendario.guardar_eventos'
        );

        Route::post(
            '/setEventos',
            [CalendarioController::class, 'setEventos']
        )->middleware(
            'admin.permission:comunicacion.calendario.guardar_eventos'
        );

        Route::put(
            '/eventos/{id}',
            [CalendarioController::class, 'actualizarEvento']
        )->middleware(
            'admin.permission:comunicacion.calendario.guardar_eventos'
        );

        Route::delete(
            '/eventos/{id}',
            [CalendarioController::class, 'eliminarEvento']
        )->middleware(
            'admin.permission:comunicacion.calendario.eliminar_evento'
        );

        Route::get(
            '/eventos/tipos',
            [CalendarioController::class, 'getTiposEvento']
        )->middleware(
            'admin.permission:comunicacion.calendario.ver_meses,comunicacion.calendario.registrar_evento,comunicacion.calendario.guardar_eventos'
        );

        Route::get(
            '/eventos',
            [CalendarioController::class, 'getEventosPorClientes']
        )->middleware(
            'admin.permission:comunicacion.calendario.ver_meses,comunicacion.calendario.ver_dia'
        );

        Route::get(
            '/eventos/ultimo-mes',
            [CalendarioController::class, 'getUltimoMesConEventos']
        )->middleware(
            'admin.permission:comunicacion.calendario.ver_meses'
        );

        Route::get(
            '/archivos/calendario/{id}/stream',
            [CalendarioController::class, 'streamArchivoCalendario']
        )->middleware(
            'admin.permission:comunicacion.calendario.descargar_evento'
        );

        Route::get(
            '/archivos/{id}/download',
            [CalendarioController::class, 'downloadArchivoCalendario']
        )->middleware(
            'admin.permission:comunicacion.calendario.descargar_evento'
        );
    });

    //*************** FIN Calendario ****************/

    //***************  Inicio Politicas Asitencia  ****************/
    Route::prefix('politicas-asistencia')
        ->middleware([
            'auth:sanctum',
            'admin.session',
            'admin.permission:module.comunicacion.ver',
        ])
        ->group(function () {
            Route::get(
                '/',
                [PoliticasAsistenciaController::class, 'index']
            )->middleware(
                'admin.permission:comunicacion.politicas_asistencia.ver'
            );

            // Catálogo común: Interna puede consultar y crear, no alterar horarios en uso.
            Route::get(
                '/horarios',
                [\App\Http\Controllers\Comunicacion\HorariosCompartidosController::class, 'index']
            )->middleware(
                'admin.permission:comunicacion.politicas_asistencia.ver'
            );
            Route::get('/horarios/{id}/impacto',
                [\App\Http\Controllers\Comunicacion\HorariosCompartidosController::class, 'impacto'])
                ->whereNumber('id')->middleware('admin.permission:comunicacion.politicas_asistencia.ver');
            Route::get('/compartidas/catalogo', [ChecadorChecadaPlantillaController::class, 'indexCompartidas'])
                ->middleware('admin.permission:comunicacion.politicas_asistencia.ver');
            Route::post('/compartidas/catalogo', [ChecadorChecadaPlantillaController::class, 'guardarCompartida'])
                ->middleware(['admin.permission:comunicacion.politicas_asistencia.ver', 'admin.permission:comunicacion.politicas_asistencia.crear']);
            Route::put('/compartidas/catalogo/{id}', [ChecadorChecadaPlantillaController::class, 'guardarCompartida'])
                ->whereNumber('id')->middleware([
                    'admin.permission:comunicacion.politicas_asistencia.ver',
                    'admin.permission:comunicacion.politicas_asistencia.editar',
                ]);
            Route::get('/compartidas/catalogo/{id}/candidatos', [ChecadorAsignacionController::class, 'candidatosCompartidos'])
                ->whereNumber('id')->middleware(['admin.permission:comunicacion.politicas_asistencia.ver','admin.permission:comunicacion.politicas_asistencia.editar']);
            Route::post('/compartidas/catalogo/{id}/asignaciones', [ChecadorAsignacionController::class, 'asignarCompartida'])
                ->whereNumber('id')->middleware(['admin.permission:comunicacion.politicas_asistencia.ver','admin.permission:comunicacion.politicas_asistencia.editar']);
            Route::post('/compartidas/catalogo/{id}/confirmacion-historica', [\App\Http\Controllers\Comunicacion\ConfirmacionHorarioCompartidoController::class, 'store'])
                ->whereNumber('id')->middleware(['admin.permission:comunicacion.politicas_asistencia.ver','admin.permission:comunicacion.politicas_asistencia.editar']);
            Route::get('/compartidas/catalogo/{id}/reglas', [\App\Http\Controllers\Comunicacion\ReglasCompartidasController::class, 'show'])
                ->whereNumber('id')->middleware('admin.permission:comunicacion.politicas_asistencia.ver');
            Route::put('/compartidas/catalogo/{id}/reglas', [\App\Http\Controllers\Comunicacion\ReglasCompartidasController::class, 'update'])
                ->whereNumber('id')->middleware(['admin.permission:comunicacion.politicas_asistencia.ver','admin.permission:comunicacion.politicas_asistencia.editar']);
            Route::put('/horarios/{id}',
                [\App\Http\Controllers\Comunicacion\HorariosCompartidosController::class, 'update'])
                ->whereNumber('id')->middleware([
                    'admin.permission:comunicacion.politicas_asistencia.ver',
                    'admin.permission:comunicacion.politicas_asistencia.editar',
                ]);
            Route::post(
                '/horarios',
                [\App\Http\Controllers\Comunicacion\HorariosCompartidosController::class, 'store']
            )->middleware([
                'admin.permission:comunicacion.politicas_asistencia.ver',
                'admin.permission:comunicacion.politicas_asistencia.crear',
            ]);

            Route::post('/horarios/{id}/versiones', [\App\Http\Controllers\Comunicacion\HorariosCompartidosController::class, 'versionar'])
                ->whereNumber('id')->middleware(['admin.permission:comunicacion.politicas_asistencia.ver','admin.permission:comunicacion.politicas_asistencia.crear','admin.permission:comunicacion.politicas_asistencia.editar']);
            Route::get('/asignaciones-horarios/historial', [\App\Http\Controllers\Comunicacion\AsignacionHorarioInternaController::class, 'historial'])
                ->middleware('admin.permission:comunicacion.politicas_asistencia.ver');

            Route::get('/asignaciones-horarios', [\App\Http\Controllers\Comunicacion\AsignacionHorarioInternaController::class, 'index'])
                ->middleware('admin.permission:comunicacion.politicas_asistencia.ver');
            Route::post('/asignaciones-horarios', [\App\Http\Controllers\Comunicacion\AsignacionHorarioInternaController::class, 'store'])
                ->middleware(['admin.permission:comunicacion.politicas_asistencia.ver','admin.permission:comunicacion.politicas_asistencia.editar']);

            Route::get(
                '/{id}',
                [PoliticasAsistenciaController::class, 'show']
            )->middleware(
                'admin.permission:comunicacion.politicas_asistencia.ver'
            );

            Route::post(
                '/',
                [PoliticasAsistenciaController::class, 'store']
            )->middleware(
                'admin.permission:comunicacion.politicas_asistencia.crear'
            );

            Route::put(
                '/{id}',
                [PoliticasAsistenciaController::class, 'update']
            )->middleware(
                'admin.permission:comunicacion.politicas_asistencia.editar'
            );

            Route::delete(
                '/{id}',
                [PoliticasAsistenciaController::class, 'destroy']
            )->middleware(
                'admin.permission:comunicacion.politicas_asistencia.eliminar'
            );

            Route::get('/{id}/horarios', [PoliticasAsistenciaController::class, 'horarios'])
                ->whereNumber('id')->middleware('admin.permission:comunicacion.politicas_asistencia.ver');
            Route::post('/{id}/horarios', [PoliticasAsistenciaController::class, 'programarHorario'])
                ->whereNumber('id')->middleware([
                    'admin.permission:comunicacion.politicas_asistencia.ver',
                    'admin.permission:comunicacion.politicas_asistencia.editar',
                ]);

            Route::get(
                '/{id}/festivos',
                [PoliticasAsistenciaController::class, 'listHolidays']
            )->middleware(
                'admin.permission:comunicacion.politicas_asistencia.ver'
            );

            Route::match(
                ['PUT', 'POST'],
                '/{id}/festivos',
                [PoliticasAsistenciaController::class, 'saveHolidays']
            )->middleware(
                'admin.permission:comunicacion.politicas_asistencia.editar'
            );

            Route::delete(
                '/{id}/festivos/{festivoId}',
                [PoliticasAsistenciaController::class, 'destroyHoliday']
            )->middleware(
                'admin.permission:comunicacion.politicas_asistencia.eliminar'
            );
        });

    //***************  Fin Politicas Asitencia  ****************/

    //  obtener  el status  de general  de los empleados
    Route::get('/empleados/status', [EmpleadoController::class, 'getEmpleadosStatus']);
    /* obtiene   los empleados  dl portal y calcula  si tiene algo vencido*/
    Route::get(
        '/empleados/documentos',
        [EmpleadoController::class, 'getEmpleadosConDocumentos']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.generales.ver',
    ]); /* obtiene   los empleados  dl portal y calcula  si tiene algo vencido*/
    Route::get('/empleados/check-email', [EmpleadoController::class, 'checkEmail']);

    //Ruta  para    eliminar campo extra  de los  empleados
    Route::delete('/empleados/campo-extra/{id}', [EmpleadoController::class, 'eliminarCampoExtra']);
    //Ruta  para  registrar  un empleado   desde el formulario
    Route::post('/empleados/register', [EmpleadoController::class, 'store']);
    //Ruta  para  Actualizar   un empleado   desde el formulario
    Route::put('/empleados/update', [EmpleadoController::class, 'update']);

    // El controlador valida el permiso medico segun el estado del empleado.
    Route::get('/medical-info/{id_empleado}', [MedicalInfoController::class, 'show'])->middleware([
        'auth:sanctum',
        'admin.session',
    ]);
    Route::put('/medical-info/{id_empleado}', [MedicalInfoController::class, 'upsert'])->middleware([
        'auth:sanctum',
        'admin.session',
    ]);

    Route::post(
        '/documents',
        [DocumentOptionController::class, 'store']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.documentos.subir',
    ]);
    Route::post(
        '/exams',
        [DocumentOptionController::class, 'storeExams']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.bgv_examenes.subir',
    ]);
    Route::get(
        '/documents/{id}',
        [DocumentOptionController::class, 'getDocumentsByEmployeeId']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.documentos.ver',
    ]);
    Route::get(
        '/exam/{id}',
        [DocumentOptionController::class, 'getExamsByEmployeeId']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.bgv_examenes.ver',
    ]); // Ruta para actualizar la expiración del documento, cursos y examanes
    Route::put(
        'documents/{id}',
        [DocumentOptionController::class, 'updateDocuments']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.documentos.editar,empleados.cursos.editar,empleados.expediente.bgv_examenes.editar',
    ]);
    Route::put('documents/{id}/expiry', [DocumentOptionController::class, 'updateExpiry'])->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.bgv_examenes.editar',
    ]);

    Route::get('/empleados/{id_empleado}/documentos', [EmpleadoController::class, 'getDocumentos']);
    //eliminar Documentos  del empleado
    Route::delete(
        '/documents',
        [DocumentOptionController::class, 'deleteDocument']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.documentos.eliminar,empleados.cursos.eliminar,empleados.expediente.bgv_examenes.eliminar',
    ]);

    //  traer  los  paquetes    antidoping
    Route::get('/antidoping-packages', [ApiEmpleadoController::class, 'getAntidopinPaquetes']);
    // Traer los proyectos  disponibles  o los del cliente
    Route::get('/proyectos-historial', [ProyectosHistorialController::class, 'getproyectosPorCliente']);

    Route::post('/registrar-candidato', [EviarEmpleadoRodi::class, 'registrarCandidato'])->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.bgv_examenes.solicitar_externa',
    ]);

    // para  guardar cursos
    Route::post(
        '/cursos/registrar',
        [CursosController::class, 'store']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.cursos.agregar_interno,empleados.cursos.agregar_externo',
    ]);

    Route::get(
        '/cursos/empleado',
        [CursosController::class, 'obtenerCursosPorEmpleado']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.cursos.ver',
    ]);

    Route::get('/clientes/{clienteId}/cursos', [CursosController::class, 'getCursosPorCliente']);
    Route::get('/clientes/{id}/exportar-cursos', [CursosController::class, 'exportCursosPorCliente']);

    // validar  si hay cursos   vencidos
    Route::get('/empleados/cursos', [CursosController::class, 'getEmpleadosConCursos']);

    /* Rutas de evaluaciones */
    Route::get(
        '/evaluaciones',
        [EvaluacionController::class, 'getEvaluations']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.evaluaciones.ver',
    ]);

    Route::post(
        '/evaluaciones',
        [EvaluacionController::class, 'store']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.evaluaciones.subir_interna',
    ]);

    Route::get(
        '/evaluaciones/{evaluacion}/archivo',
        [EvaluacionController::class, 'download']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.evaluaciones.descargar_resultados',
    ]);

    Route::put(
        '/evaluaciones/{evaluacion}',
        [EvaluacionController::class, 'update']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.evaluaciones.editar',
    ]);

    Route::delete(
        '/evaluaciones/{evaluacion}',
        [EvaluacionController::class, 'destroy']
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.evaluaciones.eliminar',
    ]);

    /*Descomprimir  archivos  */
    Route::post('/unzip', [DocumentController::class, 'unzipFile']);
    Route::post('/delete', [DocumentController::class, 'deleteFile']);
    Route::post('/download-zip', [DocumentController::class, 'downloadZip']);
    Route::post('/upload-zip', [DocumentController::class, 'uploadZip']);

    /** Former Employe   endpoints */
    // enviar   empleado  a exempleados
    /** Former Employee endpoints */

    // Enviar empleado a Exempleados o agregar una conclusión.
    Route::post(
        '/comentarios-former-empleado',
        [
            FormerEmpleadoController::class,
            'storeComentarioFormer',
        ]
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:empleados.expediente.generales.enviar_exempleados,exempleados.conclusiones.agregar',
    ]);

    // Actualizar fecha de salida desde Exempleados.
    Route::post(
        '/update-fecha-salida',
        [
            FormerEmpleadoController::class,
            'updateFechaSalida',
        ]
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:exempleados.expediente.generales.actualizar',
    ]);

    // Consultar documentos, cursos y exámenes históricos.
    Route::get(
        '/empleados/{id_empleado}/documentos-y-cursos',
        [
            FormerEmpleadoController::class,
            'getDocumentosYCursos',
        ]
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:exempleados.expediente.documentos.ver',
    ]);

    // Crear documento de salida.
    Route::post(
        '/documentos/former',
        [
            FormerEmpleadoController::class,
            'storeDocumentos',
        ]
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:exempleados.expediente.documentos_salida.crear',
    ]);
    // Listar plantillas del checklist de salida.
    Route::get(
        '/exempleados/checklists/plantillas',
        [
            EmpleadoMatrizRequisitoController::class,
            'index',
        ]
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:exempleados.checklist_salida.plantillas.ver',
    ]);

    // Crear plantilla del checklist de salida.
    Route::post(
        '/exempleados/checklists/plantillas',
        [
            EmpleadoMatrizRequisitoController::class,
            'store',
        ]
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:exempleados.checklist_salida.plantillas.crear',
    ]);
    // Actualizar plantilla del checklist de salida.
    Route::put(
        '/exempleados/checklists/plantillas/{id}',
        [
            EmpleadoMatrizRequisitoController::class,
            'update',
        ]
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:exempleados.checklist_salida.plantillas.actualizar',
    ]);

    // Activar o desactivar plantilla.
    Route::patch(
        '/exempleados/checklists/plantillas/{id}/estado',
        [
            EmpleadoMatrizRequisitoController::class,
            'updateStatus',
        ]
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:exempleados.checklist_salida.plantillas.actualizar',
    ]);

    // Eliminar lógicamente una plantilla.
    Route::delete(
        '/exempleados/checklists/plantillas/{id}',
        [
            EmpleadoMatrizRequisitoController::class,
            'destroy',
        ]
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:exempleados.checklist_salida.plantillas.eliminar',
    ]);
    // Asignar una plantilla de checklist a un exempleado.
    Route::post(
        '/exempleados/{employeeId}/checklists/asignar',
        [
            EmpleadoMatrizRequisitoController::class,
            'assign',
        ]
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:exempleados.checklist_salida.asignar',
    ]);
    // Marcar un requisito del checklist como pendiente o completado.
    Route::patch(
        '/exempleados/checklists/documentos/{documentId}/estado',
        [
            EmpleadoMatrizRequisitoController::class,
            'updateDocumentCheck',
        ]
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:exempleados.checklist_salida.completar',
    ]);

    // Consultar conclusiones.
    Route::get(
        '/conclusions/{id_empleado}',
        [
            FormerEmpleadoController::class,
            'getConclusionsByEmployeeId',
        ]
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:exempleados.conclusiones.ver',
    ]);

    // Eliminar conclusión.
    Route::delete(
        '/comentarios-former-empleado/{id}',
        [
            FormerEmpleadoController::class,
            'deleteComentario',
        ]
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:exempleados.conclusiones.eliminar',
    ]);

    // Marcar o desmarcar como no recomendable.
    Route::put(
        '/exempleados/{idEmpleado}/no-recomendable',
        [
            FormerEmpleadoController::class,
            'updateNoRecomendable',
        ]
    )->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:exempleados.recomendacion.actualizar',
    ]);

    // ruta  para   enviar     de pre employment  a employment
    Route::post('candidato-send/{id_candidato}', [ApiGetCandidatosByCliente::class, 'sendCandidateToEmployee']);

    // ruta  para  guardar  y consultar  notificaciones Whats  y correo
    Route::post('/notificaciones/guardar', [NotificacionController::class, 'guardar']);
    Route::post('/notificaciones/guardarex', [NotificacionController::class, 'guardarExempleados']);
    Route::post('/notificaciones/guardarec', [NotificacionController::class, 'guardarRecordatorios']);

    Route::get('/notificaciones/consultar/{id_portal}/{id_cliente}/{status}', [NotificacionController::class, 'consultar']);

    Route::get('/notificaciones/consultarrecordatorios/{id_portal}/{id_cliente}/{status}', [NotificacionController::class, 'consultarRecordatorio']);

    Route::get('/notificaciones/consultarex/{id_portal}/{id_cliente}/{status}', [NotificacionController::class, 'consultarExempleo']);

    //*************** Inicio Checador ****************/

    Route::prefix('checador')
        ->middleware([
            'auth:sanctum',
            'admin.session',
            'admin.permission:module.comunicacion.ver',
        ])
        ->group(function () {
            Route::get(
                'mappings',
                [ChecadorController::class, 'indexMappings']
            )->middleware(
                'admin.permission:comunicacion.checador.configurar_mapeos'
            );

            Route::post(
                'mappings',
                [ChecadorController::class, 'storeMapping']
            )->middleware(
                'admin.permission:comunicacion.checador.configurar_mapeos'
            );

            Route::post(
                'import',
                [ChecadorController::class, 'import']
            )->middleware(
                'admin.permission:comunicacion.checador.importar'
            );

            Route::post(
                'import/analizar',
                [ChecadorController::class, 'analizarImportacion']
            )->middleware(
                'admin.permission:comunicacion.checador.importar'
            );

            Route::get(
                'asistencia/centro',
                [\App\Http\Controllers\Comunicacion\CentroAsistenciaInternaController::class, 'index']
            )->middleware(
                'admin.permission:comunicacion.checador.ver'
            );

            Route::get(
                'ultimo-dia',
                [ChecadasController::class, 'ultimoDiaChecadas']
            )->middleware(
                'admin.permission:comunicacion.checador.ver'
            );

            Route::get(
                'checadas',
                [ChecadasController::class, 'listChecadas']
            )->middleware(
                'admin.permission:comunicacion.checador.ver'
            );

            Route::get(
                'checadas/rango',
                [ChecadasController::class, 'checadasPorRango']
            )->middleware(
                'admin.permission:comunicacion.checador.ver'
            );

            Route::get(
                'checadas/dia',
                [ChecadasController::class, 'checadasPorDia']
            )->middleware(
                'admin.permission:comunicacion.checador.ver'
            );
        });

    //*************** Fin Checador ****************/

    //***************  Inicio Recordatorios ****************/
    Route::middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:module.comunicacion.ver',
    ])->group(function () {
        Route::prefix('comunicacion')->group(function () {
            Route::get(
                'recordatorios',
                [RecordatorioController::class, 'index']
            )->middleware(
                'admin.permission:comunicacion.recordatorios.ver'
            );

            Route::delete(
                'recordatorios/{id}',
                [RecordatorioController::class, 'destroy']
            )->middleware(
                'admin.permission:comunicacion.recordatorios.eliminar'
            );

            Route::get(
                'recordatorios/{id}/evidencias',
                [RecordatorioController::class, 'evidenciasIndex']
            )->middleware(
                'admin.permission:comunicacion.recordatorios.ver'
            );

            Route::post(
                'recordatorios/{id}/evidencias',
                [RecordatorioController::class, 'evidenciasStore']
            )->middleware(
                'admin.permission:comunicacion.recordatorios.editar'
            );

            Route::delete(
                'recordatorios/evidencias/{docId}',
                [RecordatorioController::class, 'evidenciasDestroy']
            )->middleware(
                'admin.permission:comunicacion.recordatorios.eliminar'
            );

            Route::patch(
                'recordatorios/{id}/estado',
                [RecordatorioController::class, 'toggle']
            )->middleware(
                'admin.permission:comunicacion.recordatorios.editar'
            );

            Route::get(
                'recordatorios/evidencias/{docId}/ver',
                [RecordatorioController::class, 'evidenciasShow']
            )->middleware(
                'admin.permission:comunicacion.recordatorios.ver'
            );

            Route::get(
                'recordatorios/evidencias/{docId}/descargar',
                [RecordatorioController::class, 'evidenciasDownload']
            )->middleware(
                'admin.permission:comunicacion.recordatorios.ver'
            );
        });

        // Se conserva el nombre existente por compatibilidad con el frontend.
        Route::prefix('_recordadorios')->group(function () {
            Route::post(
                '{idPortal}/{idCliente}',
                [RecordatorioController::class, 'storeForPortalCliente']
            )->middleware(
                'admin.permission:comunicacion.recordatorios.crear'
            );

            Route::put(
                '{idPortal}/{idCliente}/{id}',
                [RecordatorioController::class, 'updateForPortalCliente']
            )->middleware(
                'admin.permission:comunicacion.recordatorios.editar'
            );
        });
    });

    //***************  Fin Recordatorios ****************/

    //***************  Fin Permision ****************/

    Route::get('/auth/permissions/effective', [PermissionController::class, 'effective']);

    //***************  Fin Permision ****************/

    Route::post('/send-notification', [WhatsAppController::class, 'sendMessage_notificacion_talentsafe']);
    Route::post('/send-notification-ex', [WhatsAppController::class, 'sendMessage_notificacion_exempleados']);

    Route::post('/send-notification-recordatorio', [WhatsAppController::class, 'sendMessage_recordatorio_portal']);

    //***************  Inicio Informacion Interna ****************/

    Route::prefix('internos')
        ->middleware([
            'auth:sanctum',
            'admin.session',
        ])
        ->group(function () {
            // Información interna: directorios
            Route::get(
                'informacion',
                [ClienteInformacionInternaController::class, 'index']
            )->middleware(
                'admin.permission:empleados.expediente.informacion_interna.ver'
            );

            Route::post(
                'informacion',
                [ClienteInformacionInternaController::class, 'store']
            )->middleware(
                'admin.permission:empleados.expediente.informacion_interna.crear_directorio'
            );

            Route::put(
                'informacion/{informacion}',
                [ClienteInformacionInternaController::class, 'update']
            )->middleware(
                'admin.permission:empleados.expediente.informacion_interna.editar_directorio'
            );

            Route::delete(
                'informacion/{informacion}',
                [ClienteInformacionInternaController::class, 'destroy']
            )->middleware(
                'admin.permission:empleados.expediente.informacion_interna.eliminar_directorio'
            );

            // Información interna: documentos
            Route::post(
                'informacion/{informacion}/documentos',
                [DocumentoInternoController::class, 'store']
            )->middleware(
                'admin.permission:empleados.expediente.informacion_interna.subir_documento'
            );

            Route::get(
                'documentos/{documento}/download',
                [DocumentoInternoController::class, 'download']
            )->middleware(
                'admin.permission:empleados.expediente.informacion_interna.descargar_documento'
            );

            Route::put(
                'documentos/{documento}/comparticion',
                [DocumentoInternoController::class, 'updateSharing']
            )->middleware(
                'admin.permission:empleados.expediente.informacion_interna.compartir_documento'
            );

            Route::delete(
                'documentos/{documento}',
                [DocumentoInternoController::class, 'destroy']
            )->middleware(
                'admin.permission:empleados.expediente.informacion_interna.eliminar_documento'
            );
        });
    //***************  Fin Informacion Interna ****************/
    //**********************Ruta para  fotos de perfil **************************** */
    // routes/api.php
    Route::get(
        'employees/photo/{filename?}',
        [EmployeePhotoController::class, 'show']
    );
    //**********************Fin Ruta para  fotos de perfil **************************** */

});

//********************** Inicio Rutas MiPortal Empleados ****************************//

/*
|--------------------------------------------------------------------------
| AUTH
|--------------------------------------------------------------------------
*/

Route::prefix('empleado/auth')->group(function () {

    // Login público
    Route::post('/login', [AuthController::class,
        'login',
    ]);

    // Renovacion MiPortal (deshabilitada por defecto).
    Route::post('/refresh', [
        \App\Http\Controllers\Api\Empleado\EmpleadoRefreshController::class,
        'refresh',
    ]);

    // Logout
    Route::middleware('auth:empleado')->post('/logout', [AuthController::class,
        'logout',
    ]);

    // Cambio de contraseña
    Route::middleware('auth:empleado')->post('/change-password', [AuthController::class,
        'changePassword',
    ]);

});

/*
|--------------------------------------------------------------------------
| PORTAL EMPLEADO (requiere autenticación)
|--------------------------------------------------------------------------
*/
Route::middleware('auth:empleado')->get(
    '/empleado/profile',
    [ProfileController::class, 'profile']
);
Route::middleware('auth:empleado')->get(
    '/empleado/approvers',
    [EmpleadoApproversController::class, 'index']
);
Route::middleware('auth:empleado')->group(function () {
    Route::get('/empleado/tareas', [EmpleadoTareasController::class, 'index']);
    Route::post('/empleado/tareas/{id}/toggle', [EmpleadoTareasController::class, 'toggle']);
    Route::post('/empleado/tareas/{id}/comentarios', [EmpleadoTareasController::class, 'storeComentario']
    );
    Route::post('/empleado/tareas/{id}/evidencia', [
        EmpleadoTareasController::class,
        'uploadEvidencia',
    ]);

    Route::post('/empleado/tareas/{id}/validar-ubicacion-evidencia', [
        EmpleadoTareasController::class,
        'validarUbicacion',
    ]);
    Route::get('/empleado/tareas/{id}/evidencia/{evidenciaId}/ver', [
        EmpleadoTareasController::class,
        'verEvidencia',
    ]);
    Route::delete('/empleado/tareas/{id}/evidencia/{evidenciaId}', [
        EmpleadoTareasController::class,
        'deleteEvidencia',
    ]);

});
Route::middleware('auth:empleado')->post('/empleado/incidencias', [EmpleadoIncidenciasController::class, 'store']);
Route::middleware('auth:empleado')->get('empleado/incidencias', [EmpleadoIncidenciasController::class, 'index']);
Route::middleware('auth:empleado')->get('/empleado/incidencias/contexto', [EmpleadoIncidenciasController::class, 'contexto']);
Route::middleware('auth:empleado')->get(
    '/empleado/incidencias/{id}/evidencia',
    [EmpleadoIncidenciasController::class, 'evidencia']
);
Route::middleware('auth:empleado')->post(
    '/empleado/incidencias/{id}/evidencia',
    [EmpleadoIncidenciasController::class, 'actualizarEvidencia']
);
Route::middleware('auth:empleado')->get('/empleado/aprobaciones/pendientes', [EmpleadoAprobacionesController::class, 'pendientes']);
Route::middleware('auth:empleado')->post('/empleado/aprobaciones/{id}/aprobar', [EmpleadoAprobacionesController::class, 'aprobar']);
Route::middleware('auth:empleado')->post('/empleado/aprobaciones/{id}/rechazar', [EmpleadoAprobacionesController::class, 'rechazar']);
Route::middleware('auth:empleado')->get('/empleado/aprobaciones/historial', [EmpleadoAprobacionesController::class, 'historial']);
Route::middleware('auth:empleado')->get('/empleado/aprobaciones/resumen', [EmpleadoAprobacionesController::class, 'resumen']);
Route::middleware('auth:empleado')->get(
    '/empleado/aprobaciones/mis-solicitudes',
    [EmpleadoAprobacionesController::class, 'misSolicitudes']
);
Route::middleware(['auth:empleado'])
    ->prefix('empleado')
    ->group(function () {

        /*
        |--------------------------------------------------------------------------
        | PERFIL
        |--------------------------------------------------------------------------
        */
        Route::get(
            '/documentos-corporativos',
            [EmpleadoDocumentoCorporativoController::class, 'index']
        );

        Route::get(
            '/documentos-corporativos/{documento}/ver',
            [EmpleadoDocumentoCorporativoController::class, 'file']
        );

        Route::get(
            '/renovaciones-archivo',
            [EmpleadoRenovacionArchivoController::class, 'index']
        );
        Route::post(
            '/renovaciones-archivo',
            [EmpleadoRenovacionArchivoController::class, 'store']
        );
        Route::get('/me', function (Request $request) {
            return response()->json($request->user());
        });

        Route::get('/profile-photo', [
            ApiEmpleadoController::class,
            'getMyProfilePicture',
        ]);

        /*
        |--------------------------------------------------------------------------
        | DASHBOARD
        |--------------------------------------------------------------------------
        */

        Route::get('/dashboard', [
            EmpleadoDashboardController::class,
            'dashboard',
        ]);
        /*
        |--------------------------------------------------------------------------
        | CHECADOR / ASISTENCIA
        |--------------------------------------------------------------------------
        */

        Route::get('/checador/contexto', [EmpleadoChecadorController::class, 'contexto']);
        Route::get('/checador/historial-hoy', [EmpleadoChecadorController::class, 'historialHoy']);
        Route::post('/checador/registrar', [EmpleadoChecadorController::class, 'registrar']);
        Route::post('/checador/regularizar-salida-pendiente/preview', [EmpleadoChecadorController::class, 'previewRegularizacionSalidaPendiente']);

        Route::post('/checador/regularizar-salida-pendiente/confirmar', [EmpleadoChecadorController::class, 'confirmarRegularizacionSalidaPendiente']); /*
        |--------------------------------------------------------------------------
        | CHECADOR / ASISTENCIA
        |--------------------------------------------------------------------------
        */
        Route::get('/compliance/{tipo}/{id}/ver', [
            EmpleadoDashboardController::class,
            'verCompliance',
        ]);
        /*
        |--------------------------------------------------------------------------
        | EVENTOS / CONFIRMACIONES EMPLEADO
        |--------------------------------------------------------------------------
        */

        Route::get('/eventos/confirmaciones-pendientes', [
            EmpleadoEventoConfirmacionesController::class,
            'pendientes',
        ]);

        Route::post('/eventos/{id}/confirmar', [
            EmpleadoEventoConfirmacionesController::class,
            'confirmar',
        ]);

        Route::post('/eventos/{id}/rechazar-confirmacion', [
            EmpleadoEventoConfirmacionesController::class,
            'rechazar',
        ]);
        Route::get('/eventos/horas-extra/colaboradores', [
            EmpleadoHorasExtraController::class,
            'colaboradores',
        ]);
        Route::post('/eventos/horas-extra', [
            EmpleadoHorasExtraController::class,
            'store',
        ]);
        Route::get('/horario-semanal', [EmpleadoChecadorController::class, 'horarioSemanal']);

    });

/*
|--------------------------------------------------------------------------
| PORTAL EMPLEADO - REQUIERE PASSWORD ACTUALIZADA
|--------------------------------------------------------------------------
*/

Route::middleware(['auth:empleado', 'force.password.change'])
    ->prefix('empleado')
    ->group(function () {

        // futuras rutas protegidas
        // Route::get('/recibos', ...);
        // Route::get('/documentos', ...);
        // Route::get('/solicitudes', ...);

    });

//********************** Fin Rutas MiPortal Empleados ****************************//

//********************** INICIO Rutas Comunicacion 360  ****************************//

Route::prefix('comunicacion360')
    ->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:module.comunicacion360.ver',
    ])
    ->group(function () {
        Route::get(
            '/accesos',
            [AccesosController::class, 'index']
        )->middleware('admin.permission:comunicacion360.accesos.ver');

        Route::post(
            '/accesos/generar',
            [AccesosController::class, 'generar']
        )->middleware('admin.permission:comunicacion360.accesos.generar');

        Route::post(
            '/accesos/actualizar',
            [AccesosController::class, 'actualizar']
        )->middleware('admin.permission:comunicacion360.accesos.actualizar');

        Route::post(
            '/accesos/generar-individual',
            [AccesosController::class, 'generarIndividual']
        )->middleware('admin.permission:comunicacion360.accesos.generar');

        Route::post(
            '/accesos/actualizar-individual',
            [AccesosController::class, 'actualizarIndividual']
        )->middleware('admin.permission:comunicacion360.accesos.actualizar');

        Route::post(
            '/accesos/{id}/cerrar-sesion',
            [AccesosController::class, 'cerrarSesion']
        )->middleware('admin.permission:comunicacion360.accesos.cerrar_sesion');

        Route::get(
            '/accesos/empleados/{id}/gestion-checadas/contexto',
            [AccesosChecadorGestionController::class, 'contextoDia']
        )->middleware(
            'admin.permission:comunicacion360.accesos.checadas.gestionar'
        );

        Route::post(
            '/accesos/empleados/{id}/gestion-checadas/ejecutar',
            [
                AccesosChecadorGestionController::class,
                'ejecutarAccionAdministrativa',
            ]
        )->middleware(
            'admin.permission:comunicacion360.accesos.checadas.gestionar'
        );

        Route::post(
            '/accesos/empleados/{id}/eliminar-acceso',
            [AccesosController::class, 'eliminarAcceso']
        )->middleware('admin.permission:comunicacion360.accesos.eliminar');

        Route::prefix('accesos/empleados/{id}/ips')
            ->group(function () {
                Route::get(
                    '/',
                    [AccesosIpController::class, 'index']
                )->middleware('admin.permission:comunicacion360.accesos.ips.ver');

                Route::post(
                    '/',
                    [AccesosIpController::class, 'guardarIp']
                )->middleware('admin.permission:comunicacion360.accesos.ips.crear');

                Route::put(
                    '/{ipId}',
                    [AccesosIpController::class, 'actualizarIp']
                )->middleware('admin.permission:comunicacion360.accesos.ips.editar');

                Route::delete(
                    '/{ipId}',
                    [AccesosIpController::class, 'eliminarIp']
                )->middleware('admin.permission:comunicacion360.accesos.ips.eliminar');
            });
        Route::get(
            '/accesos/empleados/{id}/checadas-dia',
            [AccesosChecadorController::class, 'checadasDia']
        )->middleware('admin.permission:comunicacion360.accesos.checadas.ver');

        Route::get(
            '/accesos/empleados/{id}/metricas-dia',
            [AccesosChecadorController::class, 'metricasDia']
        )->middleware('admin.permission:comunicacion360.accesos.checadas.ver');

        Route::get(
            '/accesos/empleados/{id}/metricas-operativas',
            [AccesosChecadorController::class, 'metricasOperativas']
        )->middleware('admin.permission:comunicacion360.accesos.checadas.ver');

        Route::get(
            '/accesos/empleados/{id}/checadas-historial',
            [AccesosChecadorController::class, 'historialChecadas']
        )->middleware('admin.permission:comunicacion360.accesos.checadas.ver');

        Route::get(
            '/accesos/empleados/{id}/checadas/{idChecada}/evidencia',
            [AccesosChecadorController::class, 'evidenciaChecada']
        )->middleware('admin.permission:comunicacion360.accesos.checadas.ver');

        Route::get(
            '/accesos/empleados/{id}/tareas-historial',
            [AccesosTareasController::class, 'historialTareas']
        )->middleware('admin.permission:comunicacion360.accesos.tareas.ver');

        Route::get(
            '/accesos/empleados/{id}/tareas-dia',
            [AccesosTareasController::class, 'tareasDia']
        )->middleware('admin.permission:comunicacion360.accesos.tareas.ver');

        Route::get(
            '/accesos/empleados/{id}/tareas/{idTarea}/evidencias/{idEvidencia}',
            [AccesosTareasController::class, 'evidenciaTarea']
        )->middleware('admin.permission:comunicacion360.accesos.tareas.ver');
        Route::get(
            '/accesos/empleados/{id}/analisis-operativo',
            [EmployeeProfileAnalysisController::class, 'show']
        )->middleware('admin.permission:comunicacion360.accesos.perfil.ver');
        Route::post(
            '/accesos/empleados/{id}/eventos/horas-extra',
            [ChecadorEventosController::class, 'registrarHorasExtra']
        )->middleware(
            'admin.permission:comunicacion360.accesos.eventos.registrar_horas_extra'
        );

        Route::post(
            '/accesos/eventos/horas-extra',
            [ChecadorEventosController::class, 'registrarHorasExtraMasivo']
        )->middleware(
            'admin.permission:comunicacion360.accesos.eventos.registrar_horas_extra'
        );

        Route::get(
            '/accesos/empleados/{id}/eventos',
            [ChecadorEventosController::class, 'eventosEmpleado']
        )->middleware(
            'admin.permission:comunicacion360.accesos.eventos.ver'
        );

        Route::get(
            '/accesos/empleados/{id}/reportes/checadas/vista-previa',
            [AccesosChecadorReportesController::class, 'vistaPrevia']
        )->middleware(
            'admin.permission:comunicacion360.accesos.reportes.ver'
        );

        Route::get(
            '/accesos/reportes/asistencia-sucursal/vista-previa',
            [AccesosAsistenciaSucursalController::class, 'vistaPrevia']
        )->middleware(
            'admin.permission:comunicacion360.accesos.reportes.ver'
        );
        Route::prefix('incidencias')
            ->group(function () {
                Route::get(
                    '/calendario',
                    [IncidenciasCalendarioController::class, 'index']
                )->middleware(
                    'admin.permission:comunicacion360.incidencias.ver'
                );

                Route::get(
                    '/{id}/constancia/vista-previa',
                    [\App\Http\Controllers\Api\Comunicacion360\Incidencias\IncidenciaConstanciaController::class, 'vistaPrevia']
                )->middleware(
                    'admin.permission:comunicacion360.incidencias.ver'
                );









                Route::get(
                    '/{id}/evidencia',
                    [IncidenciasCalendarioController::class, 'evidencia']
                )->middleware(
                    'admin.permission:comunicacion360.incidencias.ver_evidencia'
                );
            });

    });

Route::prefix('checador')->group(function () {
    //CRUD  Cat Ubicaciones
    Route::middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:module.comunicacion360.ver',
    ])
        ->group(function () {
            Route::get(
                '/ubicaciones',
                [
                    ChecadorUbicacionesController::class,
                    'index',
                ]
            )->middleware(
                'admin.permission:comunicacion360.checador.ubicaciones.ver'
            );

            Route::post(
                '/ubicaciones',
                [
                    ChecadorUbicacionesController::class,
                    'store',
                ]
            )->middleware(
                'admin.permission:comunicacion360.checador.ubicaciones.crear'
            );

            Route::put(
                '/ubicaciones/{id}',
                [
                    ChecadorUbicacionesController::class,
                    'update',
                ]
            )->middleware(
                'admin.permission:comunicacion360.checador.ubicaciones.editar'
            );

            Route::delete(
                '/ubicaciones/{id}',
                [
                    ChecadorUbicacionesController::class,
                    'destroy',
                ]
            )->middleware(
                'admin.permission:comunicacion360.checador.ubicaciones.eliminar'
            );

            Route::post(
                '/qr/generar',
                [
                    ChecadorQrController::class,
                    'generar',
                ]
            )->middleware(
                'admin.permission:comunicacion360.checador.ubicaciones.generar_qr'
            );

            Route::get(
                '/qr/fijo/{ubicacionId}',
                [
                    ChecadorQrController::class,
                    'mostrarFijo',
                ]
            )->middleware(
                'admin.permission:comunicacion360.checador.ubicaciones.ver_qr'
            );
            Route::get(
                '/aprobadores-disponibles',
                [
                    ChecadorAsignacionController::class,
                    'aprobadoresDisponibles',
                ]
            )->middleware([
                'admin.permission:comunicacion360.checador.plantillas.ver',
            ]);
            Route::get(
                '/eventos-tipos-disponibles',
                [
                    ChecadorAsignacionController::class,
                    'tiposEventoDisponibles',
                ]
            )->middleware(
                'admin.permission:comunicacion360.checador.plantillas.ver'
            );
        });

    //validate Ubications
    Route::post('/validar-ubicacion', [ChecadorValidacionController::class, 'validarUbicacion']);

    // QR routes
    Route::post('/qr/validar', [ChecadorQrController::class, 'validar']);

    // Plantillas  para  el checador
    Route::middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:module.comunicacion360.ver',
    ])->group(function () {
        // endoints  de horarios
        Route::prefix('horarios')
            ->group(function () {
                Route::get(
                    '/',
                    [
                        ChecadorHorarioPlantillaController::class,
                        'index',
                    ]
                )->middleware(
                    'admin.permission:comunicacion360.checador.horarios.ver'
                );

                Route::get('/{id}/impacto', [ChecadorHorarioPlantillaController::class, 'impacto'])
                    ->whereNumber('id')->middleware('admin.permission:comunicacion360.checador.horarios.ver');

                Route::post(
                    '/',
                    [
                        ChecadorHorarioPlantillaController::class,
                        'store',
                    ]
                )->middleware(
                    'admin.permission:comunicacion360.checador.horarios.crear'
                );

                Route::put(
                    '/{id}',
                    [
                        ChecadorHorarioPlantillaController::class,
                        'update',
                    ]
                )->middleware(
                    'admin.permission:comunicacion360.checador.horarios.editar'
                );

                Route::post(
                    '/{id}/estado',
                    [
                        ChecadorHorarioPlantillaController::class,
                        'cambiarEstado',
                    ]
                )->middleware(
                    'admin.permission:comunicacion360.checador.horarios.cambiar_estado'
                );
            });

        // Importaciones / Exportaciones STC
        Route::prefix('/importaciones')->group(function () {
            Route::get(
                '/horarios/exportar',
                [ChecadorImportExportController::class, 'exportarHorarios']
            )->middleware(
                'admin.permission:comunicacion360.checador.horarios.ver'
            );

            Route::post(
                '/horarios/importar',
                [ChecadorImportExportController::class, 'importarHorarios']
            )->middleware(
                'admin.permission:comunicacion360.checador.horarios.editar'
            );

        });

        // Checadas masivas administrativas
        Route::prefix('checadas-masivas')
            ->middleware(['auth:sanctum', 'admin.session'])
            ->group(function () {
                Route::post(
                    '/exportar-plantilla',
                    [
                        ChecadorChecadasMasivasController::class,
                        'exportarPlantilla',
                    ]
                )->middleware(
                    'admin.permission:comunicacion360.importaciones.checadas.exportar'
                );

                Route::post(
                    '/importar-preview',
                    [
                        ChecadorChecadasMasivasController::class,
                        'importarPreview',
                    ]
                )->middleware(
                    'admin.permission:comunicacion360.importaciones.checadas.validar'
                );

                Route::post(
                    '/importar-confirmar',
                    [
                        ChecadorChecadasMasivasController::class,
                        'importarConfirmar',
                    ]
                )->middleware(
                    'admin.permission:comunicacion360.importaciones.checadas.confirmar'
                );
            });

        // Incidencias masivas administrativas
        Route::prefix('incidencias-masivas')
            ->middleware(['auth:sanctum', 'admin.session'])
            ->group(function () {
                Route::post(
                    '/exportar-plantilla',
                    [
                        ChecadorIncidenciasMasivasController::class,
                        'exportarPlantilla',
                    ]
                )->middleware(
                    'admin.permission:comunicacion360.importaciones.incidencias.exportar'
                );

                Route::post(
                    '/importar-preview',
                    [
                        ChecadorIncidenciasMasivasController::class,
                        'importarPreview',
                    ]
                )->middleware(
                    'admin.permission:comunicacion360.importaciones.incidencias.validar'
                );

                Route::post(
                    '/importar-confirmar',
                    [
                        ChecadorIncidenciasMasivasController::class,
                        'importarConfirmar',
                    ]
                )->middleware(
                    'admin.permission:comunicacion360.importaciones.incidencias.confirmar'
                );
            });

        Route::get('/empleados/{id}/plantilla', [
            ChecadorAsignacionController::class,
            'plantillaEmpleado',
        ])->middleware(
            'admin.permission:comunicacion360.checador.plantillas.ver'
        );

        Route::post('/empleados/{id}/plantilla', [
            ChecadorAsignacionController::class,
            'guardarPlantillaEmpleado',
        ])->middleware(
            'admin.permission:comunicacion360.checador.plantillas.asignar'
        );

        // Métodos
        Route::get('/metodos', [
            ChecadorMetodoController::class,
            'index',
        ])->middleware(
            'admin.permission:comunicacion360.checador.plantillas.ver'
        );

        // Plantillas para el checador
        Route::get('/plantillas-checada', [
            ChecadorChecadaPlantillaController::class,
            'index',
        ])->middleware(
            'admin.permission:comunicacion360.checador.plantillas.ver'
        );

        Route::post('/plantillas-checada', [
            ChecadorChecadaPlantillaController::class,
            'store',
        ])->middleware(
            'admin.permission:comunicacion360.checador.plantillas.crear'
        );

        Route::post('/plantillas-checada/{id}/metodos', [
            ChecadorChecadaPlantillaController::class,
            'guardarMetodos',
        ])->middleware(
            'admin.permission:comunicacion360.checador.plantillas.configurar'
        );

        Route::put('/plantillas-checada/{id}', [
            ChecadorChecadaPlantillaController::class,
            'update',
        ])->middleware(
            'admin.permission:comunicacion360.checador.plantillas.editar'
        );

        Route::post('/plantillas-checada/{id}/estado', [
            ChecadorChecadaPlantillaController::class,
            'cambiarEstado',
        ])->middleware(
            'admin.permission:comunicacion360.checador.plantillas.cambiar_estado'
        );

        Route::get('/plantillas-checada/{id}/reglas', [\App\Http\Controllers\Comunicacion\ReglasCompartidasController::class, 'show'])
            ->whereNumber('id')->middleware('admin.permission:comunicacion360.checador.plantillas.ver');
        Route::put('/plantillas-checada/{id}/reglas', [\App\Http\Controllers\Comunicacion\ReglasCompartidasController::class, 'update'])
            ->whereNumber('id')->middleware(['admin.permission:comunicacion360.checador.plantillas.ver','admin.permission:comunicacion360.checador.plantillas.editar']);

        Route::get('/plantillas-checada/{id}/candidatos-compartidos', [ChecadorAsignacionController::class, 'candidatos360'])
            ->whereNumber('id')->middleware('admin.permission:comunicacion360.checador.plantillas.asignar')->name('asistencia.compartida.360.candidatos');
        Route::post('/plantillas-checada/{id}/asignaciones-compartidas', [ChecadorAsignacionController::class, 'asignar360'])
            ->whereNumber('id')->middleware('admin.permission:comunicacion360.checador.plantillas.asignar')->name('asistencia.compartida.360.asignar');

        // Asignaciones de plantillas a empleados
        Route::get('/plantillas-checada/{id}/asignaciones', [
            ChecadorAsignacionController::class,
            'index',
        ])->middleware(
            'admin.permission:comunicacion360.checador.plantillas.asignar'
        );

        Route::post('/plantillas-checada/{id}/asignaciones', [
            ChecadorAsignacionController::class,
            'store',
        ])->middleware(
            'admin.permission:comunicacion360.checador.plantillas.asignar'
        );

        Route::get('/empleados-acceso', [
            ChecadorAsignacionController::class,
            'empleadosConAcceso',
        ])->middleware(
            'admin.permission:comunicacion360.checador.plantillas.asignar'
        );
    });
});
Route::prefix('comunicacion360/tasks')
    ->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:module.comunicacion360.ver',
    ])
    ->group(function () {
        Route::get(
            '/',
            [App\Http\Controllers\Api\Comunicacion360\TasksController::class, 'index']
        )->middleware(
            'admin.permission:comunicacion360.tareas.ver,comunicacion360.plantillas.ver'
        );
        Route::post(
            '/',
            [App\Http\Controllers\Api\Comunicacion360\TasksController::class, 'store']
        )->middleware('admin.permission:comunicacion360.tareas.crear');

        Route::get(
            '/empleado/{id}',
            [App\Http\Controllers\Api\Comunicacion360\TasksController::class, 'empleado']
        )->middleware('admin.permission:comunicacion360.accesos.tareas.ver');

        Route::post(
            '/empleado-tarea/{id}/comentarios',
            [App\Http\Controllers\Api\Comunicacion360\TasksController::class, 'storeComentarioEmpleado']
        )->middleware('admin.permission:comunicacion360.accesos.tareas.comentar');

        Route::post(
            '/empleado-tarea/{id}/reabrir',
            [App\Http\Controllers\Api\Comunicacion360\TasksController::class, 'reabrirTareaEmpleado']
        )->middleware('admin.permission:comunicacion360.accesos.tareas.reabrir');

        Route::delete(
            '/comentarios/{id}',
            [App\Http\Controllers\Api\Comunicacion360\TasksController::class, 'deleteComentarioEmpleado']
        )->middleware('admin.permission:comunicacion360.accesos.tareas.eliminar_comentario');

        Route::get(
            '/{id}',
            [App\Http\Controllers\Api\Comunicacion360\TasksController::class, 'show']
        )->middleware('admin.permission:comunicacion360.tareas.ver');

        Route::put(
            '/{id}',
            [App\Http\Controllers\Api\Comunicacion360\TasksController::class, 'update']
        )->middleware('admin.permission:comunicacion360.tareas.editar');

        Route::delete(
            '/{id}',
            [App\Http\Controllers\Api\Comunicacion360\TasksController::class, 'destroy']
        )->middleware('admin.permission:comunicacion360.tareas.eliminar');
    });

Route::prefix('comunicacion360/plantillas')
    ->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:module.comunicacion360.ver',
    ])
    ->group(function () {
        Route::get(
            '/',
            [PlantillasController::class, 'index']
        )->middleware('admin.permission:comunicacion360.plantillas.ver');

        Route::post(
            '/',
            [PlantillasController::class, 'store']
        )->middleware('admin.permission:comunicacion360.plantillas.crear');

        Route::put(
            '/{id}',
            [PlantillasController::class, 'update']
        )->middleware('admin.permission:comunicacion360.plantillas.editar');

        Route::delete(
            '/{id}',
            [PlantillasController::class, 'destroy']
        )->middleware('admin.permission:comunicacion360.plantillas.eliminar');

        Route::post(
            '/{id}/asignar',
            [PlantillasController::class, 'asignar']
        )->middleware('admin.permission:comunicacion360.plantillas.asignar');

        Route::get(
            '/empleados/{id}/plantillas',
            [PlantillasController::class, 'empleadoPlantillas']
        )->middleware('admin.permission:comunicacion360.plantillas.ver');

        Route::post(
            '/{id}/desasignar',
            [PlantillasController::class, 'desasignarEmpleado']
        )->middleware('admin.permission:comunicacion360.plantillas.desasignar');
    });

/*Route::post(
    '/checador/hikvision/eventos/{token}',
    [HikvisionEventController::class, 'store']
)
    ->where('token', '[A-Fa-f0-9]{64}')
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:hikvision-device');
    */

Route::post(
    '/checador/dispositivo/registrar',
    [ChecadaDispositivoController::class, 'store']
);
//********************** Fin Rutas Comunicacion 360 ****************************//

/*notificaciones  via  whatsapp modulo empleados*/

/*Este  endpoint  es para   mostrar  avances  de los  candidatos  en pre empleo  */
//Route::get('/check-avances', [AvanceController::class, 'checkAvances']);
Route::post('/preempleados/proceso-candidato', [PreEmpleadoController::class, 'verProcesoCandidato'])->name('preempleados.procesoCandidato');
Route::middleware([
    'auth:sanctum',
    'admin.session',
    'admin.permission:pre_empleo.documentos.ver',
])->group(function () {
    Route::get(
        '/pre-empleo/candidatos/{employeeId}/documentos',
        [PreEmpleadoDocumentoController::class, 'documentos']
    );

    Route::get(
        '/pre-empleo/archivos/documentos/{documentId}',
        [PreEmpleadoDocumentoController::class, 'verDocumento']
    );

    Route::get(
        '/pre-empleo/rodi/documentos/{documentId}',
        [RodiCandidateDocumentController::class, 'show']
    );

    Route::get(
        '/pre-empleo/rodi/candidatos/{candidateId}/documentos/zip',
        [RodiCandidateDocumentController::class, 'downloadZip']
    );
});

Route::middleware([
    'auth:sanctum',
    'admin.session',
    'admin.permission:pre_empleo.examenes.ver',
])->group(function () {
    Route::get(
        '/pre-empleo/candidatos/{employeeId}/examenes',
        [PreEmpleadoDocumentoController::class, 'examenes']
    );

    Route::get(
        '/pre-empleo/archivos/examenes/{examId}',
        [PreEmpleadoDocumentoController::class, 'verExamen']
    );
});

Route::delete(
    '/pre-empleo/documentos/{documentId}',
    [PreEmpleadoDocumentoController::class, 'eliminarDocumento']
)->middleware([
    'auth:sanctum',
    'admin.session',
    'admin.permission:pre_empleo.documentos.eliminar',
]);

Route::delete(
    '/pre-empleo/examenes/{examId}',
    [PreEmpleadoDocumentoController::class, 'eliminarExamen']
)->middleware([
    'auth:sanctum',
    'admin.session',
    'admin.permission:pre_empleo.examenes.eliminar',
]);
Route::delete(
    '/pre-empleo/candidatos/{employeeId}',
    [PreEmpleadoDocumentoController::class, 'eliminarCandidato']
)->middleware([
    'auth:sanctum',
    'admin.session',
    'admin.permission:pre_empleo.candidatos.eliminar',
]);

Route::post(
    '/pre-empleo/candidatos/{employeeId}/documentos',
    [PreEmpleadoDocumentoController::class, 'cargarDocumento']
)->middleware([
    'auth:sanctum',
    'admin.session',
    'admin.permission:pre_empleo.documentos.cargar',
]);

Route::post(
    '/pre-empleo/candidatos/{employeeId}/examenes',
    [PreEmpleadoDocumentoController::class, 'cargarExamen']
)->middleware([
    'auth:sanctum',
    'admin.session',
    'admin.permission:pre_empleo.examenes.cargar',
]);
//** RELUTAMIENTO   Rutas protegidas*/
Route::middleware([
    'auth:sanctum',
    'admin.session',
    'admin.permission:reclutamiento.bolsa_trabajo.ver_detalles',
])->group(function () {
    Route::get(
        '/reclutamiento/bolsa/documentos/{documentId}',
        [BolsaDocumentoController::class, 'ver']
    );
});
//** FIN RELUTAMIENTO   Rutas protegidas*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

//** CROL integraciones
Route::prefix('integraciones/crol')
    ->middleware([
        'auth:sanctum',
        'admin.session',
        'admin.permission:integraciones.crol.organizacion.crear',
    ])
    ->group(function () {
        Route::get(
            '/portal/contexto',
            [\App\Http\Controllers\Api\Integrations\CrolPortalContextController::class, 'show']
        );
        Route::get(
            '/catalogos/registro',
            [
                \App\Http\Controllers\Api\Integrations\CrolRegistrationCatalogController::class,
                'index',
            ]
        );

        Route::post(
            '/organizacion',
            [
                \App\Http\Controllers\Api\Integrations\CrolOrganizationController::class,
                'store',
            ]
        );
        Route::put(
            '/organizacion/facturacion',
            [
                \App\Http\Controllers\Api\Integrations\CrolOrganizationBillingController::class,
                'update',
            ]
        );
        Route::post(
            '/certificado',
            [
                \App\Http\Controllers\Api\Integrations\CrolCertificateController::class,
                'store',
            ]
        );
        Route::get(
            '/estado',
            [
                \App\Http\Controllers\Api\Integrations\CrolIntegrationStateController::class,
                'show',
            ]
        );
        Route::get(
            '/sucursales',
            [
                \App\Http\Controllers\Api\Integrations\CrolSucursalesController::class,
                'index',
            ]
        );
        Route::post(
            '/sucursales',
            [
                \App\Http\Controllers\Api\Integrations\CrolSucursalStoreController::class,
                'store',
            ]
        );
        Route::put(
            '/sucursales',
            [
                \App\Http\Controllers\Api\Integrations\CrolSucursalUpdateController::class,
                'update',
            ]
        );

        Route::get(
            '/grupos-nomina',
            [
                \App\Http\Controllers\Api\Integrations\CrolGruposNominaController::class,
                'index',
            ]
        );
        Route::get(
            '/empleados',
            [
                \App\Http\Controllers\Api\Integrations\CrolEmpleadosController::class,
                'index',
            ]
        );
        Route::get(
            '/empleados-talentsafe',
            [
                \App\Http\Controllers\Api\Integrations\CrolEmpleadosTalentSafeController::class,
                'index',
            ]
        );
        // Lote persistente; conserva los middleware del grupo y el límite API global.
        Route::post('/empleados/lote/vista-previa', [\App\Http\Controllers\Api\Integrations\CrolEmpleadosLoteController::class, 'vistaPrevia']);
        Route::post('/empleados/lote/procesar', [\App\Http\Controllers\Api\Integrations\CrolEmpleadosLoteController::class, 'procesar']);
        Route::get('/prenomina/{periodo}/revision', [\App\Http\Controllers\Api\Integrations\CrolPrenominaRevisionController::class, 'show'])
            ->whereNumber('periodo')
            ->middleware('admin.permission:comunicacion.nomina.prenomina.ver');
        Route::get('/empleados/lote/actual', [\App\Http\Controllers\Api\Integrations\CrolEmpleadosLoteController::class, 'actual']);
        Route::get('/empleados/lote/{id}', [\App\Http\Controllers\Api\Integrations\CrolEmpleadosLoteController::class, 'show'])->whereUuid('id');
        // Solo lectura, dentro del grupo CROL autenticado.
        // Vista previa y confirmacion individual. Heredan auth/session/permiso CROL.
        Route::get(
            '/empleados/sincronizacion/vista-previa',
            [\App\Http\Controllers\Api\Integrations\CrolEmpleadosSincronizacionController::class, 'vistaPrevia']
        )->middleware('throttle:30,1');
        Route::post(
            '/empleados/sincronizacion/confirmar',
            [\App\Http\Controllers\Api\Integrations\CrolEmpleadosSincronizacionController::class, 'confirmar']
        )->middleware('throttle:10,1');

        Route::get(
            '/empleados/comparar',
            [\App\Http\Controllers\Api\Integrations\CrolEmpleadosComparacionController::class, 'show']
        )->middleware('throttle:30,1');
        Route::get(
            '/empleados/conciliacion',
            [
                \App\Http\Controllers\Api\Integrations\CrolEmpleadosConciliacionController::class,
                'index',
            ]
        );
        Route::get(
            '/empleados/validacion',
            [
                \App\Http\Controllers\Api\Integrations\CrolEmpleadosValidacionController::class,
                'index',
            ]
        );
        Route::post(
            '/empleados/vista-previa',
            \App\Http\Controllers\Api\Integrations\CrolEmpleadosVistaPreviaController::class
        );
        Route::post(
            '/empleados/registrar',
            \App\Http\Controllers\Api\Integrations\CrolEmpleadosRegistrarController::class
        );
        Route::get(
            '/empleados/metodos-pago',
            \App\Http\Controllers\Api\Integrations\CrolEmpleadosMetodosPagoController::class
        );

        Route::get(
            '/grupos-nomina/catalogos',
            [
                \App\Http\Controllers\Api\Integrations\CrolGrupoNominaCatalogController::class,
                'index',
            ]
        );

        Route::get(
            '/centros-costos',
            [
                \App\Http\Controllers\Api\Integrations\CrolCentroCostoController::class,
                'index',
            ]
        );

        Route::post(
            '/centros-costos',
            [
                \App\Http\Controllers\Api\Integrations\CrolCentroCostoController::class,
                'store',
            ]
        );

        Route::put(
            '/centros-costos/{centroCostoId}',
            [
                \App\Http\Controllers\Api\Integrations\CrolCentroCostoController::class,
                'update',
            ]
        )->whereNumber('centroCostoId');

        Route::post(
            '/grupos-nomina',
            [
                \App\Http\Controllers\Api\Integrations\CrolGrupoNominaStoreController::class,
                'store',
            ]
        );

        Route::get(
            '/grupos-nomina/{id}',
            [
                \App\Http\Controllers\Api\Integrations\CrolGrupoNominaShowController::class,
                'show',
            ]
        )->whereNumber('id');

        Route::put(
            '/grupos-nomina/{id}',
            [
                \App\Http\Controllers\Api\Integrations\CrolGrupoNominaUpdateController::class,
                'update',
            ]
        )->whereNumber('id');

    });

// Configuracion de empleados: vacaciones y festivos.
require __DIR__ . '/empleados_configuracion.php';

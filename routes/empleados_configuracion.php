<?php
use App\Http\Controllers\Empleados\Configuracion\VacacionesController;
use App\Http\Controllers\Empleados\Configuracion\FestivosController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Empleados\Configuracion\AsignacionesHorasExtrasController;
use App\Http\Controllers\Empleados\Configuracion\PoliticasHorasExtrasController;
use App\Http\Controllers\Empleados\Configuracion\SincronizacionVacacionesController;

Route::prefix('empleados/configuracion')->middleware(['auth:sanctum', 'admin.session'])->group(function () {
    Route::get('vacaciones', [VacacionesController::class, 'show'])->middleware('admin.permission:empleados.expediente.configuracion.vacaciones_ver');
    Route::put('vacaciones', [VacacionesController::class, 'update'])->middleware('admin.permission:empleados.expediente.configuracion.vacaciones_editar');
    Route::get('vacaciones/sincronizacion', [SincronizacionVacacionesController::class, 'index'])->middleware('admin.permission:empleados.expediente.configuracion.vacaciones_ver');
    Route::post('vacaciones/sincronizacion', [SincronizacionVacacionesController::class, 'approve'])->middleware('admin.permission:empleados.expediente.configuracion.vacaciones_editar');
    Route::get('vacaciones/historial', [SincronizacionVacacionesController::class, 'history'])->middleware('admin.permission:empleados.expediente.configuracion.vacaciones_historial');
    Route::get('festivos', [FestivosController::class, 'index'])->middleware('admin.permission:empleados.expediente.configuracion.festivos_ver');
    Route::get('festivos/catalogo', [FestivosController::class, 'catalogo'])->middleware('admin.permission:empleados.expediente.configuracion.festivos_ver');
    Route::post('festivos', [FestivosController::class, 'store'])->middleware('admin.permission:empleados.expediente.configuracion.festivos_editar');
    Route::post('festivos/importar', [FestivosController::class, 'importar'])->middleware('admin.permission:empleados.expediente.configuracion.festivos_editar');
    Route::put('festivos/{id}', [FestivosController::class, 'update'])->whereNumber('id')->middleware('admin.permission:empleados.expediente.configuracion.festivos_editar');
    Route::delete('festivos/{id}', [FestivosController::class, 'destroy'])->whereNumber('id')->middleware('admin.permission:empleados.expediente.configuracion.festivos_editar');
    Route::prefix('horas-extras')->middleware('admin.permission:empleados.expediente.configuracion.horas_extras_ver')->group(function () {
        Route::get('/', [PoliticasHorasExtrasController::class, 'index']);
        Route::get('asignaciones', [AsignacionesHorasExtrasController::class, 'show']);
        Route::get('asignaciones/empleados', [AsignacionesHorasExtrasController::class, 'listado']);
        Route::post('asignaciones', [AsignacionesHorasExtrasController::class, 'store'])->middleware('admin.permission:empleados.expediente.configuracion.horas_extras_editar');
        Route::get('{codigo}/historial', [PoliticasHorasExtrasController::class, 'history'])->whereUuid('codigo');
        Route::post('/', [PoliticasHorasExtrasController::class, 'store'])->middleware('admin.permission:empleados.expediente.configuracion.horas_extras_crear');
        Route::post('{codigo}/versiones', [PoliticasHorasExtrasController::class, 'version'])->whereUuid('codigo')->middleware('admin.permission:empleados.expediente.configuracion.horas_extras_editar');
    });
});

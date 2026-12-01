<?php
namespace App\Http\Controllers\Empleados;

use App\Http\Controllers\Controller;
use App\Models\MedicalInfo;
use Illuminate\Http\Request;
use App\Models\Auth\AdministradorAuth;
use App\Services\Auth\AdminEmployeeScopeService;
use App\Services\Auth\PermissionService;
use App\Models\Empleado;

class MedicalInfoController extends Controller
{
    private function authorizeMedical(
        Request $request,
        int $employeeId,
        bool $editing
    ): Empleado {
        $administrator = $request->user();

        abort_unless(
            $administrator instanceof AdministradorAuth,
            403
        );

        $employee = app(AdminEmployeeScopeService::class)
            ->authorizeEmployee(
                $administrator,
                $employeeId
            );

        $permission = match ((int) $employee->status) {
            1 => $editing
                ? 'empleados.expediente.medica.editar'
                : 'empleados.expediente.medica.ver',

            2 => $editing
                ? 'exempleados.expediente.medica.actualizar'
                : 'exempleados.expediente.medica.ver',

            default => null,
        };

        abort_if($permission === null, 403);

        abort_unless(
            app(PermissionService::class)->canAdminGlobal(
                (int) $administrator->id,
                (int) $administrator->id_rol,
                $permission
            ),
            403,
            'No tienes permiso para acceder a la informacion medica.'
        );

        return $employee;
    }

    // Método para actualizar la información médica
    public function upsert(Request $request, int $empleadoId)
    {
        $emp = $this->authorizeMedical(
            $request,
            $empleadoId,
            true
        );

        // 1) Validación (sin creacion/edicion; Eloquent las maneja)
        $validated = $request->validate([
            'peso'                    => 'nullable|numeric',
            'edad'                    => 'nullable|integer',
            'alergias_medicamentos'   => 'nullable|string|max:255',
            'alergias_alimentos'      => 'nullable|string|max:255',
            'enfermedades_cronicas'   => 'nullable|string|max:255',
            'cirugias'                => 'nullable|string|max:255',
            'tipo_sangre'             => 'nullable|string|max:20',
            'contacto_emergencia'     => 'nullable|string|max:255',
            'medicamentos_frecuentes' => 'nullable|string|max:255',
            'lesiones'                => 'nullable|string|max:255',
            'otros_padecimientos'     => 'nullable|string|max:500',
            'otros_padecimientos2'    => 'nullable|string|max:500',
        ]);

                                                                    // 3) Upsert por FK -> empleados.id (PK)
        $mi = MedicalInfo::firstOrNew(['id_empleado' => $emp->id]); // <- SIEMPRE PK
        $mi->fill($validated);
        $mi->id_empleado = $emp->id; // asegura FK

        // Si usas timestamps mapeados a creacion/edicion (ver modelo abajo),
        // NO asignes creacion/edicion aquí: Eloquent lo hace por ti.
        $mi->save();

        return response()->json([
            'message' => $mi->wasRecentlyCreated
            ? 'Medical information created successfully.'
            : 'Medical information updated successfully.',
            'created' => $mi->wasRecentlyCreated,
            'data'    => $mi,
        ], 200);
    }

    public function show(Request $request, int $id_empleado)
    {
        $employee = $this->authorizeMedical(
            $request,
            $id_empleado,
            false
        );

        $medicalInfo = MedicalInfo::where('id_empleado', $employee->id)->first();

        if (! $medicalInfo) {
            return response()->json(['message' => 'Medical information not found.'], 404);
        }

        return response()->json($medicalInfo, 200);
    }
}
<?php
namespace App\Services\Integrations\Crol;

use App\Models\Auth\AdministradorAuth;
use App\Models\Empleado;
use App\Services\Auth\AdminClientScopeService;

class CrolEmpleadosTalentSafeService
{
    public function __construct(
        private AdminClientScopeService $clientScope,
    ) {}

    public function listar(
        AdministradorAuth $administrador,
        int $clienteId,
    ): array {
        $clientIds = $this->clientScope->authorizeRequestedClients(
            $administrador,
            [$clienteId]
        );

        $portalId  = (int) $administrador->id_portal;
        $clienteId = (int) $clientIds[0];

        return Empleado::query()
            ->where('id_portal', $portalId)
            ->where('id_cliente', $clienteId)
            ->where('status', 1)
            ->where('eliminado', 0)
            ->select([
                'id',
                'id_portal',
                'id_cliente',
                'id_empleado',
                'nombre',
                'paterno',
                'materno',
                'rfc',
                'curp',
                'nss',
                'departamento',
                'puesto',
                'id_departamento',
                'id_puesto',
                'status',
                'eliminado',
                'fecha_ingreso',
                'fecha_salida',
            ])
            ->orderBy('id')
            ->get()
            ->map(fn(Empleado $empleado) => [
                'id'               => (int) $empleado->id,
                'numero_empleado'  => $empleado->id_empleado,
                'nombre'           => $empleado->nombre,
                'apellido_paterno' => $empleado->paterno,
                'apellido_materno' => $empleado->materno,
                'rfc'              => $empleado->rfc,
                'curp'             => $empleado->curp,
                'nss'              => $empleado->nss,
                'departamento'     => $empleado->departamento,
                'puesto'           => $empleado->puesto,
                'id_departamento'  => $empleado->id_departamento,
                'id_puesto'        => $empleado->id_puesto,
                'status'           => (int) $empleado->status,
                'eliminado'        => (int) $empleado->eliminado,
                'fecha_ingreso'    => $empleado->fecha_ingreso?->format('Y-m-d'),
                'fecha_salida'     => $empleado->fecha_salida?->format('Y-m-d'),
            ])
            ->all();
    }
}

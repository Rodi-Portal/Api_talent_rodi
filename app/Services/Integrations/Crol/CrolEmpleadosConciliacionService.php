<?php
namespace App\Services\Integrations\Crol;

use App\Models\Auth\AdministradorAuth;
use App\Models\ClienteTalent;
use App\Services\Auth\AdminClientScopeService;
use RuntimeException;

class CrolEmpleadosConciliacionService
{
    public function __construct(
        private AdminClientScopeService $clientScope,
        private CrolEmpleadosTalentSafeService $talentSafeEmpleados,
        private TalentSafeIntegrationsApiClient $integrationsApi,
    ) {}

    public function consultar(
        AdministradorAuth $administrador,
        int $clienteId,
    ): array {
        $portalId = (int) $administrador->id_portal;

        // Validar acceso al cliente solicitado.
        $this->clientScope->authorizeRequestedClients(
            $administrador,
            [$clienteId]
        );

        // Obtener la sucursal de nómina vinculada.
        $cliente = ClienteTalent::query()
            ->where('id', $clienteId)
            ->where('id_portal', $portalId)
            ->where('status', 1)
            ->where('eliminado', 0)
            ->first([
                'id',
                'nombre',
                'crol_sucursal_nomina_id',
            ]);

        if (! $cliente) {
            throw new RuntimeException(
                'El cliente no está disponible en este portal.'
            );
        }

        $sucursalNominaId = $cliente->crol_sucursal_nomina_id !== null
            ? (int) $cliente->crol_sucursal_nomina_id
            : null;

        if ($sucursalNominaId === null || $sucursalNominaId <= 0) {
            throw new RuntimeException(
                'El cliente no tiene vinculada una sucursal de nómina CROL.'
            );
        }

        // Consultar empleados TalentSafe.
        $empleadosTalentSafe = $this->talentSafeEmpleados->listar(
            $administrador,
            $clienteId
        );
        // Consultar las vinculaciones confirmadas del cliente.
        $responseVinculaciones = $this->integrationsApi
            ->crolEmpleadosVinculaciones(
                $portalId,
                $clienteId
            );

        $jsonVinculaciones = $responseVinculaciones->json();

        if (
            ! $responseVinculaciones->successful() ||
            ! is_array($jsonVinculaciones) ||
            ($jsonVinculaciones['status'] ?? false) !== true ||
            ! is_array($jsonVinculaciones['data'] ?? null) ||
            ! is_array($jsonVinculaciones['data']['vinculaciones'] ?? null) ||
            ! array_is_list($jsonVinculaciones['data']['vinculaciones'])
        ) {
            throw new RuntimeException(
                'No fue posible consultar las vinculaciones de empleados CROL.'
            );
        }

        $vinculaciones = collect(
            $jsonVinculaciones['data']['vinculaciones']
        );

        $vinculacionesValidas = $vinculaciones
            ->filter(function ($vinculo) use ($sucursalNominaId) {
                return is_array($vinculo)
                && isset(
                    $vinculo['talentsafe_employee_id'],
                    $vinculo['external_employee_id'],
                    $vinculo['external_payroll_branch_id']
                )
                && (string) $vinculo['external_payroll_branch_id']
                === (string) $sucursalNominaId;
            })
            ->values()
            ->all();

        $vinculacionesRevision = $vinculaciones
            ->reject(function ($vinculo) use ($sucursalNominaId) {
                return is_array($vinculo)
                && isset(
                    $vinculo['talentsafe_employee_id'],
                    $vinculo['external_employee_id'],
                    $vinculo['external_payroll_branch_id']
                )
                && (string) $vinculo['external_payroll_branch_id']
                === (string) $sucursalNominaId;
            })
            ->values()
            ->all();
        // Consultar empleados CROL.
        $response = $this->integrationsApi->crolEmpleados(
            $portalId
        );

        $json = $response->json();

        if (
            ! $response->successful() ||
            ! is_array($json) ||
            ($json['status'] ?? false) !== true ||
            ! is_array($json['data'] ?? null) ||
            ! is_array($json['data']['empleados'] ?? null) ||
            ! array_is_list($json['data']['empleados'])
        ) {
            throw new RuntimeException(
                'No fue posible obtener el listado de empleados CROL.'
            );
        }
        // Identificadores de CROL para comparar dentro del backend.
        $identificadoresCrol = collect($json['data']['empleados'])
            ->filter(fn($empleado) =>
                is_array($empleado)
                && isset($empleado['sucursalId'], $empleado['empleadoId'])
                && is_numeric($empleado['sucursalId'])
                && (int) $empleado['sucursalId'] === $sucursalNominaId
            )
            ->map(fn($empleado) => [
                'empleado_id'     => (int) $empleado['empleadoId'],
                'rfc'             => strtoupper(trim((string) ($empleado['rfc'] ?? ''))),
                'curp'            => strtoupper(trim((string) ($empleado['curp'] ?? ''))),
                'numero_empleado' => trim((string) ($empleado['empleadoNumero'] ?? '')),
            ])
            ->values()
            ->all();
        $empleadosCrol = collect($json['data']['empleados'])
            ->filter(function ($empleado) use ($sucursalNominaId) {
                return is_array($empleado)
                && isset($empleado['sucursalId'])
                && is_numeric($empleado['sucursalId'])
                && (int) $empleado['sucursalId'] === $sucursalNominaId;
            })
            ->map(function ($empleado) {
                return [
                    'empleado_id'      => (int) $empleado['empleadoId'],
                    'numero_empleado'  => $empleado['empleadoNumero'] ?? null,
                    'nombre'           => $empleado['empleadoNombre'] ?? null,
                    'apellido_paterno' => $empleado['empleadoApellidoPaterno'] ?? null,
                    'apellido_materno' => $empleado['empleadoApellidoMaterno'] ?? null,
                    'sucursal_id'      => (int) $empleado['sucursalId'],
                    'grupo_nomina_id'  => $empleado['grupoNominaId'] ?? null,
                    'activo'           => $empleado['activo'] ?? null,
                ];
            })
            ->values()
            ->all();

// Índices de empleados presentes en ambas plataformas.
        $talentSafePorId = collect($empleadosTalentSafe)
            ->keyBy('id');

        $crolPorId = collect($empleadosCrol)
            ->keyBy('empleado_id');

        $vinculados        = [];
        $requierenRevision = $vinculacionesRevision;

// Una vinculación solo es válida si ambos empleados existen.
        foreach ($vinculacionesValidas as $vinculo) {
            $talentSafeId = (int) $vinculo['talentsafe_employee_id'];
            $crolId       = (string) $vinculo['external_employee_id'];

            $empleadoTalentSafe = $talentSafePorId->get($talentSafeId);
            $empleadoCrol       = $crolPorId->get($crolId);

            if (! $empleadoTalentSafe || ! $empleadoCrol) {
                $requierenRevision[] = [
                    'vinculacion' => $vinculo,
                    'motivo'      => 'El empleado vinculado no aparece en uno de los sistemas.',
                ];

                continue;
            }

            $vinculados[] = [
                'vinculacion_id' => $vinculo['id'],
                'talentsafe'     => $empleadoTalentSafe,
                'crol'           => $empleadoCrol,
            ];
        }

// Reservar todos los IDs vinculados, incluso los inconsistentes.
// No proponer altas automáticas para registros con vínculos existentes.
        $idsTalentSafeVinculados = $vinculaciones
            ->filter(fn($v) => is_array($v))
            ->pluck('talentsafe_employee_id')
            ->filter(fn($id) => $id !== null)
            ->map(fn($id) => (string) $id)
            ->all();

        $idsCrolVinculados = $vinculaciones
            ->filter(fn($v) => is_array($v))
            ->pluck('external_employee_id')
            ->filter(fn($id) => $id !== null)
            ->map(fn($id) => (string) $id)
            ->all();

        $soloTalentSafe = collect($empleadosTalentSafe)
            ->reject(fn($empleado) =>
                in_array((string) $empleado['id'], $idsTalentSafeVinculados, true)
            )
            ->values()
            ->all();

        $soloCrol = collect($empleadosCrol)
            ->reject(fn($empleado) =>
                in_array((string) $empleado['empleado_id'], $idsCrolVinculados, true)
            )
            ->values()
            ->all();

        return [
            'portal_id'     => $portalId,
            'cliente'       => [
                'id'                      => (int) $cliente->id,
                'nombre'                  => $cliente->nombre,
                'crol_sucursal_nomina_id' => $sucursalNominaId,
            ],
            'talentsafe'    => [
                'total'     => count($empleadosTalentSafe),
                'empleados' => $empleadosTalentSafe,
            ],
            'crol'          => [
                'total'     => count($empleadosCrol),
                'empleados' => $empleadosCrol,
            ],
            'vinculaciones' => [
                'total'     => count($vinculacionesValidas),
                'empleados' => $vinculacionesValidas,
                'revision'  => [
                    'total'     => count($vinculacionesRevision),
                    'empleados' => $vinculacionesRevision,
                ],
            ],
            'clasificacion' => [
                'vinculados'         => [
                    'total'     => count($vinculados),
                    'empleados' => $vinculados,
                ],
                'solo_talentsafe'    => [
                    'total'     => count($soloTalentSafe),
                    'empleados' => $soloTalentSafe,
                ],
                'solo_crol'          => [
                    'total'     => count($soloCrol),
                    'empleados' => $soloCrol,
                ],
                'requieren_revision' => [
                    'total'     => count($requierenRevision),
                    'registros' => $requierenRevision,
                ],
            ],
        ];
    }
}

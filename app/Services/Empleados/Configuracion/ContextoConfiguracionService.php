<?php
namespace App\Services\Empleados\Configuracion;

use App\Models\Auth\AdministradorAuth;
use App\Services\Auth\AdminClientScopeService;
use App\Services\Auditoria\AuditoriaService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ContextoConfiguracionService
{
    public function __construct(
        private AdminClientScopeService $clientScope,
        private AuditoriaService $auditoria
    ) {}

    public function resolve(Request $request): array
    {
        $data = $request->validate(['id_cliente' => ['required', 'integer', 'min:1']]);
        $admin = $request->user();
        if (!$admin instanceof AdministradorAuth || (int) $admin->id_portal <= 0) {
            throw new AuthorizationException('Token administrativo no válido.');
        }
        $clientId = (int) $data['id_cliente'];
        $authorized = $this->clientScope->authorizeRequestedClients($admin, [$clientId]);
        if (!in_array($clientId, array_map('intval', $authorized), true)) {
            throw new AuthorizationException('Sucursal no autorizada.');
        }
        $portalId = (int) $admin->id_portal;
        $client = DB::connection('portal_main')->table('cliente')
            ->where('id_portal', $portalId)->where('id', $clientId)
            ->select('id', 'nombre')->first();
        if (!$client) {
            throw new AuthorizationException('Sucursal no autorizada.');
        }
        return ['portal' => $portalId, 'client' => $clientId, 'name' => $client->nombre,
            'actor' => (int) $admin->id, 'actor_name' => $admin->nombre];
    }

    public function lockClient(array $ctx): void
    {
        $client = DB::connection('portal_main')->table('cliente')
            ->where('id_portal', $ctx['portal'])->where('id', $ctx['client'])
            ->lockForUpdate()->first(['id']);
        if (!$client) {
            throw new AuthorizationException('Sucursal no autorizada.');
        }
    }

    public function now(): string
    {
        return Carbon::now('America/Mexico_City')->format('Y-m-d H:i:s');
    }

    public function audit(Request $request, array $ctx, string $module, string $entity,
        int $id, string $action, ?array $before, ?array $after, bool $required = false): void
    {
        $event = $this->auditoria->registrar([
            'id_portal' => $ctx['portal'], 'id_cliente' => $ctx['client'],
            'actor_tipo' => 'administrador', 'actor_id' => $ctx['actor'],
            'actor_nombre' => $ctx['actor_name'], 'modulo' => $module,
            'entidad_tipo' => $entity, 'entidad_id' => $id, 'accion' => $action,
            'resultado' => 'exitoso', 'descripcion' => $action,
            'datos_anteriores' => $before, 'datos_nuevos' => $after,
        ], $request);

        if ($required && $event === null) {
            throw new \RuntimeException(
                'No se pudo registrar la auditoria obligatoria.'
            );
        }
    }
}

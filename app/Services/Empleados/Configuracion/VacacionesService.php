<?php
namespace App\Services\Empleados\Configuracion;

use App\Models\VacacionesPolitica;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VacacionesService
{
    public function __construct(private ContextoConfiguracionService $context) {}

    private function query(array $ctx)
    {
        return VacacionesPolitica::query()->where('id_portal', $ctx['portal'])
            ->where('id_cliente', $ctx['client']);
    }

    private function payload(?VacacionesPolitica $policy, array $ctx): array
    {
        return [
            'id' => $policy?->id, 'id_portal' => $ctx['portal'], 'id_cliente' => $ctx['client'],
            'sucursal' => $ctx['name'], 'pais' => $policy?->pais,
            'auto_renewal_enabled' => $policy?->auto_renewal_enabled ?? false,
            'auto_renewal_activated_at' => $policy?->getRawOriginal('auto_renewal_activated_at'),
            'dias_adicionales' => $policy?->dias_adicionales ?? 0,
            'version' => $policy?->version ?? 0,
            'motor_automatico_disponible' => false,
        ];
    }

    public function get(array $ctx): array
    {
        return $this->payload($this->query($ctx)->first(), $ctx);
    }

    public function save(Request $request, array $ctx, array $data): array
    {
        $enabled = (bool) $data['auto_renewal_enabled'];
        $country = isset($data['pais']) ? strtoupper($data['pais']) : null;
        if ($enabled && $country !== 'MX') {
            throw ValidationException::withMessages(['pais' => 'La renovación solo está preparada para la política MX.']);
        }
        return DB::connection('portal_main')->transaction(function () use ($request, $ctx, $data, $enabled, $country) {
            $this->context->lockClient($ctx);
            $policy = $this->query($ctx)->lockForUpdate()->first();
            $old = $this->payload($policy, $ctx);
            if ((int) $data['version'] !== $old['version']) {
                abort(409, 'La política cambió. Recarga antes de guardar.');
            }
            if ($policy && $old['pais'] === $country && $old['auto_renewal_enabled'] === $enabled
                && $old['dias_adicionales'] === (int) $data['dias_adicionales']) {
                return $old;
            }
            $now = $this->context->now();
            $isNew = !$policy;
            $policy ??= new VacacionesPolitica();
            $activation = $old['auto_renewal_activated_at'];
            if ($enabled && !$old['auto_renewal_enabled']) {
                $activation = $now;
            }
            $policy->timestamps = false;
            $policy->forceFill([
                'id_portal' => $ctx['portal'], 'id_cliente' => $ctx['client'], 'pais' => $country,
                'auto_renewal_enabled' => $enabled, 'auto_renewal_activated_at' => $activation,
                'dias_adicionales' => (int) $data['dias_adicionales'],
                'id_usuario_edicion' => $ctx['actor'], 'version' => $old['version'] + 1,
                'updated_at' => $now,
            ]);
            if ($isNew) {
                $policy->forceFill(['id_usuario_creacion' => $ctx['actor'], 'created_at' => $now]);
            }
            $policy->save();
            $new = $this->payload($policy->refresh(), $ctx);
            $this->context->audit($request, $ctx, 'vacaciones', 'vacaciones_politicas',
                (int) $policy->id, $isNew ? 'politica_creada' : 'politica_actualizada',
                $isNew ? null : $old, $new);
            return $new;
        });
    }
}

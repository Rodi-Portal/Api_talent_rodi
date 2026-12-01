<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\DB;

class PortalRegionService
{
    /**
     * Resultados regionales por conexion y administrador.
     * El servicio tiene alcance por peticion.
     */
    private array $countries = [];

    public static function requiresMexico(string $permission): bool
    {
        return str_starts_with($permission, 'empleados.expediente.medica.')
            || str_starts_with($permission, 'exempleados.expediente.medica.')
            || str_starts_with($permission, 'empleados.expediente.bgv_examenes.');
    }

    public function countryForAdministrator(
        int $administratorId,
        string $connection = 'portal_main'
    ): ?string {
        if ($administratorId <= 0) {
            return null;
        }

        if (
            array_key_exists(
                $administratorId,
                $this->countries[$connection] ?? []
            )
        ) {
            return $this->countries[$connection][$administratorId];
        }

        $country = DB::connection($connection)
            ->table('usuarios_portal as u')
            ->join('portal as p', 'p.id', '=', 'u.id_portal')
            ->where('u.id', $administratorId)
            ->where('p.status', 1)
            ->value('p.country_code');

        $this->countries[$connection][$administratorId] =
            in_array($country, ['MX', 'US'], true)
                ? $country
                : null;

        return $this->countries[$connection][$administratorId];
    }
}

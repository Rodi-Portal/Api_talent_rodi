<?php
namespace App\Services\Integrations\Crol;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use JsonException;

class TalentSafeIntegrationsApiClient
{
    public function health(): Response
    {
        return $this->request(
            method: 'GET',
            path: '/api/internal/health',
        );
    }

    public function crolNominaConceptos(int $portalId): Response
    {
        return $this->request(
            method: 'GET',
            path: '/api/internal/crol/nomina/conceptos',
            query: ['portal_id' => $portalId],
        );
    }

    public function crolEmpleadoCatalogosLaborales(int $portalId): Response
    {
        return $this->request(
            method: 'GET',
            path: '/api/internal/crol/empleados/catalogos-laborales',
            query: ['portal_id' => $portalId],
        );
    }

    public function crolRegistrationCatalogs(): Response
    {
        return $this->request(
            method: 'GET',
            path: '/api/internal/crol/catalogos/registro',
        );
    }
    public function crolState(
        int $portalId,
    ): Response {
        return $this->request(
            method: 'GET',
            path: '/api/internal/crol/estado',
            query: [
                'portal_id' => $portalId,
            ],
        );
    }

    public function crolSucursales(
        int $portalId,
    ): Response {
        return $this->request(
            method: 'GET',
            path: '/api/internal/crol/sucursales',
            query: [
                'portal_id' => $portalId,
            ],
        );
    }
    /**
     * @throws JsonException
     */
    public function crolCrearSucursal(
        int $portalId,
        array $payload,
    ): Response {
        $payload['portal_id'] = $portalId;

        return $this->request(
            method: 'POST',
            path: '/api/internal/crol/sucursales',
            json: $payload,
        );
    }
    /**
     * Confirma una sucursal después de guardar
     * su vinculación en TalentSafe.
     *
     * @throws JsonException
     */
    public function crolConfirmarSucursal(
        int $portalId,
        int $clienteId,
        int $operationId,
        int $sucursalId,
    ): Response {
        return $this->request(
            method: 'POST',
            path: '/api/internal/crol/sucursales/confirmar',
            json: [
                'portal_id'    => $portalId,
                'cliente_id'   => $clienteId,
                'operation_id' => $operationId,
                'sucursal_id'  => $sucursalId,
            ],
        );
    }
    /**
     * Consulta el estado de registro de una sucursal.
     * Operación de solo lectura.
     */
    public function crolConsultarOperacionSucursal(
        int $portalId,
        int $clienteId,
    ): Response {
        return $this->request(
            method: 'GET',
            path: '/api/internal/crol/sucursales/operacion',
            query: [
                'portal_id'  => $portalId,
                'cliente_id' => $clienteId,
            ],
        );
    }

    /**
     * @throws JsonException
     */
    public function crolActualizarSucursal(
        int $portalId,
        int $sucursalId,
        array $payload,
    ): Response {
        $payload['portal_id'] = $portalId;

        return $this->request(
            method: 'PUT',
            path: '/api/internal/crol/sucursales/' . $sucursalId,
            json: $payload,
        );
    }
    /**
     * @throws JsonException
     */
    public function crolGruposNomina(
        int $portalId,
    ): Response {
        return $this->request(
            method: 'GET',
            path: '/api/internal/crol/grupos-nomina',
            query: [
                'portal_id' => $portalId,
            ],
        );
    }

    /**
     * @throws JsonException
     */
    public function crolGrupoNominaCatalogos(
        int $portalId,
    ): Response {
        return $this->request(
            method: 'GET',
            path: '/api/internal/crol/grupos-nomina/catalogos',
            query: [
                'portal_id' => $portalId,
            ],
        );
    }

    /**
     * Consulta los centros de costo de nómina CROL.
     *
     * @throws JsonException
     */
    public function crolCentrosCostos(
        int $portalId,
    ): Response {
        return $this->request(
            method: 'GET',
            path: '/api/internal/crol/centros-costos',
            query: [
                'portal_id' => $portalId,
            ],
        );
    }

/**
 * Registra un centro de costo en CROL.
 *
 * @throws JsonException
 */
    public function crolCrearCentroCosto(
        int $portalId,
        array $payload,
    ): Response {
        $payload['portal_id'] = $portalId;

        return $this->request(
            method: 'POST',
            path: '/api/internal/crol/centros-costos',
            json: $payload,
        );
    }

/**
 * Actualiza un centro de costo existente en CROL.
 *
 * @throws JsonException
 */
    public function crolActualizarCentroCosto(
        int $portalId,
        int $centroCostoId,
        array $payload,
    ): Response {
        if ($centroCostoId <= 0) {
            throw new InvalidArgumentException(
                'El identificador del centro de costo no es válido.'
            );
        }

        $payload['portal_id'] = $portalId;

        return $this->request(
            method: 'PUT',
            path: '/api/internal/crol/centros-costos/' . $centroCostoId,
            json: $payload,
        );
    }

    /**
     * Consulta los empleados registrados en CROL.
     *
     * @throws JsonException
     */
    public function crolEmpleados(
        int $portalId,
    ): Response {
        return $this->request(
            method: 'GET',
            path: '/api/internal/crol/empleados',
            query: [
                'portal_id' => $portalId,
            ],
        );
    }

    /**
     * Consulta las vinculaciones confirmadas de empleados.
     *
     * @throws JsonException
     */
    public function crolEmpleadosVinculaciones(
        int $portalId,
        int $clienteId,
    ): Response {
        return $this->request(
            method: 'GET',
            path: '/api/internal/crol/empleados/vinculaciones',
            query: [
                'portal_id' => $portalId,
                'client_id' => $clienteId,
            ],
        );
    }

    /**
     * @throws JsonException
     */
    public function crolCrearGrupoNomina(
        int $portalId,
        int $clientId,
        array $payload,
    ): Response {
        $payload['portal_id'] = $portalId;
        $payload['client_id'] = $clientId;

        return $this->request(
            method: 'POST',
            path: '/api/internal/crol/grupos-nomina',
            json: $payload,
        );
    }

    public function crolObtenerGrupoNomina(
        int $portalId,
        int $clientId,
        int $grupoNominaId,
        int $sucursalNominaId,
    ): Response {
        return $this->request(
            method: 'GET',
            path: '/api/internal/crol/grupos-nomina/' . $grupoNominaId,
            query: [
                'portal_id'   => $portalId,
                'client_id'   => $clientId,
                'sucursal_id' => $sucursalNominaId,
            ],
        );
    }

    public function crolActualizarGrupoNomina(
        int $portalId,
        int $clientId,
        int $grupoNominaId,
        int $sucursalNominaId,
        array $payload,
    ): Response {
        return $this->request(
            method: 'PUT',
            path: '/api/internal/crol/grupos-nomina/' . $grupoNominaId,
            json: array_merge(
                $payload,
                [
                    'portal_id'   => $portalId,
                    'client_id'   => $clientId,
                    'sucursal_id' => $sucursalNominaId,
                ]
            ),
        );
    }

    public function crolOrganization(
        int $portalId,
        array $payload,
    ): Response {
        $payload['portal_id'] = $portalId;

        return $this->request(
            method: 'POST',
            path: '/api/internal/crol/organizacion',
            json: $payload,
        );
    }

    public function crolActualizarFacturacion(
        int $portalId,
        array $payload,
    ): Response {
        $payload['portal_id'] = $portalId;

        return $this->request(
            method: 'PUT',
            path: '/api/internal/crol/organizacion/facturacion',
            json: $payload,
        );
    }

    public function crolCertificate(
        int $portalId,
        string $cerBase64,
        string $keyBase64,
        string $keyPassword,
        bool $active = true,
    ): Response {
        return $this->request(
            method: 'POST',
            path: '/api/internal/crol/certificado',
            json: [
                'portal_id'    => $portalId,
                'cer_base64'   => $cerBase64,
                'key_base64'   => $keyBase64,
                'key_password' => $keyPassword,
                'active'       => $active,
            ],
        );
    }

    /** Ruta interna firmada; solo el servidor decide los valores y referencias. */
    public function crolSincronizarEmpleadoSeguro(
        int $portalId,
        int $clienteId,
        int $empleadoId,
        array $campos,
        array $esperados,
    ): Response {
        return $this->request(
            method: 'POST',
            path: '/api/internal/crol/empleados/sincronizar',
            json: [
                'portal_id' => $portalId,
                'client_id' => $clienteId,
                'talentsafe_employee_id' => $empleadoId,
                'campos' => $campos,
                'esperados' => $esperados,
            ],
        );
    }

    public function request(
        string $method,
        string $path,
        array $query = [],
        ?array $json = null,
    ): Response {
        $baseUrl = rtrim(
            (string) config('talentsafe_integrations.base_url'),
            '/'
        );

        $client = (string) config('talentsafe_integrations.client');
        $secret = (string) config('talentsafe_integrations.secret');

        if ($baseUrl === '' || $client === '' || $secret === '') {
            throw new InvalidArgumentException(
                'La API de integraciones TalentSafe no está configurada.'
            );
        }

        $method = strtoupper($method);
        $path = '/' . ltrim($path, '/');

        if (strpbrk($path, "?#\r\n") !== false) {
            throw new InvalidArgumentException('Ruta interna inválida.');
        }

        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));

        $queryString = http_build_query(
            $query,
            '',
            '&',
            PHP_QUERY_RFC3986
        );

        $body = $json === null
            ? ''
            : json_encode(
                $json,
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES |
                JSON_THROW_ON_ERROR
            );

        $canonical = implode("\n", [
            '2',
            $client,
            $method,
            $path,
            $queryString,
            $timestamp,
            $nonce,
            hash('sha256', $body),
        ]);

        $signature = base64_encode(
            hash_hmac('sha256', $canonical, $secret, true)
        );

        $http = Http::acceptJson()
            ->connectTimeout(10)
            ->timeout(
                (int) config('talentsafe_integrations.timeout', 30)
            )
            ->withOptions(['allow_redirects' => false])
            ->withHeaders([
                'X-TS-Signature-Version' => '2',
                'X-TS-Client' => $client,
                'X-TS-Timestamp' => $timestamp,
                'X-TS-Nonce' => $nonce,
                'X-TS-Signature' => $signature,
            ]);

        if ($body !== '') {
            $http = $http->withBody($body, 'application/json');
        }

        $url = $baseUrl . $path;

        if ($queryString !== '') {
            $url .= '?' . $queryString;
        }

        return $http->send($method, $url);
    }


    /** Consulta lectura puntual para comparar un empleado vinculado, via HMAC. */
    public function crolEmpleadoComparacionBase(int $portalId, int $clienteId, int $talentSafeId): Response
    {
        return $this->request(
            method: 'GET',
            path: '/api/internal/crol/empleados/comparacion-base',
            query: [
                'portal_id' => $portalId,
                'client_id' => $clienteId,
                'talentsafe_employee_id' => $talentSafeId,
            ],
        );
    }
}

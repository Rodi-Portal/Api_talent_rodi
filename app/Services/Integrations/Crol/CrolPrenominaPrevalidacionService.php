<?php

declare(strict_types=1);

namespace App\Services\Integrations\Crol;

use App\Models\Auth\AdministradorAuth;
use App\Models\Empleado;
use App\Services\Auth\AdminClientScopeService;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;

/** Primera etapa de lectura. No autoriza envios ni certifica timbrado. */
final class CrolPrenominaPrevalidacionService
{
    public function __construct(
        private AdminClientScopeService $clientScope,
        private PortalCrolContextService $portalContext,
        private TalentSafeIntegrationsApiClient $integraciones,
    ) {}

    public function validar(AdministradorAuth $admin, int $periodoId): array
    {
        return $this->evaluarPeriodo($admin, $periodoId, false);
    }

    /** Vista previa interna. No habilita el envío aunque todos los conceptos coincidan. */
    public function preparar(AdministradorAuth $admin, int $periodoId): array
    {
        return $this->evaluarPeriodo($admin, $periodoId, true);
    }

    /** Identidades de conciliación de uso interno; no exponer este resultado por HTTP. */
    public function prepararRevision(AdministradorAuth $admin, int $periodoId): array
    {
        return $this->evaluarPeriodo($admin, $periodoId, true, true);
    }

    private function evaluarPeriodo(AdministradorAuth $admin, int $periodoId, bool $preparar, bool $revision = false): array
    {
        $portalId = (int) $admin->id_portal;
        abort_unless($portalId > 0 && (int) $admin->status === 1 && (int) $admin->eliminado === 0, 403);
        $db = DB::connection('portal_main');
        $periodo = $db->table('periodos_nomina')->where('id_portal', $portalId)->where('id', $periodoId)->first();
        abort_if(!$periodo, 404, 'Periodo no encontrado.');
        $clienteId = (int) $periodo->id_cliente;
        abort_if($clienteId <= 0, 422, 'Selecciona un periodo de un cliente específico.');
        $autorizados = $this->clientScope->authorizeRequestedClients($admin, [$clienteId]);
        if ($revision) {
            abort_unless(count($autorizados) === 1 && (int) $autorizados[0] === $clienteId, 403);
        }
        abort_unless($periodo->estatus === 'pendiente', 409, 'El periodo no está pendiente.');
        // La primera prueba solo admite quincenas ordinarias completas.
        abort_unless((string) $periodo->periodicidad_objetivo === '04' && $periodo->tipo_nomina === 'ordinaria', 422,
            'La prevalidación inicial admite únicamente nómina ordinaria quincenal.');
        $inicio = CrolEmpleadoFecha::dia($periodo->fecha_inicio);
        $fin = CrolEmpleadoFecha::dia($periodo->fecha_fin);
        abort_if($inicio === null || $fin === null, 422, 'Revisa las fechas del periodo.');
        $fecha = new \DateTimeImmutable($inicio);
        $dia = (int) $fecha->format('j');
        $numero = ((int) $fecha->format('n') - 1) * 2 + ($dia === 1 ? 1 : 2);
        $finEsperado = $fecha->format('Y-m-').($dia === 1 ? '15' : $fecha->format('t'));
        abort_unless(in_array($dia, [1, 16], true) && $fin === $finEsperado && json_decode((string) $periodo->periodo_num, true) === [$numero], 422,
            'Revisa las fechas y el número de quincena del periodo.');

        $filas = $db->table('pre_nomina_empleados')->where('id_periodo_nomina', $periodoId)
            ->orderBy('id_empleado')->get($preparar ? ['*'] : ['id_empleado', 'sueldo_base']);
        abort_if($filas->isEmpty(), 422, 'Guarda la prenómina antes de validarla.');
        $ids = $filas->pluck('id_empleado')->map(fn ($id) => (int) $id);
        abort_unless($ids->unique()->count() === $ids->count(), 409, 'Existen registros duplicados en la prenómina.');
        $empleados = Empleado::query()->with(['laborales', 'domicilioEmpleado'])
            ->where('id_portal', $portalId)->where('id_cliente', $clienteId)->whereIn('id', $ids->all())->get()->keyBy('id');
        abort_unless($empleados->count() === $ids->count(), 403, 'La prenómina contiene empleados fuera del cliente autorizado.');
        $this->portalContext->obtener($portalId);

        // No se mantiene una transaccion ni bloqueo durante las consultas remotas.
        $v = $this->datos($this->integraciones->crolEmpleadosVinculaciones($portalId, $clienteId), 'vinculaciones');
        $c = $this->datos($this->integraciones->crolEmpleados($portalId), 'empleados');
        $g = $this->datos($this->integraciones->crolGruposNomina($portalId), 'grupos');
        abort_unless((int) ($v['portal_id'] ?? 0) === $portalId && (int) ($v['client_id'] ?? 0) === $clienteId
            && (int) ($v['connection_id'] ?? 0) > 0
            && (string) $v['connection_id'] === (string) ($c['connection_id'] ?? '')
            && (string) $v['connection_id'] === (string) ($g['connection_id'] ?? '')
            && (string) ($c['organization_id'] ?? '') !== ''
            && (string) $c['organization_id'] === (string) ($g['organization_id'] ?? ''), 502,
            'No fue posible verificar la conexión de CROL.');

        if ($revision) {
            abort_unless(filter_var($c['organization_id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) !== false, 502, 'No fue posible verificar la organización de CROL.');
        }
        $indice = [];
        if ($preparar) {
            $catalogo = $this->datos($this->integraciones->crolNominaConceptos($portalId), 'conceptos');
            abort_unless((string) ($catalogo['connection_id'] ?? '') === (string) $v['connection_id']
                && (string) ($catalogo['organization_id'] ?? '') === (string) $c['organization_id'], 502,
                'El catálogo de conceptos no pertenece a la conexión de CROL.');
            $indice = CrolPrenominaConceptosMapper::indexar($catalogo['conceptos']);
        }

        $vinculos = collect($v['vinculaciones'])->groupBy('talentsafe_employee_id');
        $externos = collect($c['empleados'])->groupBy('empleadoId');
        $grupos = collect($g['grupos'])->groupBy('grupoNominaId');
        $usos = collect($v['vinculaciones'])->countBy('external_employee_id');
        $resultados = [];
        foreach ($filas as $fila) {
            $empleado = $empleados->get($fila->id_empleado);
            $links = $vinculos->get($empleado->id, collect());
            $link = $links->count() === 1 ? $links->first() : null;
            $externoId = $link['external_employee_id'] ?? null;
            $matches = $externoId !== null ? $externos->get($externoId, collect()) : collect();
            $remoto = $matches->count() === 1 ? $matches->first() : null;
            $groupMatches = $remoto !== null ? $grupos->get($remoto['grupoNominaId'] ?? '', collect()) : collect();
            $grupo = $groupMatches->count() === 1 ? $groupMatches->first() : null;
            $local = CrolEmpleadoCamposNomina::valores($empleado);
            $local['periodicidad'] = $empleado->laborales?->periodicidad_pago_sat;
            $local['sueldo_base'] = $fila->sueldo_base;
            $errores = self::evaluar($local, $link, $remoto, $grupo, $clienteId, $externoId !== null && $usos->get($externoId, 0) === 1, $fin);
            $economicos = $preparar && $errores === []
                ? CrolPrenominaConceptosMapper::preparar((array) $fila, $remoto, $indice) : null;
            if ($economicos !== null) $errores = array_merge($errores, $economicos['errores']);
            $resultado = [
                'empleado_id' => (int) $empleado->id,
                'numero_empleado' => $empleado->id_empleado,
                'estado' => $errores === [] ? 'prevalidado' : 'requiere_atencion',
                'errores' => $errores,
            ];
            if ($preparar && $economicos !== null) {
                $resultado['conceptos_propuestos'] = $economicos['conceptos_propuestos'];
                $resultado['total_propuesto'] = $economicos['total_propuesto'];
                $resultado['total_guardado'] = $fila->sueldo_total_t;
            }
            if ($revision) {
                $resultado['nombre'] = trim(implode(' ', array_map(static fn ($v) => (string) $v, [
                    $local['nombre'] ?? '', $local['apellidoPaterno'] ?? '', $local['apellidoMaterno'] ?? '',
                ])));
                $resultado['total_guardado'] = $fila->sueldo_total_t;
                $idRemoto = filter_var($externoId, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
                $resultado['_externo_id'] = $link && $remoto !== null && $usos->get($externoId, 0) === 1 && $idRemoto !== false
                    ? $idRemoto : null;
                $resultado['_grupo_id'] = $grupo ? (int) ($grupo['grupoNominaId'] ?? 0) : null;
            }
            $resultados[] = $resultado;
        }
        $validos = count(array_filter($resultados, fn ($r) => $r['estado'] === 'prevalidado'));
        return [
            'periodo_id' => $periodoId, 'cliente_id' => $clienteId, 'ano' => (int) $fecha->format('Y'), 'periodo' => $numero,
            'envio_habilitado' => false,
            'resumen' => ['total' => count($resultados), 'prevalidados' => $validos, 'requieren_atencion' => count($resultados) - $validos],
            'empleados' => $resultados,
        ] + ($revision ? ['_portal_id' => $portalId, '_connection_id' => (int) $v['connection_id'], '_organization_id' => (int) $c['organization_id'], '_tipo_nomina_id' => 1] : []);
    }

    private function datos(Response $response, string $clave): array
    {
        $data = $response->json('data');
        abort_unless($response->successful() && $response->json('status') === true && is_array($data)
            && is_array($data[$clave] ?? null) && array_is_list($data[$clave]), 502, 'No fue posible verificar los datos de CROL.');
        foreach ($data[$clave] as $item) {
            abort_unless(is_array($item), 502, 'CROL devolvió datos inválidos.');
        }
        return $data;
    }

    /** Reglas iniciales, sin devolver RFC, CURP, NSS ni salarios al navegador. */
    private static function evaluar(array $local, ?array $link, ?array $remoto, ?array $grupo, int $clienteId, bool $vinculoUnico, string $fin): array
    {
        $errores = [];
        $add = static function (string $campo, string $mensaje) use (&$errores): void { $errores[] = ['campo' => $campo, 'mensaje' => $mensaje]; };
        if ($local['activo'] !== true) $add('activo', 'Revisa el estado del empleado en TalentSafe.');
        if ((string) $local['periodicidad'] !== '04') $add('periodicidad', 'Revisa la periodicidad en Datos laborales.');
        if (!self::positivo($local['sueldo_base'])) $add('sueldo_base', 'Revisa el sueldo guardado en la prenómina.');
        if (!$link || !$vinculoUnico || !$remoto) {
            $add('vinculacion', 'Revisa la vinculación del empleado con CROL.');
            return $errores;
        }
        if (($remoto['activo'] ?? null) !== true) $add('activo_crol', 'El empleado no está activo en CROL.');
        $normalizar = static function ($v): string {
            $texto = is_scalar($v) ? trim(preg_replace('/\s+/u', ' ', (string) $v) ?? '') : '';
            return function_exists('mb_strtoupper') ? mb_strtoupper($texto, 'UTF-8') : strtoupper($texto);
        };
        foreach (['empleadoNumero' => 'empleadoNumero', 'nombre' => 'empleadoNombre', 'apellidoPaterno' => 'empleadoApellidoPaterno', 'apellidoMaterno' => 'empleadoApellidoMaterno', 'RFC' => 'rfc', 'CURP' => 'curp', 'codigoPostal' => 'codigoPostalId', 'tipoContrato' => 'tipoContratoClave'] as $a => $b) {
            $x = $normalizar($local[$a] ?? null); $y = $normalizar($remoto[$b] ?? null);
            if ($x !== $y || ($x === '' && $a !== 'apellidoMaterno')) $add($a, 'Revisa y sincroniza este dato del empleado.');
        }
        foreach (['rfc' => '/^[A-ZÑ&]{4}[0-9]{6}[A-Z0-9]{3}$/uD', 'curp' => '/^[A-Z]{4}[0-9]{6}[HM][A-Z]{5}[A-Z0-9][0-9]$/D', 'codigoPostalId' => '/^[0-9]{5}$/D'] as $campo => $patron) {
            if (!preg_match($patron, $normalizar($remoto[$campo] ?? null))) $add($campo, 'Revisa el formato de este dato fiscal en CROL.');
        }
        $nss = CrolEmpleadoCamposNomina::normalizarNss($local['seguroSocial'] ?? null);
        if ($nss === null || $nss !== CrolEmpleadoCamposNomina::normalizarNss($remoto['numeroSeguroSocial'] ?? null)) $add('nss', 'Revisa y sincroniza el NSS.');
        foreach (['salarioDiario', 'salarioMensual'] as $campo) {
            $a = $local[$campo] ?? null; $b = $remoto[$campo] ?? null;
            if (!self::positivo($a) || !self::positivo($b) || number_format((float)$a, 2, '.', '') !== number_format((float)$b, 2, '.', '')) $add($campo, 'Sincroniza el salario desde Datos laborales.');
        }
        // Esta etapa admite exclusivamente quincenas ordinarias completas de 15 días.
        // El salario actual puede estar sincronizado y aun así diferir del importe histórico.
        if (self::positivo($local['sueldo_base']) && self::positivo($local['salarioDiario'] ?? null)
            && !self::sueldoQuincenalCoincide($local['sueldo_base'], $local['salarioDiario'])) {
            $add('sueldo_base', 'El sueldo guardado no coincide con el salario actual. Revisa qué salario corresponde a esta quincena.');
        }
        $alta = CrolEmpleadoFecha::dia($remoto['empleadoFechaAlta'] ?? null);
        if ($alta === null || $alta > $fin || !CrolEmpleadoFecha::equivalentes($local['fechaAlta'] ?? null, $alta)) $add('fechaAlta', 'Revisa y sincroniza la fecha de ingreso.');
        foreach (['salarioBaseCotizacion', 'tipoContratoId', 'tipoRegimenId', 'tipoJornadaId', 'metodoPagoId'] as $campo) {
            if (!self::positivo($remoto[$campo] ?? null)) $add($campo, 'Revisa este dato laboral en CROL.');
        }
        if (!preg_match('/^(0[1-9]|10|99)$/D', (string) ($remoto['tipoContratoClave'] ?? ''))) $add('tipoContratoClave', 'Revisa el contrato SAT.');
        if (!preg_match('/^[0-9]{2}$/D', (string) ($remoto['tipoRegimenClave'] ?? ''))) $add('tipoRegimenClave', 'Revisa el régimen SAT.');
        $sucursal = (string) ($remoto['sucursalId'] ?? '');
        if (!self::positivo($sucursal) || $sucursal !== (string) ($link['external_payroll_branch_id'] ?? '')) $add('sucursal', 'Revisa la sucursal vinculada con CROL.');
        if (!$grupo || !in_array($grupo['activo'] ?? null, [true, 1, '1'], true) || (int) ($grupo['client_id'] ?? 0) !== $clienteId
            || !self::positivo($grupo['mapping_id'] ?? null) || (string) ($grupo['sucursalId'] ?? '') !== $sucursal
            || (int) ($grupo['idPeriodicidad'] ?? 0) !== 4 || (int) ($grupo['idTipoNomina'] ?? 0) !== 1 || (int) ($remoto['tipoNominaId'] ?? 0) !== 1) {
            $add('grupo_nomina', 'Revisa el grupo de nómina ordinaria quincenal vinculado al cliente.');
        }
        return $errores;
    }

    private static function sueldoQuincenalCoincide(mixed $base, mixed $diario): bool
    {
        return self::positivo($base) && self::positivo($diario)
            && round((float) $base, 2) === round((float) $diario * 15, 2);
    }

    private static function positivo(mixed $v): bool
    {
        return is_numeric($v) && is_finite((float) $v) && (float) $v > 0;
    }
}

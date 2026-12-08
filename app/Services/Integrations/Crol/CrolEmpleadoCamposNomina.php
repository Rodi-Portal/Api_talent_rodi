<?php

declare(strict_types=1);

namespace App\Services\Integrations\Crol;

use App\Models\Empleado;

/**
 * Politica de negocio TalentSafe. No sustituye el contrato PATCH ni su lista
 * de seguridad en la API de integraciones. No certifica requisitos de timbrado.
 * Para habilitar escritura nueva: verificar origen, GET/PATCH, catalogos,
 * validacion, autorizacion remota y pruebas. No activar solo por existir en OpenAPI.
 */
final class CrolEmpleadoCamposNomina
{
    // PATCH => [seccion, clave publica comparacion, etiqueta, GET, tipo, sync, obligatorioAlta, alta opcional]
    // alta => [campo publico de validacion, seccion, regla, mensaje]
    private const DIRECTOS = [
        'empleadoNumero' => ['Identificacion', 'empleadoNumero', 'Numero de empleado', 'empleadoNumero', 'codigo', false, true, 'alta' => ['id_empleado', 'datos_generales', 'entero', 'Configura un número de empleado entero positivo.']],
        'nombre' => ['Identificacion', 'nombre', 'Nombre', 'empleadoNombre', 'texto', true, true, 'alta' => ['nombre', 'datos_generales', 'texto', 'Configura el nombre.']],
        'apellidoPaterno' => ['Identificacion', 'apellidoPaterno', 'Apellido paterno', 'empleadoApellidoPaterno', 'texto', true, true, 'alta' => ['paterno', 'datos_generales', 'texto', 'Configura el apellido paterno.']],
        'apellidoMaterno' => ['Identificacion', 'apellidoMaterno', 'Apellido materno', 'empleadoApellidoMaterno', 'texto', true, false, 'alta' => ['materno', 'datos_generales', 'texto', 'Configura el apellido materno.']],
        'RFC' => ['Identificacion', 'rfc', 'RFC', 'rfc', 'rfc', true, true, 'alta' => ['rfc', 'datos_generales', 'mayusculas', 'Configura el RFC.']],
        'CURP' => ['Identificacion', 'curp', 'CURP', 'curp', 'curp', true, true, 'alta' => ['curp', 'datos_generales', 'mayusculas', 'Configura la CURP.']],
        'seguroSocial' => ['Identificacion', 'nss', 'NSS', 'numeroSeguroSocial', 'nss', true, true, 'alta' => ['nss', 'datos_generales', 'nss', 'Configura un NSS de 11 dígitos.']],
        'codigoPostal' => ['Domicilio', 'codigoPostal', 'Codigo postal', 'codigoPostalId', 'codigo', false, true, 'alta' => ['cp', 'domicilio', 'cp', 'Configura un código postal de cinco dígitos.']],
        'salarioMensual' => ['Nomina', 'salarioMensual', 'Salario mensual', 'salarioMensual', 'importe', true, true, 'alta' => ['sueldo', 'datos_laborales', 'importe', 'Configura un sueldo diario o mensual válido.']],
        'salarioDiario' => ['Nomina', 'salarioDiario', 'Salario diario', 'salarioDiario', 'importe', true, false, 'alta' => ['sueldo_diario', 'datos_laborales', 'importe', 'Configura el sueldo diario.']],
        'tipoContrato' => ['Laboral', 'tipoContrato', 'Contrato SAT', 'tipoContratoClave', 'sat', true, true, 'alta' => ['tipo_contrato_sat', 'datos_laborales', 'contrato_sat', 'Configura el tipo de contrato SAT válido.']],
        'activo' => ['Laboral', 'activo', 'Estado activo', 'activo', 'booleano', false, false],
        'fechaAlta' => ['Laboral', 'fechaAlta', 'Fecha de alta', 'empleadoFechaAlta', 'fecha', true, false, 'alta' => ['fecha_ingreso', 'datos_generales', 'fecha', 'Configura una fecha de ingreso valida.']],
        'tipoJornada' => ['Laboral', 'tipoJornada', 'Jornada SAT', 'tipoJornadaId', 'jornada', true, true],
        'horas' => ['Laboral', 'horas', 'Horas de jornada', 'horas', 'horas', true, false, 'alta' => ['horas_dia', 'datos_laborales', 'horas', 'Configura horas diarias mayores a cero y hasta 24.']],
        'fechaNacimiento' => ['Identificacion', 'fechaNacimiento', 'Fecha de nacimiento', 'empleadoFechaNacimiento', 'fecha', true, false, 'alta' => ['fecha_nacimiento', 'datos_generales', 'fecha', 'Configura una fecha de nacimiento valida.']],
    ];

    private const GESTIONADOS_CROL = [
        ['tipoRegimen', 'Regimen de nomina', 'Valor efectivo definido por CROL/grupo; no comparar con el SAT individual.', 'tipoRegimenDescripcion'],
        ['grupoNomina', 'Grupo de nomina', 'Grupo asignado en CROL; nunca usar grupo de nomina TalentSafe.', 'grupoNomina'],
        ['centroCosto', 'Centro de costo', 'Valor heredado o asignado desde el grupo de nomina CROL.', 'centroCostoNombre'],
        ['metodoPago', 'Metodo de pago', 'Seleccionado del catalogo CROL para este registro.', 'metodoPagoId'],
    ];

    private const PENDIENTES_CATALOGO = [
        // Puesto se conserva solo para el alta; no requiere homologacion PATCH.
    ];

    // Campos utilizados para alta cuya equivalencia GET/PATCH aun no se habilita.
    private const ALTA_ADICIONAL = [
        'puesto' => ['requerido' => true, 'regla' => ['puesto', 'datos_laborales', 'texto', 'Configura el puesto.']],
        'tipoJornada' => ['requerido' => true, 'regla' => ['tipo_jornada_sat', 'datos_laborales', 'jornada_sat', 'Configura el tipo de jornada SAT válido.']],
    ];

    /** Validar clave SAT e ID remoto antes de permitir una propuesta de contrato. */
    public static function contratoComparable(mixed $local, array $crol, array $catalogos): bool
    {
        $mapa = $catalogos['contratos'] ?? null;
        if (!is_array($mapa) || !is_string($local) || !preg_match('/^(0[1-9]|10|99)$/D', $local)
            || !isset($mapa[$local]) || !is_int($mapa[$local]) || $mapa[$local] <= 0
            || !array_key_exists('tipoContratoClave', $crol) || !array_key_exists('tipoContratoId', $crol)) return false;
        $clave = $crol['tipoContratoClave']; $id = $crol['tipoContratoId'];
        if (($clave === null || $clave === '') && ($id === null || $id === 0 || $id === '0')) return true;
        return is_string($clave) && isset($mapa[$clave]) && is_int($mapa[$clave]) && $mapa[$clave] > 0
            && (is_int($id) || is_string($id)) && (string)$id === (string)$mapa[$clave];
    }

    public static function jornadaComparable(mixed $local, array $crol, array $catalogos): bool
    {
        $mapa = $catalogos['jornadas'] ?? null;
        if (!is_array($mapa) || !is_string($local) || !preg_match('/^(0[1-8]|99)$/D', $local)
            || !isset($mapa[$local]) || !is_int($mapa[$local]) || $mapa[$local] <= 0
            || !array_key_exists('tipoJornadaId', $crol)) return false;
        $id = $crol['tipoJornadaId'];
        if ($id === null || $id === '' || $id === 0 || $id === '0') return true;
        if (!is_int($id) && !is_string($id)) return false;
        return count(array_filter($mapa, static fn ($v) => is_int($v) && $v > 0 && (string)$v === (string)$id)) === 1;
    }

    public static function directos(): array
    {
        return self::DIRECTOS;
    }

    public static function sincronizables(): array
    {
        return array_filter(self::DIRECTOS, static fn (array $campo): bool => $campo[5]);
    }

    public static function gestionadosCrol(): array
    {
        return self::GESTIONADOS_CROL;
    }

    public static function pendientesCatalogo(): array
    {
        return self::PENDIENTES_CATALOGO;
    }

    public static function pendientesMapeo(): array
    {
        // Solo equivalencias que requieren trabajo. Los valores propios de
        // CROL no se presentan como campos pendientes de sincronizacion.
        return array_merge(
            array_keys(array_filter(self::DIRECTOS, static fn (array $campo): bool => !$campo[5] && $campo[1] !== 'activo')),
            array_column(self::PENDIENTES_CATALOGO, 0),
        );
    }

    public static function valores(Empleado $empleado): array
    {
        $laboral = $empleado->laborales;
        $domicilio = $empleado->domicilioEmpleado;
        $mensual = $laboral?->sueldo_mes;
        $diario = $laboral?->sueldo_diario;
        $mensualCalculado = is_numeric($mensual) && (float) $mensual > 0
            ? (float) $mensual
            : (is_numeric($diario) && (float) $diario > 0 ? round((float) $diario * 30, 2) : null);

        return [
            'empleadoNumero' => $empleado->id_empleado,
            'nombre' => $empleado->nombre,
            'apellidoPaterno' => $empleado->paterno,
            'apellidoMaterno' => $empleado->materno,
            'RFC' => $empleado->rfc,
            'CURP' => $empleado->curp,
            'seguroSocial' => $empleado->nss,
            'codigoPostal' => $domicilio?->cp,
            'salarioMensual' => $mensualCalculado,
            'salarioDiario' => $diario,
            'tipoContrato' => $laboral?->tipo_contrato_sat,
            'activo' => (int) $empleado->status === 1 && (int) $empleado->eliminado === 0,
            'fechaAlta' => $empleado->fecha_ingreso ?? null,
            'fechaNacimiento' => $empleado->fecha_nacimiento ?? null,
            'puesto' => $empleado->puesto ?? null,
            'tipoJornada' => $laboral?->tipo_jornada_sat ?? null,
            'horas' => $laboral?->horas_dia ?? null,
        ];
    }

    /** Reglas locales de alta existentes; no certifican aptitud fiscal ni habilitan PATCH. */
    public static function reglasAltaLocal(): array
    {
        $reglas = [];
        foreach (self::DIRECTOS as $campo => $definicion) {
            if (isset($definicion['alta'])) {
                $reglas[$campo] = [
                    'requerido' => $definicion[6],
                    'regla' => $definicion['alta'],
                ];
            }
        }
        return array_merge($reglas, self::ALTA_ADICIONAL);
    }

    /** Devuelve datos normalizados de alta y errores sin incluir los valores en los mensajes. */
    public static function prepararAltaLocal(Empleado $empleado): array
    {
        $valores = self::valores($empleado);
        $datos = [];
        $errores = [];
        foreach (self::reglasAltaLocal() as $campo => $definicion) {
            [$clave, $seccion, $regla, $mensaje] = $definicion['regla'];
            $valor = self::normalizarAlta($valores[$campo] ?? null, $regla);
            if ($valor === null) {
                if ($definicion['requerido'] || (in_array($regla, ['fecha','horas'], true) && ($valores[$campo] ?? null) !== null && $valores[$campo] !== '')) {
                    $errores[] = ['campo' => $clave, 'mensaje' => $mensaje, 'seccion' => $seccion];
                } elseif ($campo === 'apellidoMaterno') {
                    // Conservar el contrato del payload anterior para el apellido opcional.
                    $datos[$campo] = '';
                }
                continue;
            }
            $datos[$campo] = $valor;
        }
        return ['datos' => $datos, 'errores' => $errores];
    }

    public static function numeroEmpleadoAlta(mixed $valor): ?int
    {
        return self::normalizarAlta($valor, 'entero');
    }

    public static function horasValidas(mixed $valor, bool $permitirCero = false): bool
    {
        return (is_int($valor) || is_float($valor) || is_string($valor))
            && preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', (string)$valor)
            && is_finite((float)$valor) && (float)$valor <= 24
            && ($permitirCero ? (float)$valor >= 0 : (float)$valor >= 0.01);
    }

    public static function normalizarNss(mixed $valor): ?string
    {
        if (!is_string($valor) && !is_int($valor)) return null;
        $nss = preg_replace('/[ \t-]+/', '', (string)$valor);
        return is_string($nss) && preg_match('/^[0-9]{11}$/D', $nss) === 1 ? $nss : null;
    }

    private static function normalizarAlta(mixed $valor, string $regla): int|string|null
    {
        if ($regla === 'fecha') return CrolEmpleadoFecha::payload($valor);
        if ($regla === 'nss') return self::normalizarNss($valor);
        if (!is_string($valor) && !is_int($valor) && !is_float($valor)) {
            return null;
        }
        $texto = trim((string) $valor);
        if ($texto === '') {
            return null;
        }
        return match ($regla) {
            'entero' => preg_match('/^[0-9]+$/D', $texto) && (float) $texto >= 1 && (float) $texto <= 2147483647
                ? (int) $texto : null,
            'contrato_sat' => is_string($valor) && preg_match('/^(0[1-9]|10|99)$/D', $texto) ? $texto : null,
            'jornada_sat' => is_string($valor) && preg_match('/^(0[1-8]|99)$/D', $texto) ? $texto : null,
            'horas' => self::horasValidas($valor) ? (string)(float)$valor : null,
            'cp' => preg_match('/^[0-9]{5}$/D', $texto) ? $texto : null,
            'importe' => is_numeric($valor) && is_finite((float) $valor) && (float) $valor > 0
                ? number_format((float) $valor, 2, '.', '') : null,
            'mayusculas' => strtoupper($texto),
            'texto' => $texto,
            default => throw new \LogicException('Regla de alta CROL desconocida.'),
        };
    }
}

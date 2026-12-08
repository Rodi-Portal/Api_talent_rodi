<?php

declare(strict_types=1);

namespace App\Services\Integrations\Crol;

use App\Models\Empleado;
use DateTimeImmutable;
use DateTimeZone;

/** Lectura solamente: las diferencias no conceden permiso de escritura. */
final class CrolEmpleadoComparadorService
{
    public function comparar(Empleado $empleado, array $crol, array $catalogos = []): array
    {
        $valores = CrolEmpleadoCamposNomina::valores($empleado);
        $campos = CrolEmpleadoCamposNomina::directos();
        $laboral = $empleado->laborales;
        // Campos observables, sin ampliar la lista autorizada de PATCH.
        $adicionales = [
            'fechaBaja' => ['Laboral', 'fechaBaja', 'Fecha de baja', 'empleadoFechaBaja', 'fecha', false, false],
            'puesto' => ['Laboral', 'puesto', 'Puesto', 'puestoNombre', 'pendiente', false, false],
            'departamento' => ['Laboral', 'departamento', 'Departamento', 'departamentoNombre', 'pendiente', false, false],
        ];
        $campos += $adicionales;
        $valores += [
            'fechaBaja' => $empleado->fecha_salida ?? null,
            'departamento' => $empleado->departamento ?? null,
        ];
        $diferencias = $noComparables = $filas = [];
        $coincidencias = $sinDatos = $faltantesCrol = $faltantesTs = 0;
        foreach ($campos as $campo => [$seccion, $clave, $etiqueta, $claveCrol, $tipo, $autorizado]) {
            $talent = $valores[$campo] ?? null;
            if ($campo === 'salarioDiario') $talent = is_numeric($talent) && (float) $talent > 0 ? (float) $talent : null;
            $presente = array_key_exists($claveCrol, $crol);
            $remoto = $crol[$claveCrol] ?? null;
            $a = $this->normalizar($talent, $tipo);
            $b = $this->normalizar($remoto, $tipo);
            $motivo = $autorizado ? null : 'Campo no habilitado para sincronizacion.';
            $localVisible = $tipo === 'fecha' ? ($a ?? $talent) : $talent;
            $remotoVisible = $tipo === 'fecha' ? ($b ?? $remoto) : $remoto;
            $equivalencia = true;
            if ($campo === 'tipoContrato') {
                $autorizado = $autorizado && CrolEmpleadoCamposNomina::contratoComparable($talent, $crol, $catalogos);
                $motivo = $autorizado ? null : 'Contrato SAT o referencia CROL sin equivalencia verificada para escritura.';
            }
            if ($tipo === 'jornada') {
                $mapa = is_array($catalogos['jornadas'] ?? null) ? $catalogos['jornadas'] : [];
                $a = $this->normalizar($talent, 'sat');
                $claves = [];
                foreach ($mapa as $sat => $id) {
                    if ($b !== null && (string) $id === (string) $remoto) $claves[] = (string) $sat;
                }
                $b = count($claves) === 1 ? $claves[0] : null;
                $equivalencia = $mapa !== [] && ($a === null || isset($mapa[$a])) && ($this->vacio($remoto) || $b !== null);
                $localVisible = $a === null ? $talent : $this->jornada($a);
                $remotoVisible = $b === null ? $remoto : $this->jornada($b) . ' (ID ' . $remoto . ')';
                $autorizado = $autorizado && CrolEmpleadoCamposNomina::jornadaComparable($talent, $crol, $catalogos);
                if ($remoto === 0 || $remoto === '0') { $remoto = null; $remotoVisible = null; $equivalencia = $autorizado; }
                $motivo = $autorizado ? null : 'Jornada sin equivalencia unica o catalogo no disponible.';
            }
            if ($tipo === 'nss') {
                $localVisible = $a ?? $talent;
                $remotoVisible = $b ?? $remoto;
                if ((!$this->vacio($talent) && $a === null) || (!$this->vacio($remoto) && $b === null)) {
                    $equivalencia = false; $autorizado = false;
                    $motivo = 'Revisa el NSS: debe contener 11 dígitos.';
                }
            }
            if ($tipo === 'horas' && ((!$this->vacio($talent) && !CrolEmpleadoCamposNomina::horasValidas($talent)) || (!$this->vacio($remoto) && !CrolEmpleadoCamposNomina::horasValidas($remoto, true)))) {
                $equivalencia = false; $autorizado = false;
                $motivo = 'Horas fuera de rango o invalidas; revisar antes de enviar.';
            }
            if ($tipo === 'pendiente') {
                $equivalencia = false;
                $motivo = $campo === 'horas' ? 'Confirmar unidad de horas CROL antes de comparar o enviar.' : 'Requiere equivalencia de catalogo CROL antes de enviar.';
            }
            if ($tipo === 'fecha' && ((!$this->vacio($talent) && $a === null) || (!$this->vacio($remoto) && $b === null))) {
                $equivalencia = false;
                $motivo = 'Fecha no valida o formato no reconocido.';
            }
            if (in_array($campo, ['puesto','departamento'], true)) {
                $estado = 'informativo';
                $motivo = match ($campo) { 'puesto' => 'Solo requerido en el alta CROL; no se sincroniza por PATCH.', 'departamento' => 'Fuera del alcance de timbrado.', default => 'Solo lectura; unidad y necesidad de escritura por confirmar.' };
            } elseif (!$presente) {
                $estado = 'sin_equivalencia';
                $motivo = 'CROL no devolvio el campo; no se presume que este vacio.';
            } elseif (in_array($tipo, ['horas','nss'], true) && !$equivalencia) {
                $estado = 'sin_equivalencia';
            } elseif ($this->vacio($talent) && $this->vacio($remoto)) {
                $estado = 'sin_datos'; ++$sinDatos;
            } elseif ($this->vacio($remoto)) {
                $estado = 'faltante_crol'; ++$faltantesCrol;
            } elseif ($this->vacio($talent)) {
                $estado = 'faltante_talentsafe'; ++$faltantesTs;
            } elseif (!$equivalencia || $a === null || $b === null) {
                $estado = 'sin_equivalencia';
            } elseif ($a === $b) {
                $estado = 'coincidente'; ++$coincidencias;
            } else {
                $estado = 'diferente';
            }
            $fila = ['seccion'=>$seccion, 'campo'=>$clave, 'etiqueta'=>$etiqueta,
                'campo_crol'=>$claveCrol, 'valor_crol'=>$remotoVisible, 'valor_talentsafe'=>$localVisible,
                'estado'=>$estado, 'escritura_habilitada'=>$autorizado && $presente && !$this->vacio($talent) && ($tipo !== 'fecha' || $equivalencia), 'motivo'=>$motivo];
            $filas[$claveCrol] = $fila;
            if (in_array($estado, ['faltante_crol','faltante_talentsafe','diferente'], true)) $diferencias[] = $fila;
            if ($estado === 'sin_equivalencia' || (!$equivalencia && !in_array($estado,['sin_datos','faltante_talentsafe','informativo'],true))) {
                $noComparables[] = ['campo'=>$clave,'etiqueta'=>$etiqueta,'motivo'=>$motivo];
            }
        }
        $soloCrol = [];
        foreach (CrolEmpleadoCamposNomina::gestionadosCrol() as [$campo,$etiqueta,$motivo,$campoCrol]) {
            $soloCrol[] = ['campo'=>$campo,'etiqueta'=>$etiqueta,'motivo'=>$motivo,'campo_crol'=>$campoCrol,
                'valor_crol'=>$crol[$campoCrol] ?? null,'origen'=>'crol','sincronizable'=>false];
        }
        // No hay fecha de antiguedad independiente en TalentSafe. Nunca inferirla para escritura.
        $filas['fechaAntiguedad'] = ['campo'=>'fechaAntiguedad','etiqueta'=>'Fecha de antigüedad reconocida',
            'campo_crol'=>'fechaAntiguedad','valor_crol'=>$crol['fechaAntiguedad'] ?? null,'valor_talentsafe'=>null,
            'estado'=>'informativo','escritura_habilitada'=>false,'motivo'=>'TalentSafe no dispone de fecha reconocida independiente.'];
        $filas['antiguedadCalculada'] = ['campo'=>'antiguedadCalculada','etiqueta'=>'Antigüedad',
            'campo_crol'=>'antiguedadCalculada','valor_crol'=>$this->antiguedad($crol['empleadoFechaAlta'] ?? null, $crol['empleadoFechaBaja'] ?? null),
            'valor_talentsafe'=>$this->antiguedad($valores['fechaAlta'], $valores['fechaBaja']),
            'estado'=>'informativo','escritura_habilitada'=>false,'motivo'=>null];
        return ['crol'=>$crol,'filas'=>$filas,'diferencias'=>$diferencias,'solo_crol'=>$soloCrol,'no_comparables'=>$noComparables,
            'resumen'=>['comparados'=>$coincidencias + count($diferencias) + $sinDatos,'coincidentes'=>$coincidencias,
                'diferencias'=>count($diferencias),'faltantes_crol'=>$faltantesCrol,'faltantes_talentsafe'=>$faltantesTs,'sin_datos'=>$sinDatos,
                'requieren_mapeo'=>count($noComparables),'gestionados_crol'=>count($soloCrol),
                'estado'=>$diferencias === [] ? 'sin_diferencias_comparables' : 'con_diferencias'], 'solo_lectura'=>true];
    }

    private function vacio(mixed $v): bool { return $v === null || (is_string($v) && trim($v) === ''); }

    private function fecha(mixed $v): ?string
    {
        return CrolEmpleadoFecha::dia($v);
    }

    private function antiguedad(mixed $inicio, mixed $fin): ?string
    {
        $fecha = $this->fecha($inicio);
        $hasta = $this->fecha($fin);
        if ($fecha === null || (!$this->vacio($fin) && $hasta === null)) return null;
        $tz = new DateTimeZone('America/Mexico_City');
        $a = new DateTimeImmutable($fecha, $tz);
        $b = new DateTimeImmutable($hasta ?? 'today', $tz);
        if ($a > $b) return null;
        $d = $a->diff($b);
        return $d->y . ' a, ' . $d->m . ' m, ' . $d->d . ' d';
    }

    private function jornada(string $clave): string
    {
        // Etiquetas SAT, nunca equivalencias de ID CROL fijadas en codigo.
        $etiquetas = ['01'=>'Diurna','02'=>'Nocturna','03'=>'Mixta','04'=>'Por hora','05'=>'Reducida','06'=>'Continuada','07'=>'Partida','08'=>'Por turnos','99'=>'Otra'];
        return ($etiquetas[$clave] ?? 'Jornada SAT') . ' [' . $clave . ']';
    }

    private function normalizar(mixed $valor, string $tipo): mixed
    {
        if ($this->vacio($valor)) return null;
        if ($tipo === 'fecha') return $this->fecha($valor);
        if ($tipo === 'nss') return CrolEmpleadoCamposNomina::normalizarNss($valor);
        if ($tipo === 'booleano') {
            if (is_bool($valor)) return $valor;
            return in_array((string)$valor,['0','1'],true) ? (string)$valor === '1' : null;
        }
        if (!is_scalar($valor)) return null;
        if ($tipo === 'horas') return CrolEmpleadoCamposNomina::horasValidas($valor, true) ? (float)$valor : null;
        if ($tipo === 'importe') return is_numeric($valor) ? number_format((float)$valor,2,'.','') : null;
        $texto = trim((string)$valor);
        $texto = preg_replace('/\s+/u',' ',$texto) ?? $texto;
        if ($tipo === 'sat') return preg_match('/^[0-9]{1,2}$/D',$texto) ? str_pad($texto,2,'0',STR_PAD_LEFT) : null;
        return function_exists('mb_strtoupper') ? mb_strtoupper($texto,'UTF-8') : strtoupper($texto);
    }
}

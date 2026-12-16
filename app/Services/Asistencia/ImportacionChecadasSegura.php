<?php

namespace App\Services\Asistencia;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Protección exclusiva de la importación administrativa, sin escrituras en MiPortal. */
class ImportacionChecadasSegura
{
    public function registrar(string $conn, array $clave, array $datos, bool $conAsignacion360 = false): string
    {
        $tabla = DB::connection($conn)->table('checadas');
        $existentes = (clone $tabla)->where($clave)->get(['tipo', 'clase']);
        if ($existentes->isNotEmpty()) {
            return $this->clasificar($existentes, $datos);
        }

        // Hoy y ayer pueden pertenecer a una jornada móvil todavía abierta.
        // Margen temporal conservador mientras no exista conciliación por jornada.
        if ($conAsignacion360 && $datos['fecha'] >= now('America/Mexico_City')->subDay()->toDateString()) {
            return 'aplazada';
        }
        try {
            $tabla->insert($clave + $datos);
            return 'insertado';
        } catch (QueryException $e) {
            // Una colisión de índice único no autoriza modificar el registro previo.
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }
            $existentes = (clone $tabla)->where($clave)->get(['tipo', 'clase']);
            if ($existentes->isEmpty()) {
                throw $e;
            }
            return $this->clasificar($existentes, $datos);
        }
    }

    public function empleadosConAsignacion(string $conn, int $portal, int $cliente): array
    {
        // Una política laboral sin métodos no habilita el registro móvil.
        // Mantener la protección para cualquier configuración de registro existente
        // o evidencia previa no importada. El evaluador legado sigue protegido.
        return array_fill_keys(DB::connection($conn)->table('checador_asignaciones as a')
            ->where('a.id_portal', $portal)->where('a.id_cliente', $cliente)
            ->where(function ($q) {
                $q->whereNull('a.id_plantilla_checada')
                    ->orWhereNotExists(function ($p) {
                        $p->selectRaw('1')->from('checador_checada_plantillas as p')
                            ->whereColumn('p.id','a.id_plantilla_checada')->whereColumn('p.id_portal','a.id_portal')->whereColumn('p.id_cliente','a.id_cliente');
                    })
                    ->orWhereExists(function ($m) {
                        $m->selectRaw('1')->from('checador_checada_plantilla_metodos as m')->whereColumn('m.id_plantilla','a.id_plantilla_checada');
                    })
                    ->orWhereExists(function ($c) {
                        $c->selectRaw('1')->from('checadas as c')->whereColumn('c.id_portal','a.id_portal')->whereColumn('c.id_cliente','a.id_cliente')->whereColumn('c.id_empleado','a.id_empleado')
                            ->where(fn($w)=>$w->whereNotNull('c.id_asignacion')->orWhereNotNull('c.metodo_validacion')->orWhereNull('c.origen')->orWhereNotIn('c.origen',['csv','excel']));
                    });
            })->distinct()->pluck('a.id_empleado')->all(), true);
    }

    private function clasificar(iterable $existentes, array $datos): string
    {
        foreach ($existentes as $registro) {
            if ($registro->tipo !== $datos['tipo'] || $registro->clase !== $datos['clase']) {
                return 'conflicto';
            }
        }
        return 'existente';
    }

    /**
     * Solo evalúa jornadas nuevas y completas de personal sin historial de
     * asignaciones 360, y exclusivamente con registros de archivo. Es una
     * restricción transitoria: no resuelve todavía jornadas mixtas.
     */
    public function seleccionarJornadas(
        string $conn, int $portal, int $cliente, array $tocadas, array $conflictos
    ): array {
        $db = DB::connection($conn);
        $grupos = [];
        $pendientes = 0;
        $porFecha = [];
        foreach ($tocadas as $empleado => $fechas) {
            foreach (array_keys($fechas) as $fecha) {
                if (isset($conflictos[$empleado][$fecha])) {
                    $pendientes++;
                    continue;
                }
                $porFecha[$fecha][] = (int) $empleado;
            }
        }
        // No consultar o modificar configuraciones de otros clientes.
        $asignados = [];
        foreach (array_chunk(array_keys($tocadas), 500) as $ids) {
            foreach ($db->table('checador_asignaciones')
                ->where('id_portal', $portal)->where('id_cliente', $cliente)
                ->whereIn('id_empleado', $ids)->distinct()->pluck('id_empleado') as $id) {
                $asignados[(int) $id] = true;
            }
        }
        // Prefiltro por fecha: los días sin festivos no requieren resolver una
        // política por empleado. Solo se consultan calendarios del ámbito.
        $fechasFestivas = [];
        foreach (array_chunk(array_keys($porFecha), 500) as $fechas) {
            $comunes = $db->table('festivos_cliente as a')
                ->join('festivos_catalogo as f', function ($join) {
                    $join->on('a.id_festivo', '=', 'f.id')->on('a.id_portal', '=', 'f.id_portal');
                })
                ->where('a.id_portal', $portal)->where('a.id_cliente', $cliente)
                ->where('a.activo', 1)->whereIn('f.fecha', $fechas)->distinct()->pluck('f.fecha');
            $anteriores = $db->table('politica_festivos as f')
                ->join('politica_asistencia as p', 'p.id', '=', 'f.id_politica_asistencia')
                ->where('p.id_portal', $portal)->whereIn('f.fecha', $fechas)->distinct()->pluck('f.fecha');
            foreach ($comunes->concat($anteriores) as $fecha) {
                $fechasFestivas[(string) $fecha] = true;
            }
        }
        $festivos = new FestivosAsistenciaService($conn);
        // Solo los clientes con vínculos requieren consultar la política efectiva por día.
        $tieneHorarios = $db->table('politica_asistencia')->where('id_portal',$portal)
            ->where('id_cliente',$cliente)->whereNotNull('horario_json')->pluck('horario_json')
            ->contains(fn($json)=>HorariosPoliticaService::tieneVinculos($json));
        $resolver = $tieneHorarios ? new ResolverPolitica($conn) : null;
        foreach ($porFecha as $fecha => $ids) {
            foreach (array_chunk($ids, 500) as $lote) {
                $asignacionesInterna = AsignacionHorarioInternaService::cubiertos($conn,$portal,$cliente,$lote,$fecha);
                $registros = $db->table('checadas')
                    ->where('id_portal', $portal)->where('id_cliente', $cliente)
                    ->where('fecha', $fecha)->whereIn('id_empleado', $lote)
                    ->get(['id_empleado', 'origen', 'id_asignacion', 'tipo', 'clase',
                        'check_time', 'estatus_validacion', 'metodo_validacion'])
                    ->groupBy('id_empleado');
                foreach ($lote as $id) {
                    $filas = $registros->get($id, collect());
                    $protegida = isset($asignacionesInterna[$id]) || isset($asignados[$id]) || $filas->contains(fn ($r) =>
                        !in_array($r->origen, ['csv', 'excel'], true)
                        || $r->id_asignacion !== null || $r->metodo_validacion !== null
                        || $r->estatus_validacion === 'rechazada');
                    $entrada = $filas->where('tipo', 'in')->where('clase', 'work')->min('check_time');
                    $salida = $filas->where('tipo', 'out')->where('clase', 'work')->max('check_time');
                    if ($protegida || !$entrada || !$salida || $salida <= $entrada
                        || $filas->where('tipo', 'in')->min('check_time') !== $entrada
                        || $filas->where('tipo', 'out')->max('check_time') !== $salida) {
                        $pendientes++;
                        continue;
                    }
                    // El evaluador anterior no contempla de forma segura el calendario
                    // común. Preservar incidencias y checadas hasta la revisión específica.
                    if (isset($fechasFestivas[$fecha]) &&
                        $festivos->resolverDia($portal, $cliente, $id, $fecha)['estado'] !== 'sin_festivo_configurado') {
                        $pendientes++;
                        continue;
                    }
                    if ($resolver) {
                        $politica=$resolver->getEffectivePolicy($portal,$cliente,$id,$fecha);
                        if (HorariosPoliticaService::vigente($politica['horario_json'] ?? null,$fecha) !== null) {
                            $pendientes++;
                            continue;
                        }
                    }
                    $grupos[] = ['portalId' => $portal, 'clienteId' => $cliente,
                        'empleadoId' => $id, 'fecha' => $fecha];
                }
            }
        }
        return compact('grupos', 'pendientes');
    }
}

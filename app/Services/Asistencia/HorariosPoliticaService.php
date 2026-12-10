<?php

namespace App\Services\Asistencia;

use App\Models\Auth\AdministradorAuth;
use App\Services\Auth\AdminClientScopeService;
use App\Services\Auditoria\AuditoriaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Vinculación versionada de una política de Interna a una copia del catálogo común. */
final class HorariosPoliticaService
{
    private const KEY = 'horarios_compartidos_v1';

    public function __construct(private AdminClientScopeService $scope, private AuditoriaService $audit) {}

    private static function decode(mixed $json): ?array
    {
        if ($json === null || $json === '') return [];
        if (is_string($json)) $json = json_decode($json, true);
        return is_array($json) ? $json : null;
    }

    public static function tieneVinculos(mixed $json): bool
    {
        return array_key_exists(self::KEY, self::decode($json) ?? []);
    }

    public static function vigente(mixed $json, string $fecha): ?array
    {
        $versiones = self::decode($json)[self::KEY] ?? [];
        $result = null;
        foreach ($versiones as $version) {
            if ($version['vigente_desde'] <= $fecha && ($result === null || $version['vigente_desde'] > $result['vigente_desde'])) {
                $result = $version;
            }
        }
        return $result;
    }

    /** El cálculo de prenómina antiguo todavía no interpreta versiones por jornada. */
    public static function afectaPeriodo(array $politica, string $desde, string $hasta): bool
    {
        if (!self::tieneVinculos($politica['horario_json'] ?? null)) return false;
        // Si no hay fechas utilizables, no permitir calcular con una versión desconocida.
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $desde) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $hasta) || $desde > $hasta) return true;
        if (!empty($politica['vigente_desde']) && $politica['vigente_desde'] > $desde) $desde = $politica['vigente_desde'];
        if (!empty($politica['vigente_hasta']) && $politica['vigente_hasta'] < $hasta) $hasta = $politica['vigente_hasta'];
        return $desde <= $hasta && self::vigente($politica['horario_json'], $hasta) !== null;
    }

    /** Guarda temporal, conservadora y acotada a las sucursales de los empleados solicitados. */
    public static function bloquearVistaPrevia(string $conn, int $portal, array $clientes, string $desde, string $hasta): bool
    {
        if (!$clientes) return false;
        $politicas = DB::connection($conn)->table('politica_asistencia')
            ->where('id_portal', $portal)->whereIn('id_cliente', $clientes)
            ->where('scope', 'SUCURSAL')->where('estado', 'publicada')->whereNotNull('horario_json')
            ->get(['horario_json', 'vigente_desde', 'vigente_hasta']);
        foreach ($politicas as $p) {
            if (self::afectaPeriodo((array)$p, $desde, $hasta)) return true;
        }
        return false;
    }

    private function policy(AdministradorAuth $admin, int $id, bool $lock = false): array
    {
        $db = DB::connection('portal_main');
        $q = $db->table('politica_asistencia')->where('id', $id)->where('id_portal', (int)$admin->id_portal);
        $p = ($lock ? $q->lockForUpdate() : $q)->first();
        abort_if(!$p, 404, 'Política no encontrada.');
        // En esta etapa solo se permite una sucursal inequívoca, no portal ni múltiples.
        $ids = $db->table('politica_asistencia_cliente')->where('id_politica_asistencia', $id)->pluck('id_cliente')->map(fn($x)=>(int)$x)->unique()->values()->all();
        $cliente = (int)$p->id_cliente;
        if ($p->scope !== 'SUCURSAL' || $cliente <= 0 || ($ids && $ids !== [$cliente]) || $p->id_empleado !== null || $p->id_departamento !== null) {
            throw ValidationException::withMessages(['politica'=>'Selecciona una política de una sola sucursal, sin excepciones de empleado o departamento.']);
        }
        $this->scope->authorizeRequestedClients($admin, [$cliente]);
        abort_unless($db->table('cliente')->where('id',$cliente)->where('id_portal',(int)$admin->id_portal)->exists(),403);
        $json = self::decode($p->horario_json);
        if ($json === null || ($json !== [] && array_keys($json) !== [self::KEY]) || (isset($json[self::KEY]) && !is_array($json[self::KEY]))) {
            throw ValidationException::withMessages(['horario'=>'La política contiene una configuración de horario anterior que requiere revisión.']);
        }
        return [$p, $cliente, $json[self::KEY] ?? []];
    }

    public function consultar(AdministradorAuth $admin, int $id): array
    {
        [$p,$cliente,$versiones] = $this->policy($admin,$id);
        return ['id_politica'=>$id,'id_cliente'=>$cliente,'timezone'=>$p->timezone,'vigente_desde'=>$p->vigente_desde,'versiones'=>$versiones,'vigente'=>self::vigente($p->horario_json,now($p->timezone)->toDateString())];
    }

    public function programar(AdministradorAuth $admin, int $id, int $horario, string $fecha, Request $request): array
    {
        $db=DB::connection('portal_main');
        return $db->transaction(function () use ($db,$admin,$id,$horario,$fecha,$request) {
            [$p,$cliente,$versiones]=$this->policy($admin,$id,true);
            $h=$db->table('checador_horario_plantillas')->where('id',$horario)->where('id_portal',(int)$admin->id_portal)->where('id_cliente',$cliente)->where('activo',1)->lockForUpdate()->first();
            if (!$h) throw ValidationException::withMessages(['id_horario'=>'Horario no disponible en esta sucursal.']);
            $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$fecha);
            if (!$date || $date->format('Y-m-d')!==$fecha || $fecha<=now($h->timezone)->toDateString() || $fecha<=now($p->timezone)->toDateString() || ($p->vigente_desde && $fecha<$p->vigente_desde) || ($p->vigente_hasta && $fecha>$p->vigente_hasta)) {
                throw ValidationException::withMessages(['vigente_desde'=>'La fecha debe ser futura y estar dentro de la vigencia de la política.']);
            }
            $last=end($versiones);
            if ($last && $fecha<=$last['vigente_desde']) throw ValidationException::withMessages(['vigente_desde'=>'Debe ser posterior a la última versión programada.']);
            // Tomar copia bajo el mismo bloqueo que el editor del catálogo.
            $detalles=$db->table('checador_horario_detalles')->where('id_plantilla',$horario)->orderBy('dia_semana')->orderBy('orden')->orderBy('id')->lockForUpdate()->get(['dia_semana','labora','hora_entrada','hora_salida','descanso_inicio','descanso_fin','orden'])->map(fn($d)=>(array)$d)->all();
            if (!$detalles || count(array_unique(array_column($detalles,'dia_semana')))!==7) throw ValidationException::withMessages(['id_horario'=>'El horario debe incluir los siete días.']);
            $version=['vigente_desde'=>$fecha,'id_horario'=>$horario,'id_cliente'=>$cliente,'nombre'=>$h->nombre,'timezone'=>$h->timezone,'tolerancia_entrada_min'=>(int)$h->tolerancia_entrada_min,'tolerancia_salida_min'=>(int)$h->tolerancia_salida_min,'permite_descanso'=>(bool)$h->permite_descanso,'minutos_descanso_permitidos'=>(int)$h->minutos_descanso_permitidos,'detalles'=>$detalles];
            $versiones[]=$version;
            $db->table('politica_asistencia')->where('id',$id)->where('id_portal',(int)$admin->id_portal)->update(['horario_json'=>json_encode([self::KEY=>$versiones],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
            $this->audit->registrarObligatorio(['id_portal'=>(int)$admin->id_portal,'id_cliente'=>$cliente,'actor_tipo'=>'administrador','actor_id'=>(int)$admin->id,'modulo'=>'comunicacion','entidad_tipo'=>'politica_asistencia','entidad_id'=>$id,'accion'=>'programar_horario','datos_anteriores'=>$last ?: null,'datos_nuevos'=>$version],$request);
            return $version;
        });
    }
}

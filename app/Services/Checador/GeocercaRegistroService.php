<?php
namespace App\Services\Checador;

use Illuminate\Support\Facades\DB;

/** Resolucion geografica para los metodos GPS y libre de MiPortal. */
class GeocercaRegistroService
{
    public static function coordenadasValidas($lat, $lng): bool
    {
        return is_numeric($lat) && is_numeric($lng)
            && is_finite((float)$lat) && is_finite((float)$lng)
            && abs((float)$lat) <= 90 && abs((float)$lng) <= 180;
    }

    private static function distancia(float $lat, float $lng, float $lat2, float $lng2): float
    {
        $a = sin(deg2rad($lat2-$lat)/2)**2
            + cos(deg2rad($lat))*cos(deg2rad($lat2))*sin(deg2rad($lng2-$lng)/2)**2;
        return 6371000 * 2 * asin(sqrt(max(0,min(1,$a))));
    }

    public static function decidir(object $politica, array $metodos, iterable $zonas, array $data, bool $gpsObligatorio): array
    {
        $metodo = $data['metodo'] ?? 'gps';
        $rechazar = fn(string $code) => ['ok'=>false,'code'=>$code,'motivo'=>$code,'estatus_validacion'=>'rechazada'];
        if (!in_array($metodo, ['gps','libre'], true) || !in_array($metodo,$metodos,true)) {
            return $rechazar('attendance_method_not_allowed');
        }
        if (!self::coordenadasValidas($data['latitud'] ?? null,$data['longitud'] ?? null)) {
            return $rechazar('gps_required');
        }
        $lat=(float)$data['latitud']; $lng=(float)$data['longitud'];
        $dentro=null; $cercana=null;
        foreach ($zonas as $z) {
            if ($z->tipo_zona !== 'circle' || !self::coordenadasValidas($z->latitud,$z->longitud)
                || !is_numeric($z->radio_metros) || (float)$z->radio_metros<=0) continue;
            $d=self::distancia($lat,$lng,(float)$z->latitud,(float)$z->longitud);
            $item=['id'=>(int)$z->id,'distancia'=>$d];
            if (!$cercana || [$d,$item['id']] < [$cercana['distancia'],$cercana['id']]) $cercana=$item;
            if ($d <= (float)$z->radio_metros && (!$dentro || [$d,$item['id']] < [$dentro['distancia'],$dentro['id']])) $dentro=$item;
        }
        $libre=in_array('libre',$metodos,true);
        $regla=$politica->regla_fuera_ubicacion;
        $restringida=(int)$politica->requiere_ubicacion===1 || ($gpsObligatorio && $cercana!==null);
        $aviso=null;
        if (!$dentro) {
            if ($libre) {
                $metodo='libre';
                if ($regla==='advertir') $aviso='attendance_free_outside_geofence';
            } elseif ($restringida) {
                if (!in_array($regla,['advertir','permitir'],true)) return $rechazar('outside_allowed_location');
                if ($regla==='advertir') $aviso='attendance_outside_geofence_warning';
            }
        }
        return ['ok'=>true,'estatus_validacion'=>$aviso?'advertida':'valida',
            'id_ubicacion'=>$dentro['id'] ?? null,
            'distancia_metros'=>$cercana ? round(($dentro ?? $cercana)['distancia'],2):null,
            'metodo_efectivo'=>$metodo,'aviso_geocerca'=>$aviso,
            'geocerca'=>['dentro'=>$dentro!==null,'id_ubicacion'=>$dentro['id']??null,
                'id_cercana'=>$cercana['id']??null,'distancia_cercana_metros'=>$cercana?round($cercana['distancia'],2):null,
                'regla'=>$regla,'metodo_efectivo'=>$metodo]];
    }

    public function resolver(object $asignacion,array $data): array
    {
        $db=DB::connection('portal_main');
        $p=$db->table('checador_checada_plantillas')->where('id',(int)$asignacion->id_plantilla_checada)
            ->where('id_portal',(int)$asignacion->id_portal)->where('id_cliente',(int)$asignacion->id_cliente)->where('activo',1)->first();
        if (!$p) return ['ok'=>false,'code'=>'attendance_template_inactive','motivo'=>'attendance_template_inactive','estatus_validacion'=>'rechazada'];
        $m=$db->table('checador_checada_plantilla_metodos as pm')->join('checador_metodos as m','m.id','=','pm.id_metodo')
            ->where('pm.id_plantilla',$p->id)->where('pm.activo',1)->where('m.activo',1)
            ->get(['m.clave','m.requiere_gps','pm.obligatorio']);
        $z=$db->table('checador_checada_plantilla_ubicaciones as pu')->join('checador_ubicaciones as u','u.id','=','pu.id_ubicacion')
            ->where('pu.id_plantilla',$p->id)->where('pu.activo',1)->where('u.activa',1)
            ->where('u.id_portal',(int)$asignacion->id_portal)->where('u.id_cliente',(int)$asignacion->id_cliente)
            ->get(['u.id','u.tipo_zona','u.latitud','u.longitud','u.radio_metros']);
        return self::decidir($p,$m->pluck('clave')->all(),$z,$data,$m->contains(fn($r)=>(int)$r->obligatorio===1&&(int)$r->requiere_gps===1));
    }
}

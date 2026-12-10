<?php

declare(strict_types=1);
namespace App\Services\Integrations\Crol;

use App\Models\Auth\AdministradorAuth;
use App\Models\ClienteTalent;
use App\Models\Empleado;
use App\Services\Auth\AdminClientScopeService;
use App\Services\Auth\PermissionService;
use App\Http\Controllers\Api\Integrations\CrolEmpleadosConciliacionController;
use App\Http\Controllers\Api\Integrations\CrolEmpleadosRegistrarController;
use App\Http\Controllers\Api\Integrations\CrolEmpleadosSincronizacionController;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Crypt;
use Laravel\Sanctum\Sanctum;
use RuntimeException;

/** Adapter to the existing use cases. No loopback HTTP, no user token stored in jobs. */
final class CrolLoteOperaciones
{
    public function autorizar(AdministradorAuth $admin, int $cliente): void
    {
        abort_if((int)$admin->status !== 1 || (int)$admin->eliminado !== 0 || (int)$admin->id_portal <= 0, 403);
        abort_unless(app(PermissionService::class)->canAdminGlobal((int)$admin->id, (int)$admin->id_rol, 'integraciones.crol.organizacion.crear'), 403);
        app(PortalCrolContextService::class)->obtener((int)$admin->id_portal);
        $ids = app(AdminClientScopeService::class)->authorizeRequestedClients($admin, [$cliente]);
        abort_unless(count($ids) === 1 && (int)$ids[0] === $cliente, 403);
        abort_unless(ClienteTalent::query()->where('id',$cliente)->where('id_portal',(int)$admin->id_portal)->where('status',1)->where('eliminado',0)->exists(), 403);
    }

    public function actor(object $lote): AdministradorAuth
    {
        $admin = AdministradorAuth::query()->findOrFail($lote->admin_id);
        abort_unless((int)$admin->id_portal === (int)$lote->portal_id, 403);
        $model = Sanctum::$personalAccessTokenModel;
        $token = $model::query()->find($lote->token_id);
        abort_unless($token && $token->tokenable_type === $admin->getMorphClass() && (string)$token->tokenable_id === (string)$admin->getKey(), 403);
        $expiry = (int)config('sanctum.expiration');
        abort_if(($token->expires_at && $token->expires_at->isPast()) || ($expiry > 0 && $token->created_at->lte(now()->subMinutes($expiry))), 403);
        $admin->withAccessToken($token);
        abort_unless($admin->tokenCan('admin:session'), 403);
        $this->autorizar($admin, (int)$lote->client_id);
        return $admin;
    }

    private function respuesta(AdministradorAuth $admin, string $class, string $method, array $params, bool $post = false): JsonResponse
    {
        // Explicit request-local actor only. Existing business methods retain their scope and checks.
        $request = Request::create('/internal/crol/lote', $post ? 'POST' : 'GET', $params);
        $request->setUserResolver(static fn () => $admin);
        $r = app()->call([app($class), $method], ['request'=>$request]);
        if (!$r instanceof JsonResponse) throw new RuntimeException('Respuesta interna no reconocida.');
        return $r;
    }

    private function datos(JsonResponse $r): array
    {
        $j = $r->getData(true);
        if ($r->getStatusCode() !== 200 || ($j['status'] ?? false) !== true || !is_array($j['data'] ?? null)) throw new RuntimeException('No fue posible consultar los empleados.');
        return $j['data'];
    }

    public function clasificar(AdministradorAuth $admin, int $cliente, array $doc): array
    {
        $d = $this->datos($this->respuesta($admin, CrolEmpleadosConciliacionController::class, 'index', ['id_cliente'=>$cliente]));
        $vinculados = $d['clasificacion']['vinculados']['empleados'] ?? null;
        $nuevos = $d['clasificacion']['solo_talentsafe']['empleados'] ?? null;
        $vinculos = $d['vinculaciones']['empleados'] ?? null;
        $revision = $d['vinculaciones']['revision']['empleados'] ?? null;
        if (!is_array($vinculados) || !is_array($nuevos)) throw new RuntimeException('Conciliacion incompleta.');
        $validaciones = [];
        if (in_array('alta', array_column($doc['filas'], 'tipo'), true)) {
            if (!is_array($vinculos) || !is_array($revision)) throw new RuntimeException('Vinculaciones no disponibles.');
            $validaciones = app(CrolEmpleadosValidacionService::class)->validar($admin, $cliente)['empleados'];
        }
        $empleados = Empleado::query()->where('id_portal',(int)$admin->id_portal)->where('id_cliente',$cliente)->where('status',1)->where('eliminado',0)->whereIn('id',array_column($doc['filas'],'id'))->get(['id','id_empleado','nombre','paterno','materno'])->keyBy('id');
        foreach ($doc['filas'] as &$f) {
            $e = $empleados->get($f['id']);
            if (!$e) { $f['estado']='bloqueado'; $f['mensajes']=['Empleado no disponible.']; continue; }
            $f['nombre'] = trim(implode(' ', [$e->nombre,$e->paterno,$e->materno]));
            $f['numero'] = (string)$e->id_empleado;
            if ($f['tipo'] === 'sync') {
                $m = array_filter($vinculados, fn($x)=>CrolLoteReglas::mismoId($x['talentsafe']['id']??null,$f['id']));
                if (count($m) === 1 && CrolLoteReglas::mismoId(array_values($m)[0]['crol']['empleado_id']??null,$f['crol_id'])) continue;
            } else {
                $m = array_filter($nuevos, fn($x)=>CrolLoteReglas::mismoId($x['id']??null,$f['id']));
                $ex = array_filter(array_merge($vinculos,$revision), fn($x)=>CrolLoteReglas::mismoId($x['talentsafe_employee_id']??$x['vinculacion']['talentsafe_employee_id']??null,$f['id']));
                $val = array_values(array_filter($validaciones, fn($x)=>CrolLoteReglas::mismoId($x['empleado_id']??null,$f['id'])));
                if (count($m)===1 && !$ex && count($val)===1) {
                    if (($val[0]['prevalidado']??false) === true) continue;
                    $f['estado']='bloqueado'; $f['mensajes']=array_values(array_filter(array_column($val[0]['errores']??[], 'mensaje'),'is_string')); continue;
                }
            }
            $f['estado']='bloqueado'; $f['mensajes']=['La situación del empleado cambió. Actualiza la lista.'];
        }
        unset($f);
        return $doc;
    }

    private function params(int $cliente, array $f, array $cfg): array
    {
        return ['id_cliente'=>$cliente,'empleado_id'=>$f['id']] + $cfg;
    }

    private function vistaSync(AdministradorAuth $admin, int $cliente, array $f): array
    {
        $d = $this->datos($this->respuesta($admin,CrolEmpleadosSincronizacionController::class,'vistaPrevia',['id_cliente'=>$cliente,'empleado_id'=>$f['id']]));
        if (!CrolLoteReglas::mismoId($d['talentsafe_employee_id']??null,$f['id']) || !CrolLoteReglas::mismoId($d['external_employee_id']??null,$f['crol_id']) || !is_array($d['propuestas']??null) || !is_array($d['omitidos']??null)) throw new RuntimeException('Vinculación no verificada.');
        $token = $d['token'] ?? null;
        if (!is_string($token)) throw new RuntimeException('Revisión inválida.');
        $firma = json_decode(Crypt::decryptString($token),true,512,JSON_THROW_ON_ERROR);
        if (!is_string($firma['huella']??null)) throw new RuntimeException('Huella no disponible.');
        return [$d,$firma['huella']];
    }

    public function preparar(AdministradorAuth $admin, int $cliente, array $f, array $cfg): array
    {
        try {
            if ($f['tipo'] === 'sync') {
                [$d,$huella] = $this->vistaSync($admin,$cliente,$f);
                $f['mensajes'] = array_map(fn($o)=>($o['etiqueta']??'Dato').': '.($o['motivo']??'Requiere revisión'),$d['omitidos']);
                $f['campos'] = array_column($d['propuestas'],'campo');
                $f['cambios'] = array_map(fn($p)=>['campo'=>$p['campo'],'etiqueta'=>$p['etiqueta'],'anterior'=>$p['valor_crol'],'nuevo'=>$p['valor_talentsafe']],$d['propuestas']);
                $f['huella'] = $huella;
                $f['estado'] = $f['campos'] ? 'preparado' : ($f['mensajes'] ? 'bloqueado' : 'sin_cambios');
            } else {
                if (min($cfg['grupo_nomina_id']??0,$cfg['metodo_pago_id']??0,$cfg['sucursal_nomina_id']??0)<=0) { $f['estado']='bloqueado'; $f['mensajes']=['Selecciona grupo de nómina y método de pago.']; return $f; }
                $p = app()->call([app(CrolEmpleadosRegistrarController::class),'preparar'],['admin'=>$admin,'datos'=>$this->params($cliente,$f,$cfg)]);
                $f['huella'] = CrolEmpleadosRegistrarController::huella($p);
                $f['salarioMensual'] = (string)($p['empleado']['salarioMensual']??'');
                $f['estado']='preparado';
            }
        } catch (\Throwable $e) {
            logger()->warning('CROL lote: revisión no disponible',['tipo'=>get_class($e),'empleado_id'=>$f['id']]);
            $f['estado']='bloqueado'; $f['mensajes']=['No fue posible preparar al empleado. Revisa los datos y la conexión.'];
        }
        return $f;
    }

    public function ejecutar(AdministradorAuth $admin, int $cliente, array $f, array $cfg, object $lote): array
    {
        if ($f['tipo'] === 'sync') {
            // Refresh ONLY the token, never change the approved fingerprint or field list.
            try {
                [$d,$huella] = $this->vistaSync($admin,$cliente,$f);
                if (!hash_equals($f['huella'],$huella) || array_column($d['propuestas'],'campo') !== $f['campos']) {
                    $f['estado']='revision'; $f['mensajes'][]='Los datos cambiaron desde la revisión. No se enviaron cambios.'; return $f;
                }
            } catch (\Throwable) {
                $f['estado']='revision'; $f['mensajes'][]='No fue posible verificar los datos antes de enviar.'; return $f;
            }
            $admin = $this->actor($lote);
            $r = $this->respuesta($admin,CrolEmpleadosSincronizacionController::class,'confirmar',['id_cliente'=>$cliente,'empleado_id'=>$f['id'],'token'=>$d['token'],'campos'=>$f['campos']],true);
        } else {
            $admin = $this->actor($lote);
            $sucursal=(int)ClienteTalent::query()->where('id',$cliente)->where('id_portal',(int)$admin->id_portal)->value('crol_sucursal_nomina_id');
            if ($sucursal<=0 || $sucursal!==(int)$cfg['sucursal_nomina_id']) { $f['estado']='revision'; $f['mensajes'][]='La sucursal cambió. Revisa el lote nuevamente.'; return $f; }
            $r = app()->call([app(CrolEmpleadosRegistrarController::class),'registrar'],['admin'=>$admin,'datos'=>$this->params($cliente,$f,$cfg),'huellaAprobada'=>$f['huella']]);
        }
        $f['estado'] = CrolLoteReglas::resultado($f['tipo'],$f,$r->getStatusCode(),$r->getData(true));
        if ($f['estado']==='incierto') $f['mensajes'][]='Resultado pendiente de verificación. No se volverá a enviar automáticamente.';
        if ($f['estado']==='revision') {
            $mensajes = $f['tipo']==='alta' ? CrolLoteReglas::mensajesAlta($r->getData(true)) : [];
            $f['mensajes'] = array_merge($f['mensajes'], $mensajes ?: ['No se completó la operación. Revisa la información del empleado.']);
        }
        return $f;
    }
}

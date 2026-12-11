<?php

declare(strict_types=1);

namespace App\Services\Integrations\Crol;

use App\Models\Auth\AdministradorAuth;

final class CrolPrenominaRevisionService
{
    public function __construct(private CrolPrenominaPrevalidacionService $prevalidacion, private CrolPrenominaEnvios $envios) {}

    public function revisar(AdministradorAuth $admin, int $periodoId): array
    {
        $r = $this->prevalidacion->prepararRevision($admin, $periodoId);
        $estados = $this->envios->estados($r);
        $filas = [];
        $resumen = ['total'=>0,'disponibles'=>0,'enviados'=>0,'requieren_atencion'=>0,'pendientes_confirmacion'=>0];
        foreach ($r['empleados'] as $e) {
            $estado = $estados[$e['empleado_id']] ?? ($e['estado'] === 'prevalidado' ? 'disponible' : 'requiere_atencion');
            $resumen['total']++;
            $resumen[match ($estado) {
                'disponible'=>'disponibles','enviado'=>'enviados','pendiente_confirmacion'=>'pendientes_confirmacion',default=>'requieren_atencion'
            }]++;
            // Allowlist: no IDs de CROL, claves fiscales, conceptos ni datos de identidad fiscal.
            $filas[] = ['empleado_id'=>$e['empleado_id'],'numero_empleado'=>$e['numero_empleado'], 'nombre'=>$e['nombre'],
                'importe'=>(string) $e['total_guardado'],'estado'=>$estado,
                'avisos'=>$estado === 'requiere_atencion' ? array_values(array_column($e['errores'], 'mensaje')) : []];
        }
        return ['periodo_id'=>$periodoId,'ano'=>$r['ano'],'periodo'=>$r['periodo'],'envio_habilitado'=>false,'resumen'=>$resumen,'empleados'=>$filas];
    }
}

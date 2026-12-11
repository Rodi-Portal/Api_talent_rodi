<?php

declare(strict_types=1);

namespace App\Services\Integrations\Crol;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Registro durable. No HTTP, no reintentos, no eliminación de reservas. */
final class CrolPrenominaEnvios
{
    public const TABLE = 'integration_payroll_dispatches';

    /** Solo para un futuro ejecutor interno. Recibe identidades verificadas en servidor. */
    public function reservar(array $filas, int $adminId): string
    {
        if ($adminId <= 0 || !array_is_list($filas) || !$filas || count($filas) > 20) {
            throw new \InvalidArgumentException('Selección inválida.');
        }
        $intFields = ['portal_id','client_id','local_period_id','local_employee_id','connection_id','organization_id',
            'external_employee_id','payroll_group_id','fiscal_year','fiscal_period','payroll_type'];
        $attempt = (string) Str::uuid();
        $rows = [];
        foreach ($filas as $f) {
            $row = [];
            foreach ($intFields as $k) {
                $value = filter_var($f[$k] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
                if ($value === false) throw new \InvalidArgumentException('Identidad de nómina inválida.');
                $row[$k] = $value;
            }
            if ($row['fiscal_year'] < 2000 || $row['fiscal_year'] > 9999 || $row['fiscal_period'] > 24 || $row['payroll_type'] !== 1
                || !is_string($f['payload_hash'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $f['payload_hash'])) {
                throw new \InvalidArgumentException('Periodo o huella inválidos.');
            }
            $rows[] = $row + ['id'=>(string) Str::uuid(),'attempt_id'=>$attempt,'admin_id'=>$adminId,
                'payload_hash'=>$f['payload_hash'],'state'=>'reservado','created_at'=>now(),'updated_at'=>now()];
        }
        // Un intento es de una sola organización, grupo y periodo. Nunca se toma el contexto del navegador.
        foreach ($rows as $row) {
            foreach (['portal_id','client_id','local_period_id','connection_id','organization_id','payroll_group_id','fiscal_year','fiscal_period','payroll_type'] as $k) {
                if ($row[$k] !== $rows[0][$k]) throw new \InvalidArgumentException('Selección de distintos contextos.');
            }
        }
        $db = DB::connection('portal_main');
        try {
            // Los índices únicos resuelven incluso solicitudes concurrentes. Inserción atómica.
            $db->transaction(fn () => $db->table(self::TABLE)->insert($rows));
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) abort(409, 'Existe una operación previa para uno o más empleados. Consulta su resultado.');
            throw $e;
        }
        return $attempt;
    }

    public static function estadoVisible(array $states): ?string
    {
        if (!$states) return null;
        // Todo estado no reconocido o no confirmado bloquea otro envío.
        foreach ($states as $state) {
            if ($state !== 'enviado') return 'pendiente_confirmacion';
        }
        return 'enviado';
    }

    /** Lectura agrupada por identidad fiscal, incluyendo posibles cambios de grupo o vinculación. */
    public function estados(array $revision): array
    {
        $ids = array_column($revision['empleados'], 'empleado_id');
        $remote = array_values(array_filter(array_column($revision['empleados'], '_externo_id'), static fn ($id) => (int) $id > 0));
        $rows = DB::connection('portal_main')->table(self::TABLE)
            ->where('fiscal_year', $revision['ano'])->where('fiscal_period', $revision['periodo'])
            ->where('payroll_type', $revision['_tipo_nomina_id'])
            ->where(function ($q) use ($revision, $ids, $remote) {
                $q->where(fn ($l) => $l->where('portal_id', $revision['_portal_id'])->whereIn('local_employee_id', $ids));
                if ($remote) $q->orWhere(fn ($r) => $r->where('organization_id', $revision['_organization_id'])->whereIn('external_employee_id', $remote));
            })->get(['portal_id','local_employee_id','organization_id','external_employee_id','state']);
        $local = []; $external = [];
        foreach ($rows as $row) {
            if ((int) $row->portal_id === $revision['_portal_id']) $local[(int) $row->local_employee_id][] = $row->state;
            if ((int) $row->organization_id === $revision['_organization_id']) $external[(int) $row->external_employee_id][] = $row->state;
        }
        $result = [];
        foreach ($revision['empleados'] as $employee) {
            $id = (int) $employee['empleado_id'];
            $result[$id] = self::estadoVisible(array_merge($local[$id] ?? [], $external[(int) ($employee['_externo_id'] ?? 0)] ?? []));
        }
        return $result;
    }
}

<?php

namespace App\Services\Integrations\Crol;

class CrolEmpleadosCoincidenciasService
{
    private function normalizar(?string $valor): ?string
    {
        $valor = strtoupper(preg_replace('/\s+/', '', $valor ?? ''));

        if ($valor === '') {
            return null;
        }

        $genericos = [
            'XAXX010101000',
            'XEXX010101000',
            'XAXX010101HDFXXX00',
        ];

        return in_array($valor, $genericos, true)
            ? null
            : $valor;
    }

    public function detectar(
        array $empleadosTalentSafe,
        array $identificadoresCrol,
    ): array {
        $candidatos = [];

        foreach ($empleadosTalentSafe as $ts) {
            $rfcTs = $this->normalizar($ts['rfc'] ?? null);
            $curpTs = $this->normalizar($ts['curp'] ?? null);

            foreach ($identificadoresCrol as $crol) {
                $rfcCrol = $this->normalizar($crol['rfc'] ?? null);
                $curpCrol = $this->normalizar($crol['curp'] ?? null);

                $coincideRfc = $rfcTs !== null
                    && $rfcTs === $rfcCrol;

                $coincideCurp = $curpTs !== null
                    && $curpTs === $curpCrol;

                if (! $coincideRfc && ! $coincideCurp) {
                    continue;
                }

                $contradiccion = (
                    $rfcTs !== null &&
                    $rfcCrol !== null &&
                    $rfcTs !== $rfcCrol
                ) || (
                    $curpTs !== null &&
                    $curpCrol !== null &&
                    $curpTs !== $curpCrol
                );

                $candidatos[] = [
                    'talentsafe_employee_id' => (int) $ts['id'],
                    'crol_employee_id' => (int) $crol['empleado_id'],
                    'coincide_rfc' => $coincideRfc,
                    'coincide_curp' => $coincideCurp,
                    'requiere_revision' => $contradiccion,
                ];
            }
        }

        // Detectar candidatos que comparten algún empleado.
        $conteoTs = array_count_values(
            array_column($candidatos, 'talentsafe_employee_id')
        );

        $conteoCrol = array_count_values(
            array_column($candidatos, 'crol_employee_id')
        );

        foreach ($candidatos as &$candidato) {
            $duplicado = (
                ($conteoTs[$candidato['talentsafe_employee_id']] ?? 0) > 1
                || ($conteoCrol[$candidato['crol_employee_id']] ?? 0) > 1
            );

            if ($duplicado) {
                $candidato['requiere_revision'] = true;
            }

            $candidato['motivo'] = $duplicado
                ? 'Existen múltiples posibles correspondencias.'
                : ($candidato['requiere_revision']
                    ? 'Existen diferencias entre identificadores.'
                    : 'Coincidencia de identificadores pendiente de confirmación.');
        }
        unset($candidato);

        return [
            'total' => count($candidatos),
            'candidatos' => $candidatos,
        ];
    }
}

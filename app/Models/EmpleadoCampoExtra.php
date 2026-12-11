<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EmpleadoCampoExtra extends Model
{
    use HasFactory;

    // Especifica el nombre de la tabla
    protected $table = 'empleado_campos_extra';
    protected $connection = 'portal_main';

    // Definir los campos que se pueden asignar masivamente
    protected $fillable = [
        'id_empleado', 
        'nombre', 
        'valor',
        'creacion', 
        'edicion'
    ];

    // Indicar que las fechas son gestionadas automáticamente
    const CREATED_AT = 'creacion';
    const UPDATED_AT = 'edicion';

    // Relación con el modelo Empleado
    public function getValorAttribute($value): ?string
    {
        return \App\Casts\EmpleadoFieldEncryption::decrypt($value);
    }

    protected static function booted(): void
    {
        static::saving(function (self $campo): void {
            $encryption = \App\Casts\EmpleadoFieldEncryption::class;

            $nombre = $campo->getAttributes()['nombre'] ?? '';
            $valor = $campo->getAttributes()['valor'] ?? null;

            if ($valor === null || $valor === '') {
                return;
            }

            $original = $campo->getRawOriginal('valor');

            $requiereCifrado = in_array(
                $nombre,
                config('empleados_campos_extra.campos_cifrado', []),
                true
            ) || $encryption::isEncrypted($original);

            if (! $requiereCifrado) {
                return;
            }

            if ($valor === $original && $encryption::isEncrypted($original)) {
                return;
            }

            $campo->valor = $encryption::prepareForStorage(
                (string) $valor,
                $original
            );
        });
    }

    public function empleado()
    {
        return $this->belongsTo(Empleado::class, 'id_empleado');
    }
}

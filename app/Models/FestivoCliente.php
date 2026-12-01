<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FestivoCliente extends Model
{
    protected $connection = 'portal_main';
    protected $table = 'festivos_cliente';
    public $timestamps = true;
    protected $guarded = ['*'];
    protected $casts = [
        'id_portal' => 'integer',
        'id_cliente' => 'integer',
        'id_festivo' => 'integer',
        'activo' => 'boolean',
        'es_laborado' => 'boolean',
    ];
}

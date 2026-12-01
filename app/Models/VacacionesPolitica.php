<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VacacionesPolitica extends Model
{
    protected $connection = 'portal_main';
    protected $table = 'vacaciones_politicas';
    public $timestamps = true;
    protected $guarded = ['*'];
    protected $casts = [
        'id_portal' => 'integer',
        'id_cliente' => 'integer',
        'auto_renewal_enabled' => 'boolean',
        'dias_adicionales' => 'integer',
        'version' => 'integer',
        'auto_renewal_activated_at' => 'datetime:Y-m-d H:i:s',
    ];
}

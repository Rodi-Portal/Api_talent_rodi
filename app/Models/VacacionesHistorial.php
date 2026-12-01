<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VacacionesHistorial extends Model
{
    protected $connection = 'portal_main';
    protected $table = 'vacaciones_historial';
    public $timestamps = false;
    protected $guarded = ['*'];
    protected $casts = [
        'periodo' => 'integer',
        'fecha_aniversario' => 'date:Y-m-d',
    ];
}

<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FestivoCatalogo extends Model
{
    protected $connection = 'portal_main';
    protected $table = 'festivos_catalogo';
    public $timestamps = true;
    protected $guarded = ['*'];
    protected $casts = [
        'id_portal' => 'integer',
        'fecha' => 'date:Y-m-d',
    ];
}

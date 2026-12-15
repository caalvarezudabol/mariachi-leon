<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Equipo de integrantes guardado con nombre (ej. "Oficiales"): personas y montos para cargar al crear un evento. */
class EquipoGuardado extends Model
{
    protected $table = 'equipos_guardados';

    protected $fillable = ['nombre', 'integrantes', 'user_id'];

    protected $casts = [
        'integrantes' => 'array',
    ];
}

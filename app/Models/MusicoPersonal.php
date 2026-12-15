<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MusicoPersonal extends Model
{
    protected $table = 'musicos_personal';

    protected $fillable = [
        'nombre',
        'apellido',
        'nombre_completo',
        'ci_nit',
        'tipo',
        'telefono',
        'email',
        'direccion',
        'estado',
        'observaciones',
        'modalidad_pago',
        'tarifa_evento',
        'sueldo_mensual',
        'va_en_todos_eventos',
        'cuenta_aparte',
        'user_id',
    ];

    protected $casts = [
        'tarifa_evento' => 'decimal:2',
        'sueldo_mensual' => 'decimal:2',
        'va_en_todos_eventos' => 'boolean',
        'cuenta_aparte' => 'boolean',
    ];

    public function assignments(): HasMany
    {
        return $this->hasMany(AssetAssignment::class, 'responsable_id');
    }

    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class, 'responsable_id');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(AssetReturn::class, 'responsable_id');
    }

    public function disposals(): HasMany
    {
        return $this->hasMany(AssetDisposal::class, 'responsable_id');
    }

    public function participaciones(): HasMany
    {
        return $this->hasMany(EventoParticipante::class, 'persona_id');
    }

    public function distribuciones(): HasMany
    {
        return $this->hasMany(DistribucionEconomica::class, 'persona_id');
    }

    public function plantillasServicios(): HasMany
    {
        return $this->hasMany(ServicioParticipante::class, 'persona_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
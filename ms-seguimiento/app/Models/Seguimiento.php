<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Seguimiento extends Model
{
    public const ESTADOS = [
        'registrada'  => 'Registrada',
        'en_revision' => 'En revisión',
        'aprobada'    => 'Aprobada',
        'rechazada'   => 'Rechazada',
        'finalizada'  => 'Finalizada',
    ];

    protected $table = 'seguimientos';

    protected $fillable = ['incapacidad_id', 'fecha', 'comentario', 'estado', 'usuario_responsable'];

    protected $casts = [
        'incapacidad_id' => 'integer',
        'fecha'          => 'date:Y-m-d',
    ];

    /**
     * Las fechas se devuelven en la hora local (APP_TIMEZONE), sin convertir a UTC.
     */
    protected function serializeDate(\DateTimeInterface $date): string
    {
        return $date->format('Y-m-d H:i:s');
    }
}

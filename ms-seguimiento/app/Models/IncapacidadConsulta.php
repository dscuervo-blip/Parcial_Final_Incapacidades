<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Vista de solo lectura de la tabla incapacidades de ms-incapacidades.
 * Se usa para comprobar que la incapacidad exista y validar el estado del seguimiento;
 * este microservicio nunca modifica incapacidades (el frontend actualiza el estado
 * llamando directamente a ms-incapacidades).
 */
class IncapacidadConsulta extends Model
{
    /** Mismo flujo de estados que usa ms-incapacidades. */
    public const TRANSICIONES = [
        'registrada'  => ['en_revision', 'rechazada'],
        'en_revision' => ['aprobada', 'rechazada'],
        'aprobada'    => ['finalizada'],
        'rechazada'   => [],
        'finalizada'  => [],
    ];

    protected $connection = 'incapacidades';

    protected $table = 'incapacidades';

    /**
     * Estados válidos para un seguimiento: el estado actual (solo un comentario)
     * o uno de los estados a los que la incapacidad puede pasar.
     *
     * @return string[]
     */
    public function estadosParaSeguimiento(): array
    {
        return [$this->estado, ...(self::TRANSICIONES[$this->estado] ?? [])];
    }

    public function save(array $options = []): bool
    {
        throw new LogicException('IncapacidadConsulta es de solo lectura.');
    }

    public function delete(): ?bool
    {
        throw new LogicException('IncapacidadConsulta es de solo lectura.');
    }
}

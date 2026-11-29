<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\IncapacidadConsulta;
use App\Models\SesionUsuario;
use App\Models\Seguimiento;
use DateTimeImmutable;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class SeguimientoController extends Controller
{
    private const COMENTARIO_MINIMO = 5;
    private const COMENTARIO_MAXIMO = 2000;

    /**
     * POST /seguimientos
     * Registra un seguimiento de una incapacidad.
     *
     * Cuerpo: {"incapacidad_id": 1, "fecha": "2026-06-02", "comentario": "...", "estado": "en_revision",
     *          "usuario_responsable": "admin"}  (fecha y usuario_responsable son opcionales)
     *
     * Si no se envía usuario_responsable se usa el usuario de la sesión.
     * La respuesta indica en "cambia_estado" si el frontend debe actualizar el estado de la
     * incapacidad en ms-incapacidades (los microservicios no se comunican entre sí).
     */
    public function store(Request $request, Response $response): Response
    {
        $entrada = (array) ($request->getParsedBody() ?? []);
        $sesion = $request->getAttribute('usuario');

        $datos = [
            'incapacidad_id'      => trim((string) ($entrada['incapacidad_id'] ?? '')),
            'fecha'               => trim((string) ($entrada['fecha'] ?? '')),
            'comentario'          => trim((string) ($entrada['comentario'] ?? '')),
            'estado'              => trim((string) ($entrada['estado'] ?? '')),
            'usuario_responsable' => trim((string) ($entrada['usuario_responsable'] ?? '')),
        ];
        $datos['fecha'] = $datos['fecha'] ?: date('Y-m-d');
        $datos['usuario_responsable'] = $datos['usuario_responsable'] ?: (string) $sesion['usuario'];

        [$errores, $incapacidad] = $this->validar($datos);
        if ($errores !== []) {
            return $this->json($response, false, 'Revise los datos del seguimiento.', ['errores' => $errores], 422);
        }

        $datos['incapacidad_id'] = (int) $datos['incapacidad_id'];
        $seguimiento = Seguimiento::create($datos);
        $cambiaEstado = $datos['estado'] !== $incapacidad->estado;

        return $this->json($response, true, 'Seguimiento registrado correctamente.', [
            'seguimiento'     => $seguimiento->fresh(),
            'estado_anterior' => $incapacidad->estado,
            'cambia_estado'   => $cambiaEstado,
        ], 201);
    }

    /**
     * @return array{0: array<string, string>, 1: IncapacidadConsulta|null}
     */
    private function validar(array $datos): array
    {
        $errores = [];
        $incapacidad = null;

        // La incapacidad debe existir (consulta de solo lectura a ms-incapacidades).
        if ($datos['incapacidad_id'] === '') {
            $errores['incapacidad_id'] = 'Seleccione la incapacidad.';
        } elseif (!ctype_digit($datos['incapacidad_id'])) {
            $errores['incapacidad_id'] = 'La incapacidad no es válida.';
        } else {
            $incapacidad = IncapacidadConsulta::find((int) $datos['incapacidad_id']);
            if ($incapacidad === null) {
                $errores['incapacidad_id'] = 'La incapacidad no existe.';
            }
        }

        // Fecha válida y no futura.
        $fecha = DateTimeImmutable::createFromFormat('!Y-m-d', $datos['fecha']);
        if ($fecha === false || $fecha->format('Y-m-d') !== $datos['fecha'] || $datos['fecha'] < '2000-01-01') {
            $errores['fecha'] = 'La fecha no es válida (formato AAAA-MM-DD).';
        } elseif ($fecha > new DateTimeImmutable('today')) {
            $errores['fecha'] = 'La fecha del seguimiento no puede ser futura.';
        }

        // Comentario obligatorio.
        $largo = mb_strlen($datos['comentario']);
        if ($largo === 0) {
            $errores['comentario'] = 'El comentario es obligatorio.';
        } elseif ($largo < self::COMENTARIO_MINIMO) {
            $errores['comentario'] = 'El comentario debe tener al menos ' . self::COMENTARIO_MINIMO . ' caracteres.';
        } elseif ($largo > self::COMENTARIO_MAXIMO) {
            $errores['comentario'] = 'Máximo ' . self::COMENTARIO_MAXIMO . ' caracteres.';
        }

        // Estado: el actual (solo comentario) o uno permitido por el flujo.
        if ($datos['estado'] === '') {
            $errores['estado'] = 'Seleccione el estado.';
        } elseif (!array_key_exists($datos['estado'], Seguimiento::ESTADOS)) {
            $errores['estado'] = 'El estado no es válido.';
        } elseif ($incapacidad !== null && !in_array($datos['estado'], $incapacidad->estadosParaSeguimiento(), true)) {
            $permitidos = array_map(fn (string $e): string => Seguimiento::ESTADOS[$e], $incapacidad->estadosParaSeguimiento());
            $errores['estado'] = sprintf(
                'La incapacidad está "%s"; el seguimiento solo puede quedar en: %s.',
                Seguimiento::ESTADOS[$incapacidad->estado],
                implode(', ', $permitidos)
            );
        }

        // El usuario responsable debe existir y estar activo (consulta de solo lectura a ms-auth).
        if (mb_strlen($datos['usuario_responsable']) > 100) {
            $errores['usuario_responsable'] = 'Máximo 100 caracteres.';
        } elseif (!SesionUsuario::where('usuario', $datos['usuario_responsable'])->where('estado', 'activo')->exists()) {
            $errores['usuario_responsable'] = 'El usuario responsable no existe o está inactivo.';
        }

        return [$errores, $incapacidad];
    }
}

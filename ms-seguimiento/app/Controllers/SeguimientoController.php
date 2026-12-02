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
     * GET /seguimientos
     * Lista general de seguimientos (los más recientes primero).
     * Filtros opcionales: ?incapacidad_id=&estado=&usuario=&fecha_desde=&fecha_hasta=
     */
    public function index(Request $request, Response $response): Response
    {
        $parametros = $request->getQueryParams();
        $leer = fn (string $clave): string => trim((string) ($parametros[$clave] ?? ''));

        $filtros = [
            'incapacidad_id' => $leer('incapacidad_id'),
            'estado'         => $leer('estado'),
            'usuario'        => $leer('usuario'),
            'fecha_desde'    => $leer('fecha_desde'),
            'fecha_hasta'    => $leer('fecha_hasta'),
        ];

        $errores = [];
        if ($filtros['incapacidad_id'] !== '' && !ctype_digit($filtros['incapacidad_id'])) {
            $errores['incapacidad_id'] = 'El id de la incapacidad debe ser numérico.';
        }
        if ($filtros['estado'] !== '' && !array_key_exists($filtros['estado'], Seguimiento::ESTADOS)) {
            $errores['estado'] = 'El estado no es válido.';
        }
        foreach (['fecha_desde' => 'La fecha inicial', 'fecha_hasta' => 'La fecha final'] as $campo => $nombre) {
            if ($filtros[$campo] !== '' && !$this->fechaValida($filtros[$campo])) {
                $errores[$campo] = "{$nombre} no es válida (formato AAAA-MM-DD).";
            }
        }
        if ($errores !== []) {
            return $this->json($response, false, 'Revise los filtros de búsqueda.', ['errores' => $errores], 422);
        }

        $seguimientos = Seguimiento::query()
            ->when($filtros['incapacidad_id'] !== '', fn ($q) => $q->where('incapacidad_id', (int) $filtros['incapacidad_id']))
            ->when($filtros['estado'] !== '', fn ($q) => $q->where('estado', $filtros['estado']))
            ->when($filtros['usuario'] !== '', fn ($q) => $q->where('usuario_responsable', 'like', '%' . $filtros['usuario'] . '%'))
            ->when($filtros['fecha_desde'] !== '', fn ($q) => $q->where('fecha', '>=', $filtros['fecha_desde']))
            ->when($filtros['fecha_hasta'] !== '', fn ($q) => $q->where('fecha', '<=', $filtros['fecha_hasta']))
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->get();

        $mensaje = $seguimientos->isEmpty()
            ? 'No se encontraron seguimientos con los filtros indicados.'
            : 'Seguimientos consultados correctamente.';

        return $this->json($response, true, $mensaje, [
            'total'        => $seguimientos->count(),
            'seguimientos' => $this->conResponsable($seguimientos),
        ]);
    }

    /**
     * GET /seguimientos/incapacidad/{id}
     * Historial completo de una incapacidad en orden cronológico, con el estado actual
     * de la incapacidad y el cambio de estado que produjo cada seguimiento.
     */
    public function historial(Request $request, Response $response, array $args): Response
    {
        $incapacidad = IncapacidadConsulta::find((int) $args['id']);

        if ($incapacidad === null) {
            return $this->json($response, false, 'La incapacidad no existe.', null, 404);
        }

        $seguimientos = Seguimiento::where('incapacidad_id', $incapacidad->id)
            ->orderBy('fecha')
            ->orderBy('id')
            ->get();

        // Marca en cada registro si cambió el estado respecto al seguimiento anterior.
        $anterior = null;
        $historial = array_map(function (array $seguimiento) use (&$anterior): array {
            $seguimiento['estado_anterior'] = $anterior;
            $seguimiento['cambio_estado'] = $anterior !== null && $anterior !== $seguimiento['estado'];
            $anterior = $seguimiento['estado'];

            return $seguimiento;
        }, $this->conResponsable($seguimientos));

        $mensaje = $seguimientos->isEmpty()
            ? 'La incapacidad todavía no tiene seguimientos.'
            : 'Historial consultado correctamente.';

        return $this->json($response, true, $mensaje, [
            'incapacidad'  => [
                'id'           => (int) $incapacidad->id,
                'empleado_id'  => (int) $incapacidad->empleado_id,
                'fecha_inicio' => substr((string) $incapacidad->fecha_inicio, 0, 10),
                'fecha_fin'    => substr((string) $incapacidad->fecha_fin, 0, 10),
                'estado'       => $incapacidad->estado,
            ],
            'total'        => count($historial),
            'seguimientos' => $historial,
        ]);
    }

    /**
     * Agrega a cada seguimiento el nombre del usuario responsable (consulta de solo lectura a ms-auth).
     */
    private function conResponsable($seguimientos): array
    {
        $nombres = SesionUsuario::whereIn('usuario', $seguimientos->pluck('usuario_responsable')->unique()->all())
            ->pluck('nombre', 'usuario');

        return $seguimientos->map(fn (Seguimiento $seguimiento): array => $seguimiento->toArray() + [
            'responsable_nombre' => $nombres[$seguimiento->usuario_responsable] ?? $seguimiento->usuario_responsable,
        ])->all();
    }

    private function fechaValida(string $valor): bool
    {
        $fecha = DateTimeImmutable::createFromFormat('!Y-m-d', $valor);

        return $fecha !== false && $fecha->format('Y-m-d') === $valor;
    }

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

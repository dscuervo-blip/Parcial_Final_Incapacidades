<?php

declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Psr7\Response as SlimResponse;

/**
 * Si la petición dice ser JSON pero el cuerpo está mal formado, responde 400
 * en lugar de tratarla como si no tuviera datos.
 */
class JsonInvalidoMiddleware implements MiddlewareInterface
{
    public function process(Request $request, RequestHandler $handler): Response
    {
        $tipo = strtolower($request->getHeaderLine('Content-Type'));

        if (str_contains($tipo, 'application/json')) {
            $cuerpo = $request->getBody();
            $texto = trim((string) $cuerpo);
            $cuerpo->rewind();

            if ($texto !== '') {
                json_decode($texto);

                if (json_last_error() !== JSON_ERROR_NONE) {
                    $respuesta = new SlimResponse(400);
                    $respuesta->getBody()->write(json_encode([
                        'ok'      => false,
                        'mensaje' => 'El cuerpo de la petición no es un JSON válido.',
                        'data'    => null,
                    ], JSON_UNESCAPED_UNICODE));

                    return $respuesta->withHeader('Content-Type', 'application/json');
                }
            }
        }

        return $handler->handle($request);
    }
}

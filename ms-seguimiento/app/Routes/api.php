<?php

declare(strict_types=1);

use App\Controllers\HomeController;
use App\Controllers\SeguimientoController;
use App\Controllers\SesionController;
use App\Middleware\AuthMiddleware;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

return function (App $app): void {
    // Ruta de prueba (pública)
    $app->get('/', [HomeController::class, 'index']);

    // Rutas protegidas: requieren token y sesión activa
    $app->group('', function (RouteCollectorProxy $grupo): void {
        $grupo->get('/sesion', [SesionController::class, 'actual']);
    })->add(new AuthMiddleware());

    // Seguimiento de incapacidades: solo administrador y gestión humana
    $app->group('/seguimientos', function (RouteCollectorProxy $grupo): void {
        $grupo->get('', [SeguimientoController::class, 'index']);
        $grupo->get('/incapacidad/{id:[0-9]+}', [SeguimientoController::class, 'historial']);
        $grupo->post('', [SeguimientoController::class, 'store']);
    })->add(new AuthMiddleware(['administrador', 'gestion_humana']));
};

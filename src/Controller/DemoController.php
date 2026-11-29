<?php

namespace App\Controller;

use App\Service\DemoService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Annotation\Route;

/** "Probar sin registrarme": salir de la tienda de ejemplo la borra (ver DemoService). */
#[Route('/api/demo')]
class DemoController extends BaseController
{
    #[Route('/salir', name: 'app_demo_salir', methods: ['POST'])]
    public function salir(DemoService $demo): JsonResponse
    {
        $usuario = $this->tenant()->usuario();
        if (!$usuario || !DemoService::esDemo($usuario->get_email())) {
            return $this->respuesta(403, [], ['Solo para la tienda de ejemplo.'], 403);
        }
        try {
            $demo->borrar($usuario->get_email(), (int) $this->idNegocioUsuarioActual());
        } catch (\Throwable $th) {
            // Si falla, la borra igual la limpieza automática.
            error_log('Demo salir: ' . $th->getMessage());
        }
        return $this->respuesta(200, [true], []);
    }
}

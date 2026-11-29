<?php

namespace App\EventListener;

use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sesión de soporte (un administrador de Kontia viendo la cuenta de un cliente,
 * ver AdminController::verComo): solo se puede consultar. Cualquier pedido que
 * cambie algo responde 403 con el código "solo_lectura".
 */
class SoporteListener implements EventSubscriberInterface
{
    public function __construct(private JWTEncoderInterface $encoder)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // Antes que el resto: no hace falta saber quién es, alcanza con la marca del token.
        return [KernelEvents::REQUEST => ['alPedir', 9]];
    }

    public function alPedir(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }
        $auth = (string) $request->headers->get('Authorization', '');
        if (!str_starts_with($auth, 'Bearer ')) {
            return;
        }
        try {
            $payload = $this->encoder->decode(substr($auth, 7));
        } catch (\Throwable $th) {
            // Token inválido o vencido: lo resuelve el firewall como siempre.
            return;
        }
        if (!empty($payload['soporte'])) {
            $event->setResponse(new JsonResponse([
                'estado' => 403,
                'errores' => ['Estás viendo la cuenta de un cliente en modo soporte: solo se puede mirar, no cambiar nada.'],
                'datos' => ['codigo' => 'solo_lectura'],
            ], 403));
        }
    }
}

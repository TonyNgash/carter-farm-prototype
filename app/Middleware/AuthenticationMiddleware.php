<?php
declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;

final class AuthenticationMiddleware implements MiddlewareInterface
{
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $auth = $_SESSION['auth'] ?? null;

        $isAuthenticated = is_array($auth)
            && isset($auth['user_id'], $auth['farm_id'])
            && is_int($auth['user_id'])
            && $auth['user_id'] > 0
            && is_int($auth['farm_id'])
            && $auth['farm_id'] > 0;

        if (!$isAuthenticated) {
            $response = (new ResponseFactory())->createResponse(303);

            return $response->withHeader('Location', '/login');
        }

        return $handler->handle($request);
    }
}

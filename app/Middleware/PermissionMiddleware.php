<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Services\AuthorizationService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Views\Twig;

final class PermissionMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly string $permission
    ) {
    }

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $auth = $_SESSION['auth'] ?? null;

        $validSession = is_array($auth)
            && isset($auth['user_id'], $auth['farm_id'])
            && is_int($auth['user_id'])
            && $auth['user_id'] > 0
            && is_int($auth['farm_id'])
            && $auth['farm_id'] > 0;

        if (!$validSession) {
            return (new ResponseFactory())->createResponse(401);
        }

        $allowed = $this->authorization->hasPermission(
            $auth['user_id'],
            $auth['farm_id'],
            $this->permission
        );

        if (!$allowed) {
            $response = (new ResponseFactory())->createResponse(403);

            return Twig::fromRequest($request)->render(
                $response,
                'pages/errors/403.twig'
            )->withStatus(403);
        }

        return $handler->handle($request);
    }
}

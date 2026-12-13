<?php
declare(strict_types=1);

use App\Core\Database;
use App\Middleware\AuthenticationMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Security\CsrfTokenManager;
use App\Services\AuthorizationService;
use App\Services\MilkEligibilityService;
use App\Services\MilkProductionService;
use Slim\Views\Twig;

return function ($app): void {
    $projectRoot = dirname(__DIR__, 2);
    $database = new Database(require $projectRoot . '/config/database.php');
    $pdo = $database->getConnection();
    $authorization = new AuthorizationService($pdo);
    $eligibility = new MilkEligibilityService($pdo);
    $service = new MilkProductionService($pdo, $eligibility);

    $app->get('/milk', function ($request, $response) use ($pdo, $service, $authorization, $eligibility) {
        $auth = $_SESSION['auth'] ?? [];
        $userId = (int) ($auth['user_id'] ?? 0);
        $farmId = (int) ($auth['farm_id'] ?? 0);

        $userStatement = $pdo->prepare("SELECT id, farm_id, full_name, username, email, status
            FROM users WHERE id = :user_id AND farm_id = :farm_id AND status = 'active' LIMIT 1");
        $userStatement->execute(['user_id' => $userId, 'farm_id' => $farmId]);
        $user = $userStatement->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            unset($_SESSION['auth']);
            session_regenerate_id(true);
            return $response->withHeader('Location', '/login')->withStatus(303);
        }

        $farmStatement = $pdo->prepare('SELECT id, name, currency_code, timezone, measurement_system FROM farms WHERE id = :farm_id LIMIT 1');
        $farmStatement->execute(['farm_id' => $farmId]);
        $farm = $farmStatement->fetch(PDO::FETCH_ASSOC);
        if (!$farm) {
            unset($_SESSION['auth']);
            session_regenerate_id(true);
            return $response->withHeader('Location', '/login')->withStatus(303);
        }

        $periods = $service->getPeriods($farmId);
        $recentSessions = $service->getRecentSessions($farmId);
        $eligibleCount = count($eligibility->getEligibleAnimals($farmId));
        $productionSummary = $service->getProductionSummary($farmId);
        $csrf = new CsrfTokenManager();
        $flashError = $_SESSION['milk_flash_error'] ?? null;
        $flashSuccess = $_SESSION['milk_flash_success'] ?? null;
        unset($_SESSION['milk_flash_error'], $_SESSION['milk_flash_success']);
        $canRecordMilk = $authorization->hasPermission($userId, $farmId, 'milk.create');

        return Twig::fromRequest($request)->render($response, 'pages/user/milk/index.twig', [
            'user' => $user,
            'farm' => $farm,
            'periods' => $periods,
            'recent_sessions' => $recentSessions,
            'eligible_count' => $eligibleCount,
            'production_summary' => $productionSummary,
            'today' => (new \DateTimeImmutable('now', new \DateTimeZone($farm['timezone'])))->format('Y-m-d'),
            'csrf_token' => $csrf->getToken(),
            'current_page' => 'milk',
            'page_title' => 'Milk Production',
            'can_record_milk' => $canRecordMilk,
            'flash_error' => $flashError,
            'flash_success' => $flashSuccess,
        ]);
    })
        ->add(new PermissionMiddleware($authorization, 'milk.view'))
        ->add(new AuthenticationMiddleware())
        ->setName('milk.index');

    $app->post('/milk/sessions', function ($request, $response) use ($authorization, $service) {
        $data = $request->getParsedBody();
        $data = is_array($data) ? $data : [];
        $csrf = new CsrfTokenManager();
        if (!$csrf->isValid(is_string($data['_csrf_token'] ?? null) ? $data['_csrf_token'] : null)) {
            $_SESSION['milk_flash_error'] = 'Your session could not be verified. Refresh the page and try again.';
            return $response->withHeader('Location', '/milk')->withStatus(303);
        }

        $auth = $_SESSION['auth'] ?? [];
        $userId = (int) ($auth['user_id'] ?? 0);
        $farmId = (int) ($auth['farm_id'] ?? 0);
        if (!$authorization->hasPermission($userId, $farmId, 'milk.create')) {
            return $response->withHeader('Location', '/dashboard')->withStatus(303);
        }

        try {
            $date = $data['recording_date'] ?? '';
            $periodId = filter_var($data['period_id'] ?? null, FILTER_VALIDATE_INT);
            if (!is_string($date) || $periodId === false) {
                throw new InvalidArgumentException('Choose a valid date and milking period.');
            }
            $session = $service->createOrResumeDraft($farmId, $userId, $date, (int) $periodId);
            return $response->withHeader('Location', '/milk/sessions/' . $session['id'])->withStatus(303);
        } catch (Throwable $exception) {
            error_log('CARTER FARM milk session creation: ' . $exception->getMessage());
            $_SESSION['milk_flash_error'] = $exception instanceof InvalidArgumentException
                ? $exception->getMessage()
                : 'We could not create the milk recording session. Please try again.';
            return $response->withHeader('Location', '/milk')->withStatus(303);
        }
    })
        ->add(new AuthenticationMiddleware())
        ->setName('milk.session.create');

    $app->get('/milk/sessions/{id:[0-9]+}', function ($request, $response, $args) use ($pdo, $service, $authorization) {
        $auth = $_SESSION['auth'] ?? [];
        $userId = (int) ($auth['user_id'] ?? 0);
        $farmId = (int) ($auth['farm_id'] ?? 0);
        $userStatement = $pdo->prepare("SELECT id, farm_id, full_name, username, email, status
            FROM users WHERE id = :user_id AND farm_id = :farm_id AND status = 'active' LIMIT 1");
        $userStatement->execute(['user_id' => $userId, 'farm_id' => $farmId]);
        $user = $userStatement->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            unset($_SESSION['auth']);
            session_regenerate_id(true);
            return $response->withHeader('Location', '/login')->withStatus(303);
        }
        $farmStatement = $pdo->prepare('SELECT id, name, currency_code, timezone, measurement_system FROM farms WHERE id = :farm_id LIMIT 1');
        $farmStatement->execute(['farm_id' => $farmId]);
        $farm = $farmStatement->fetch(PDO::FETCH_ASSOC);
        if (!$farm) {
            return $response->withHeader('Location', '/login')->withStatus(303);
        }

        try {
            // Reconcile the roster every time a draft is opened. Completed/discarded
            // sessions are returned unchanged by this method.
            $session = $service->refreshDraftRoster($farmId, (int) $args['id']);
        } catch (Throwable $exception) {
            return $response->withHeader('Location', '/milk')->withStatus(303);
        }

        $csrf = new CsrfTokenManager();
        $flashError = $_SESSION['milk_flash_error'] ?? null;
        $flashSuccess = $_SESSION['milk_flash_success'] ?? null;
        unset($_SESSION['milk_flash_error'], $_SESSION['milk_flash_success']);

        return Twig::fromRequest($request)->render($response, 'pages/user/milk/session.twig', [
            'user' => $user,
            'farm' => $farm,
            'session' => $session,
            'csrf_token' => $csrf->getToken(),
            'current_page' => 'milk',
            'page_title' => 'Milk Recording',
            'can_record_milk' => $session['status'] === 'draft'
                && $authorization->hasPermission($userId, $farmId, 'milk.create'),
            'flash_error' => $flashError,
            'flash_success' => $flashSuccess,
        ]);
    })
        ->add(new PermissionMiddleware($authorization, 'milk.view'))
        ->add(new AuthenticationMiddleware())
        ->setName('milk.session.show');

    $app->post('/milk/sessions/{id:[0-9]+}/save', function ($request, $response, $args) use ($authorization, $service) {
        $data = $request->getParsedBody();
        $data = is_array($data) ? $data : [];
        $csrf = new CsrfTokenManager();
        $sessionId = (int) $args['id'];
        if (!$csrf->isValid(is_string($data['_csrf_token'] ?? null) ? $data['_csrf_token'] : null)) {
            $_SESSION['milk_flash_error'] = 'Your session could not be verified. Refresh the page and try again.';
            return $response->withHeader('Location', '/milk/sessions/' . $sessionId)->withStatus(303);
        }

        $auth = $_SESSION['auth'] ?? [];
        $userId = (int) ($auth['user_id'] ?? 0);
        $farmId = (int) ($auth['farm_id'] ?? 0);
        if (!$authorization->hasPermission($userId, $farmId, 'milk.create')) {
            return $response->withHeader('Location', '/dashboard')->withStatus(303);
        }

        try {
            $entries = $data['entries'] ?? [];
            if (!is_array($entries)) {
                throw new InvalidArgumentException('The submitted milk entries are invalid.');
            }

            $service->saveDraft($farmId, $userId, $sessionId, $entries);
            if (($data['_action'] ?? 'save') === 'complete') {
                $service->completeSession($farmId, $userId, $sessionId);
                $_SESSION['milk_flash_success'] = 'Milk recording completed. This is now an official production record.';
            } else {
                $_SESSION['milk_flash_success'] = 'Draft saved successfully.';
            }
        } catch (Throwable $exception) {
            error_log('CARTER FARM milk draft save/complete: ' . $exception->getMessage());
            $_SESSION['milk_flash_error'] = $exception instanceof InvalidArgumentException
                ? $exception->getMessage()
                : 'We could not save this recording. Please try again.';
        }
        return $response->withHeader('Location', '/milk/sessions/' . $sessionId)->withStatus(303);
    })
        ->add(new AuthenticationMiddleware())
        ->setName('milk.session.save');

    $app->post('/milk/sessions/{id:[0-9]+}/discard', function ($request, $response, $args) use ($authorization, $service) {
        $data = $request->getParsedBody();
        $data = is_array($data) ? $data : [];
        $csrf = new CsrfTokenManager();
        $sessionId = (int) $args['id'];
        if (!$csrf->isValid(is_string($data['_csrf_token'] ?? null) ? $data['_csrf_token'] : null)) {
            $_SESSION['milk_flash_error'] = 'Your session could not be verified. Refresh the page and try again.';
            return $response->withHeader('Location', '/milk/sessions/' . $sessionId)->withStatus(303);
        }

        $auth = $_SESSION['auth'] ?? [];
        $userId = (int) ($auth['user_id'] ?? 0);
        $farmId = (int) ($auth['farm_id'] ?? 0);
        if (!$authorization->hasPermission($userId, $farmId, 'milk.create')) {
            return $response->withHeader('Location', '/dashboard')->withStatus(303);
        }

        $redirectTarget = '/milk/sessions/' . $sessionId;
        try {
            $reason = $data['discard_reason'] ?? null;
            if ($reason !== null && !is_string($reason)) {
                throw new InvalidArgumentException('Enter a valid discard reason.');
            }
            $service->discardDraft($farmId, $userId, $sessionId, $reason);
            $_SESSION['milk_flash_success'] = 'Draft discarded. It has been retained for record history and excluded from production totals.';
            $redirectTarget = '/milk';
        } catch (Throwable $exception) {
            error_log('CARTER FARM milk draft discard: ' . $exception->getMessage());
            $_SESSION['milk_flash_error'] = $exception instanceof InvalidArgumentException
                ? $exception->getMessage()
                : 'We could not discard this draft. Please try again.';
        }
        return $response->withHeader('Location', $redirectTarget)->withStatus(303);
    })
        ->add(new AuthenticationMiddleware())
        ->setName('milk.session.discard');
};

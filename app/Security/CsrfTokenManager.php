<?php
declare(strict_types=1);

namespace App\Security;

use RuntimeException;

final class CsrfTokenManager
{
    private const SESSION_KEY = '_csrf_token';

    /**
     * Return the current session's CSRF token.
     * Create one if it does not exist.
     */
    public function getToken(): string
    {
        $this->ensureSessionIsActive();

        $token = $_SESSION[self::SESSION_KEY] ?? null;

        if (
            !is_string($token)
            || strlen($token) !== 64
        ) {
            $token = bin2hex(random_bytes(32));

            $_SESSION[self::SESSION_KEY] = $token;
        }

        return $token;
    }

    /**
     * Verify a submitted token against the session token.
     */
    public function isValid(?string $submittedToken): bool
    {
        $this->ensureSessionIsActive();

        $sessionToken = $_SESSION[self::SESSION_KEY] ?? null;

        if (
            !is_string($submittedToken)
            || !is_string($sessionToken)
            || strlen($sessionToken) !== 64
        ) {
            return false;
        }

        return hash_equals($sessionToken, $submittedToken);
    }

    /**
     * Replace the current token.
     */
    public function regenerateToken(): string
    {
        $this->ensureSessionIsActive();

        unset($_SESSION[self::SESSION_KEY]);

        return $this->getToken();
    }

    private function ensureSessionIsActive(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            throw new RuntimeException(
                'A PHP session must be active before using CSRF protection.'
            );
        }
    }
}

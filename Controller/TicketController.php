<?php

namespace Kanboard\Plugin\Realtime\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\Realtime\Model\ClientIp;
use Kanboard\Plugin\Realtime\Model\TicketThrottle;

/**
 * POST /realtime/ticket mints a single-use joist-events stream ticket.
 *
 * - With "Authorization: Basic user:personal-token" (agents, the doorbell): a ticket for
 *   that user's own channel (kb:<id>) and no topics. No session, no CSRF.
 * - From a signed-in browser with the reusable CSRF token: a ticket for the user's channel
 *   plus the "project:<id>" topics of their active projects (live board updates).
 *
 * Bad tokens are throttled per IP and IP+username (TicketThrottle), never through Kanboard's
 * account lock. A signed-in session wins over a header (a site behind a Basic-auth proxy keeps working).
 * The route is public so token callers reach it; this controller does its own checks.
 */
final class TicketController extends BaseController
{
    private const TIMEOUT_MS = 1000;

    public function ticket(): void
    {
        if (!$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        if (!$this->userSession->isLogged()) {
            $this->tokenTicket(trim((string) $this->request->getHeader('Authorization')));
            return;
        }

        $this->checkReusableCSRFParam();
        $userId = (int) $this->userSession->getId();
        $topics = array_values(array_map(
            static fn ($id) => 'project:'.$id,
            $this->projectPermissionModel->getActiveProjectIds($userId)
        ));
        $this->mint($userId, (string) $this->userSession->getRole(), $topics);
    }

    private function mint(int $userId, string $role, array $topics): void
    {
        $hub = $this->container['realtimeHub'];
        $result = $hub?->post('/v1/tickets', ['user' => 'kb:'.$userId, 'role' => $role, 'topics' => $topics], self::TIMEOUT_MS);
        if (!is_string($result['ticket'] ?? null)) {
            $this->response->json(['error' => 'Realtime hub unavailable'], 503);
            return;
        }
        $this->response->withHeader('Cache-Control', 'no-store')->json(['ticket' => $result['ticket'], 'topics' => $topics], 200);
    }

    /**
     * A ticket for the user a Basic personal-token header names, the way Kanboard's API checks it. A bad token
     * is logged for fail2ban and charged to TicketThrottle, never to Kanboard's account lock or IP captcha
     * (strangers could otherwise lock anyone out of the web login). A web-locked user stays refused.
     */
    private function tokenTicket(string $authorization): void
    {
        $credentials = self::credentials($authorization);
        if ($credentials === null) {
            $this->response->json(['error' => 'Unauthorized'], 401);
            return;
        }
        [$username, $token] = $credentials;
        $ipAddress = ClientIp::fromRequest($this->request) ?? '';
        $throttle = new TicketThrottle($this->db->getConnection());
        // Reserved before the token is checked; a web-locked user goes through the same path as a bad token.
        $reservation = $throttle->reserve($ipAddress, $username);
        if ($reservation === null) {
            $this->response->withHeader('Retry-After', (string) TicketThrottle::WINDOW)->json(['error' => 'Too many attempts'], 429);
            return;
        }
        // Credentials the database cannot take (not UTF-8, or NUL) match no account and never reach it. The token
        // lookup runs before the lock check, so locked, unknown and wrong-token callers do the same database work.
        $usable = TicketThrottle::usable($username) && TicketThrottle::usable($token);
        $user = !$usable ? null : $this->db->table(UserModel::TABLE)
            ->columns('id', 'role')
            ->eq('username', $username)
            ->eq('api_access_token', $token)
            ->notNull('api_access_token')
            ->eq('is_active', 1)
            ->findOne();
        if (!empty($user) && $this->userLockingModel->isLocked($username)) {
            $user = null;
        }
        if (empty($user)) {
            $throttle->fail($reservation);
            error_log('Kanboard: user '.self::loggable($username).' authentication failure with IP address: '.($ipAddress ?: 'Unknown'));
            $this->response->json(['error' => 'Unauthorized'], 401);
            return;
        }
        $throttle->release($reservation);
        $this->mint((int) $user['id'], (string) $user['role'], []);
    }

    /** @return array{string, string}|null */
    private static function credentials(string $authorization): ?array
    {
        if (!preg_match('/^Basic\s+([A-Za-z0-9+\/=]+)$/D', $authorization, $match)) {
            return null;
        }
        $pair = base64_decode($match[1], true);
        if ($pair === false || !str_contains($pair, ':')) {
            return null;
        }
        [$username, $token] = explode(':', $pair, 2);
        return $username === '' || $token === '' ? null : [$username, $token];
    }

    /** A username with no control, format or line/paragraph separator characters; invalid UTF-8 as hex. */
    private static function loggable(string $username): string
    {
        if (!mb_check_encoding($username, 'UTF-8')) {
            return 'hex:'.bin2hex($username);
        }
        return (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', '', $username);
    }
}

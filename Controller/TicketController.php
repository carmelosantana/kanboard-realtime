<?php

namespace Kanboard\Plugin\Realtime\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Model\UserModel;

/**
 * POST /realtime/ticket mints a single-use joist-events stream ticket.
 *
 * - With "Authorization: Basic user:personal-token" (agents, the doorbell): a ticket for
 *   that user's own channel (kb:<id>) and no topics. No session, no CSRF.
 * - From a signed-in browser with the reusable CSRF token: a ticket for the user's channel
 *   plus the "project:<id>" topics of their active projects (live board updates).
 *
 * Bad tokens count towards the same lockout and IP captcha as the login form, and a good
 * one resets the user's count. A signed-in session wins over a header (a site behind a Basic-auth proxy keeps working).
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
            $user = $this->tokenUser(trim((string) $this->request->getHeader('Authorization')));
            if ($user === null) {
                $this->response->json(['error' => 'Unauthorized'], 401);
                return;
            }
            $this->mint((int) $user['id'], (string) $user['role'], []);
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

    /** The user a Basic personal-token header names, the way Kanboard's API checks it. */
    private function tokenUser(string $authorization): ?array
    {
        if (!preg_match('/^Basic\s+([A-Za-z0-9+\/=]+)$/D', $authorization, $match)) {
            return null;
        }
        $pair = base64_decode($match[1], true);
        if ($pair === false || !str_contains($pair, ':')) {
            return null;
        }
        [$username, $token] = explode(':', $pair, 2);
        if ($username === '' || $token === '' || $this->userLockingModel->isLocked($username)) {
            return null;
        }
        $user = $this->db->table(UserModel::TABLE)
            ->columns('id', 'role')
            ->eq('username', $username)
            ->eq('api_access_token', $token)
            ->notNull('api_access_token')
            ->eq('is_active', 1)
            ->findOne();
        if (empty($user)) {
            $this->failed($username);
            return null;
        }
        $this->userLockingModel->resetFailedLogin($username);
        return $user;
    }

    /** What Kanboard's AuthSubscriber::onLoginFailure does for the login form. */
    private function failed(string $username): void
    {
        $ipAddress = $this->request->getIpAddress();
        $this->captchaModel->incrementFailedLogin($ipAddress);
        // Logged for fail2ban, like the login form. Control characters are stripped so a username cannot forge a line.
        error_log('Kanboard: user '.preg_replace('/[\x00-\x1f\x7f]/', '', $username).' authentication failure with IP address: '.$ipAddress);
        $this->userLockingModel->incrementFailedLogin($username);
        if ($this->userLockingModel->getFailedLogin($username) > BRUTEFORCE_LOCKDOWN) {
            $this->userLockingModel->lock($username, BRUTEFORCE_LOCKDOWN_DURATION);
        }
    }
}

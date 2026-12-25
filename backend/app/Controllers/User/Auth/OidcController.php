<?php

/*
 * This file is part of FeatherPanel.
 *
 * Copyright (C) 2025 MythicalSystems Studios
 * Copyright (C) 2025 FeatherPanel Contributors
 * Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See the LICENSE file or <https://www.gnu.org/licenses/>.
 */

namespace App\Controllers\User\Auth;

use App\App;
use App\Chat\User;
use App\Cache\Cache;
use App\Chat\SsoIdentity;
use App\Helpers\VpnGuard;
use App\Helpers\AccountBan;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Config\ConfigInterface;
use App\Helpers\OAuthStateCookie;
use App\Helpers\PanelIpBlockGuard;
use App\CloudFlare\CloudFlareRealIP;
use App\Helpers\OidcIdTokenVerifier;
use App\Helpers\EmailDomainValidator;
use App\Services\Auth\OAuthRoleMapper;
use App\Services\Webhooks\WebhookPayloads;
use App\Helpers\AbuseIPDBRegistrationGuard;
use App\Services\Webhooks\WebhookDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;

#[OA\Schema(
    schema: 'OidcLoginState',
    type: 'object',
    properties: [
        new OA\Property(property: 'state', type: 'string', description: 'CSRF state parameter'),
        new OA\Property(property: 'nonce', type: 'string', description: 'OIDC nonce for ID token'),
    ]
)]
class OidcController
{
    /**
     * Initiate OIDC login by redirecting to the provider's authorization endpoint.
     *
     * GET /api/user/auth/oidc/login.
     */
    #[OA\Get(
        path: '/api/user/auth/oidc/login',
        summary: 'Initiate OIDC login',
        description: 'Redirects the user to the configured OpenID Connect (OIDC) provider.',
        tags: ['User - Authentication']
    )]
    public function login(Request $request): RedirectResponse
    {
        return $this->startOidcFlow($request);
    }

    /**
     * Initiate OIDC account linking for an authenticated user.
     *
     * GET /api/user/auth/oidc/link.
     */
    public function link(Request $request): RedirectResponse
    {
        $user = $request->attributes->get('user');
        if (!$user || empty($user['uuid'])) {
            return new RedirectResponse('/auth/login?redirect=' . urlencode('/dashboard/account?tab=settings'));
        }

        return $this->startOidcFlow($request, (string) $user['uuid']);
    }

    /**
     * Handle OIDC callback, exchange code for tokens, validate ID token, and log the user in.
     *
     * GET /api/user/auth/oidc/callback.
     */
    #[OA\Get(
        path: '/api/user/auth/oidc/callback',
        summary: 'OIDC callback',
        description: 'Handles the OpenID Connect (OIDC) callback and logs the user in.',
        tags: ['User - Authentication']
    )]
    public function callback(Request $request): RedirectResponse | Response
    {
        $app = App::getInstance(true);
        $code = $request->query->get('code');
        $state = $request->query->get('state');
        $error = $request->query->get('error');

        if ($error) {
            return new RedirectResponse('/auth/login?error=oidc_error');
        }

        if (!$state || !is_string($state)) {
            return new RedirectResponse('/auth/login?error=oidc_invalid_state');
        }

        $cached = Cache::get('oidc_state_' . $state);
        if (!is_array($cached) || !isset($cached['nonce'], $cached['provider_uuid']) || !OAuthStateCookie::matches($request, $state)) {
            return new RedirectResponse('/auth/login?error=oidc_invalid_state');
        }

        if (!$code || !is_string($code)) {
            return new RedirectResponse('/auth/login?error=oidc_missing_code');
        }

        $isLinkFlow = isset($cached['link_user_uuid']) && is_string($cached['link_user_uuid']) && $cached['link_user_uuid'] !== '';

        Cache::forget('oidc_state_' . $state);

        $providerUuid = (string) $cached['provider_uuid'];
        $provider = \App\Chat\OidcProvider::getProviderByUuid($providerUuid);
        if (!$provider || ($provider['enabled'] ?? 'true') !== 'true') {
            return $this->oidcErrorRedirect('oidc_provider_not_found', $isLinkFlow);
        }

        $issuerUrl = rtrim((string) $provider['issuer_url'], '/');
        $clientId = (string) $provider['client_id'];
        $clientSecretRaw = $provider['client_secret'] ?? '';
        if ($clientSecretRaw === '') {
            return $this->oidcErrorRedirect('oidc_not_configured', $isLinkFlow);
        }
        try {
            $clientSecret = $app->decryptValue((string) $clientSecretRaw);
        } catch (\Throwable $e) {
            $app->getLogger()->warning('OIDC client_secret decryption failed: ' . $e->getMessage());
            $clientSecret = (string) $clientSecretRaw;
        }

        if ($issuerUrl === '' || $clientId === '' || $clientSecret === '') {
            return $this->oidcErrorRedirect('oidc_not_configured', $isLinkFlow);
        }

        $discoveryUrl = $issuerUrl . '/.well-known/openid-configuration';
        $discovery = $this->fetchJson($discoveryUrl);
        if (!is_array($discovery) || !isset($discovery['token_endpoint'])) {
            return $this->oidcErrorRedirect('oidc_discovery_failed', $isLinkFlow);
        }

        $tokenEndpoint = $discovery['token_endpoint'];
        $redirectUri = $app->getConfig()->getSetting(ConfigInterface::APP_URL, '') . '/api/user/auth/oidc/callback';

        $basePostFields = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
        ];
        if (isset($cached['code_verifier']) && is_string($cached['code_verifier']) && $cached['code_verifier'] !== '') {
            $basePostFields['code_verifier'] = $cached['code_verifier'];
        }

        $supportedTokenAuthMethods = $discovery['token_endpoint_auth_methods_supported'] ?? null;
        $tokenAuthMethods = ['client_secret_basic'];
        if (is_array($supportedTokenAuthMethods)) {
            $tokenAuthMethods = [];
            foreach (['client_secret_basic', 'client_secret_post'] as $method) {
                if (in_array($method, $supportedTokenAuthMethods, true)) {
                    $tokenAuthMethods[] = $method;
                }
            }
            if ($tokenAuthMethods === []) {
                $tokenAuthMethods = ['client_secret_basic', 'client_secret_post'];
            }
        } else {
            $tokenAuthMethods[] = 'client_secret_post';
        }

        $tokenResponse = false;
        $httpCode = 0;
        $curlErr = 0;
        $curlErrMsg = '';
        $tokenAuthMethod = $tokenAuthMethods[0];

        foreach ($tokenAuthMethods as $method) {
            $postFields = $basePostFields;
            $headers = ['Content-Type: application/x-www-form-urlencoded'];

            if ($method === 'client_secret_post') {
                $postFields['client_id'] = $clientId;
                $postFields['client_secret'] = $clientSecret;
            } else {
                $basicCredentials = base64_encode(rawurlencode($clientId) . ':' . rawurlencode($clientSecret));
                $headers[] = 'Authorization: Basic ' . $basicCredentials;
            }

            $ch = curl_init($tokenEndpoint);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            $tokenResponse = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_errno($ch);
            $curlErrMsg = curl_error($ch);
            $ch = null;
            $tokenAuthMethod = $method;

            if ($curlErr === 0 && $tokenResponse !== false && $httpCode >= 200 && $httpCode < 300) {
                break;
            }

            $responseSnippet = substr((string) $tokenResponse, 0, 500);
            $app->getLogger()->warning(
                'OIDC token request using ' . $method . ' failed with HTTP ' . $httpCode . '. Response: ' . $responseSnippet
            );
        }
        if ($curlErr !== 0 || $tokenResponse === false) {
            $app->getLogger()->warning(
                'OIDC token request using ' . $tokenAuthMethod . ' failed: ' . ($curlErrMsg ?: 'Unknown cURL error')
            );

            return $this->oidcErrorRedirect('oidc_token_failed', $isLinkFlow);
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            $responseSnippet = substr((string) $tokenResponse, 0, 500);
            $app->getLogger()->warning(
                'OIDC token endpoint returned HTTP ' . $httpCode . ' using ' . $tokenAuthMethod . '. Response: ' . $responseSnippet
            );

            return $this->oidcErrorRedirect('oidc_token_failed', $isLinkFlow);
        }
        $tokenData = json_decode($tokenResponse ?: '', true);

        if (!is_array($tokenData) || !isset($tokenData['id_token'])) {
            return $this->oidcErrorRedirect('oidc_token_failed', $isLinkFlow);
        }

        $idToken = $tokenData['id_token'];
        if (!is_string($idToken)) {
            return $this->oidcErrorRedirect('oidc_invalid_id_token', $isLinkFlow);
        }

        // FP-6: verify the signature against the JWKS of the issuer (and the
        // exp/iat/nbf claims) before the claims are used at all. If the token
        // cannot be checked (no jwks_uri, unsupported algorithm, JWKS down) the
        // login keeps working like before, but the fact that the signature stayed
        // unverified is logged loudly.
        $tokenVerification = OidcIdTokenVerifier::verify(
            $idToken,
            is_array($discovery) ? $discovery : [],
            $clientSecret
        );
        $claims = $tokenVerification['claims'];
        if (!is_array($claims)) {
            return $this->oidcErrorRedirect('oidc_invalid_id_token', $isLinkFlow);
        }
        if ($tokenVerification['verdict'] === OidcIdTokenVerifier::VERDICT_INVALID) {
            $app->getLogger()->warning(
                'OIDC id_token rejected: ' . $tokenVerification['reason'] . ' - provider: ' . $providerUuid
            );

            return $this->oidcErrorRedirect('oidc_invalid_id_token', $isLinkFlow);
        }
        if ($tokenVerification['verdict'] === OidcIdTokenVerifier::VERDICT_UNVERIFIABLE) {
            // A token whose signature cannot be checked is not an identity proof: the
            // claims would rest on TLS of the token endpoint alone. Providers without a
            // usable JWKS are an operator decision, not a silent default.
            $app->getLogger()->warning(
                'OIDC id_token signature was NOT verified: '
                . $tokenVerification['reason'] . ' - provider: ' . $providerUuid
            );
            if ($app->getConfig()->getSetting(ConfigInterface::OIDC_ALLOW_UNVERIFIED_ID_TOKEN, 'false') !== 'true') {
                return $this->oidcErrorRedirect('oidc_unverified_id_token', $isLinkFlow);
            }
        }

        if (!isset($claims['iss']) || !is_string($claims['iss']) || rtrim($claims['iss'], '/') !== $issuerUrl) {
            return $this->oidcErrorRedirect('oidc_invalid_issuer', $isLinkFlow);
        }
        if (!isset($claims['aud'])) {
            return $this->oidcErrorRedirect('oidc_invalid_audience', $isLinkFlow);
        }
        $aud = $claims['aud'];
        if (is_string($aud) && $aud !== $clientId) {
            return $this->oidcErrorRedirect('oidc_invalid_audience', $isLinkFlow);
        }
        if (is_array($aud) && !in_array($clientId, $aud, true)) {
            return $this->oidcErrorRedirect('oidc_invalid_audience', $isLinkFlow);
        }

        // FP-16: the nonce that was sent with the authorization request must come
        // back unchanged, otherwise an id_token (e.g. one observed earlier) is
        // being replayed against this state.
        $expectedNonce = isset($cached['nonce']) && is_string($cached['nonce']) ? $cached['nonce'] : '';
        $tokenNonce = isset($claims['nonce']) && is_string($claims['nonce']) ? $claims['nonce'] : '';
        if ($tokenNonce === '') {
            $app->getLogger()->warning(
                'OIDC id_token does not contain a nonce claim (replay protection limited) - provider: ' . $providerUuid
            );
        } elseif (!OidcIdTokenVerifier::nonceMatches($expectedNonce, $tokenNonce)) {
            $app->getLogger()->warning(
                'OIDC id_token nonce mismatch, login rejected - provider: ' . $providerUuid
            );

            return $this->oidcErrorRedirect('oidc_invalid_id_token', $isLinkFlow);
        }

        $emailClaimKey = (string) ($provider['email_claim'] ?? 'email');
        $subjectClaimKey = (string) ($provider['subject_claim'] ?? 'sub');
        $requiredGroupClaim = (string) ($provider['group_claim'] ?? '');
        $requiredGroupValue = (string) ($provider['group_value'] ?? '');
        $requireEmailVerified = ($provider['require_email_verified'] ?? 'false') === 'true';

        $subject = $claims[$subjectClaimKey] ?? null;
        if (!is_string($subject) || $subject === '') {
            return $this->oidcErrorRedirect('oidc_missing_subject', $isLinkFlow);
        }

        $email = $claims[$emailClaimKey] ?? null;
        if ($email !== null && !is_string($email)) {
            $email = null;
        }

        if ($requireEmailVerified) {
            $emailVerified = $claims['email_verified'] ?? null;
            if ($emailVerified !== true && $emailVerified !== 'true') {
                return $this->oidcErrorRedirect('oidc_email_not_verified', $isLinkFlow);
            }
        }

        if ($requiredGroupClaim !== '' && $requiredGroupValue !== '') {
            $groupClaim = $claims[$requiredGroupClaim] ?? null;
            $allowed = false;
            if (is_string($groupClaim)) {
                $allowed = $groupClaim === $requiredGroupValue;
            } elseif (is_array($groupClaim)) {
                $allowed = in_array($requiredGroupValue, $groupClaim, true);
            }
            if (!$allowed) {
                return $this->oidcErrorRedirect('oidc_access_denied', $isLinkFlow);
            }
        }

        $emailVerified = $claims['email_verified'] ?? null;
        $emailVerifiedStrict = $emailVerified === true || $emailVerified === 'true';

        $providerId = $providerUuid;

        if (!SsoController::emailDomainAllowed(is_string($email) ? $email : null)) {
            return $this->oidcErrorRedirect('sso_email_domain_not_allowed', $isLinkFlow);
        }

        if ($isLinkFlow) {
            return $this->completeAccountLink($cached['link_user_uuid'], $providerId, $subject, $email);
        }

        $user = $this->findUserByOidcSubject($providerId, $subject);
        if (!$user) {
            $identity = SsoIdentity::findByProviderSubject('oidc:' . $providerId, $subject);
            $user = $identity !== null ? User::getUserById((int) $identity['user_id']) : null;
        }
        // Linking by email is opt in (Settings > OAuth > auto-link by verified email).
        if (!$user && $email && $emailVerifiedStrict && SsoController::autoLinkEnabled()) {
            $user = User::getUserByEmail($email);
        }

        $autoProvision = ($provider['auto_provision'] ?? 'false') === 'true'
            && $app->getConfig()->getSetting(ConfigInterface::REGISTRATION_ENABLED, 'true') === 'true';

        if (!$user && !$autoProvision) {
            return new RedirectResponse('/auth/login?error=oidc_user_not_found');
        }

        $isNewUser = false;
        if (!$user) {
            $isNewUser = true;
            if (VpnGuard::blocksRegistration()) {
                return new RedirectResponse('/auth/login?error=vpn_not_allowed');
            }
            $user = $this->autoProvisionUser($claims, $email, $providerId, $subject);
            if (!$user) {
                return new RedirectResponse('/auth/login?error=oidc_provision_failed');
            }
            if (($user['banned'] ?? 'false') === 'true') {
                return new RedirectResponse('/auth/login?error=ip_reputation_auto_banned');
            }
        } else {
            if ($requireEmailVerified && !$emailVerifiedStrict) {
                return new RedirectResponse('/auth/login?error=oidc_email_not_verified');
            }
            User::updateUser($user['uuid'], [
                'oidc_provider' => $providerId,
                'oidc_subject' => $subject,
                'oidc_email' => $email,
            ]);
        }

        if (($user['deleted'] ?? 'false') !== 'true' && !AccountBan::isActive($user)) {
            SsoIdentity::link((int) $user['id'], 'oidc:' . $providerId, $subject, is_string($email) ? $email : null);
        }

        // Claim to role rules (Admin > OAuth role mappings): always on first login, later only with sync on login.
        if (
            ($user['deleted'] ?? 'false') !== 'true' && !AccountBan::isActive($user)
            && OAuthRoleMapper::apply($user, 'oidc:' . $providerId, $claims, $isNewUser) !== null
        ) {
            $user = User::getUserByUuid((string) $user['uuid']) ?? $user;
        }

        // The login page finishes the sign-in so two factor, ban and deletion checks apply.
        return SsoController::loginHandoff($user, 'oidc:' . $providerId);
    }

    /**
     * Unlink OIDC from the authenticated account.
     *
     * DELETE /api/user/auth/oidc/unlink.
     */
    public function unlink(Request $request): Response
    {
        $user = $request->attributes->get('user');
        if (!$user || empty($user['uuid'])) {
            return ApiResponse::error('Unauthorized', 'UNAUTHORIZED', 401);
        }

        $linkedProvider = (string) ($user['oidc_provider'] ?? '');
        if ($linkedProvider !== '' && !empty($user['id']) && SsoController::isLastLoginMethod($user, 'oidc:' . $linkedProvider)) {
            return ApiResponse::error('Set a password or link another provider before removing your last sign-in method', 'SSO_LAST_LOGIN_METHOD', 409);
        }

        $updated = User::updateUser((string) $user['uuid'], [
            'oidc_provider' => null,
            'oidc_subject' => null,
            'oidc_email' => null,
        ]);

        if (!$updated) {
            return ApiResponse::error('Failed to unlink OIDC account', 'OIDC_UNLINK_FAILED', 500);
        }
        if ($linkedProvider !== '' && !empty($user['id'])) {
            SsoIdentity::unlink((int) $user['id'], 'oidc:' . $linkedProvider);
            SsoController::audit((string) $user['uuid'], 'sso_unlink', 'Unlinked OIDC sign-in');
        }

        return ApiResponse::success([], 'OIDC account unlinked successfully', 200);
    }

    private function startOidcFlow(Request $request, ?string $linkUserUuid = null): RedirectResponse
    {
        $app = App::getInstance(true);
        $providerUuid = $request->query->get('provider');

        if (!is_string($providerUuid) || $providerUuid === '') {
            return $this->oidcErrorRedirect('oidc_provider_missing', $linkUserUuid !== null);
        }

        $provider = \App\Chat\OidcProvider::getProviderByUuid($providerUuid);
        if (!$provider || ($provider['enabled'] ?? 'true') !== 'true') {
            return $this->oidcErrorRedirect('oidc_provider_not_found', $linkUserUuid !== null);
        }

        $issuerUrl = rtrim((string) $provider['issuer_url'], '/');
        $clientId = (string) $provider['client_id'];
        $scopes = (string) ($provider['scopes'] ?? 'openid email profile');

        if ($issuerUrl === '' || $clientId === '') {
            return $this->oidcErrorRedirect('oidc_not_configured', $linkUserUuid !== null);
        }

        $discoveryUrl = $issuerUrl . '/.well-known/openid-configuration';
        $discovery = $this->fetchJson($discoveryUrl);
        if (!is_array($discovery) || !isset($discovery['authorization_endpoint'])) {
            return $this->oidcErrorRedirect('oidc_discovery_failed', $linkUserUuid !== null);
        }

        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        [$codeVerifier, $codeChallenge] = SsoController::pkcePair();
        $stateData = [
            'nonce' => $nonce,
            'provider_uuid' => $providerUuid,
            'code_verifier' => $codeVerifier,
        ];
        if ($linkUserUuid !== null) {
            $stateData['link_user_uuid'] = $linkUserUuid;
        }

        Cache::put('oidc_state_' . $state, $stateData, 10);

        $redirectUri = $app->getConfig()->getSetting(ConfigInterface::APP_URL, '') . '/api/user/auth/oidc/callback';
        $query = http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => $scopes,
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ]);

        $response = new RedirectResponse($discovery['authorization_endpoint'] . '?' . $query);
        OAuthStateCookie::attach($response, $state);

        return $response;
    }

    private function oidcErrorRedirect(string $errorCode, bool $accountSettings): RedirectResponse
    {
        $target = $accountSettings ? '/dashboard/account?tab=settings&error=' : '/auth/login?error=';

        return new RedirectResponse($target . urlencode($errorCode));
    }

    private function completeAccountLink(string $userUuid, string $providerId, string $subject, ?string $email): RedirectResponse
    {
        $user = User::getUserByUuid($userUuid);
        if (!$user) {
            return new RedirectResponse('/dashboard/account?tab=settings&error=oidc_user_not_found');
        }

        $existingLinkedUser = $this->findUserByOidcSubject($providerId, $subject);
        if ($existingLinkedUser && $existingLinkedUser['uuid'] !== $userUuid) {
            return new RedirectResponse('/dashboard/account?tab=settings&error=oidc_already_linked');
        }

        $updated = User::updateUser($userUuid, [
            'oidc_provider' => $providerId,
            'oidc_subject' => $subject,
            'oidc_email' => $email,
        ]);

        if (!$updated) {
            return new RedirectResponse('/dashboard/account?tab=settings&error=oidc_link_failed');
        }
        $previous = (string) ($user['oidc_provider'] ?? '');
        if ($previous !== '' && $previous !== $providerId) {
            SsoIdentity::unlink((int) $user['id'], 'oidc:' . $previous);
        }
        SsoIdentity::link((int) $user['id'], 'oidc:' . $providerId, $subject, $email);
        SsoController::audit($userUuid, 'sso_link', 'Linked OIDC sign-in');

        return new RedirectResponse('/dashboard/account?tab=settings&linked=oidc');
    }

    /**
     * Find a user by OIDC provider and subject.
     */
    private function findUserByOidcSubject(string $provider, string $subject): ?array
    {
        $pdo = \App\Chat\Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM featherpanel_users WHERE oidc_provider = :provider AND oidc_subject = :subject LIMIT 1');
        $stmt->execute([
            'provider' => $provider,
            'subject' => $subject,
        ]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Auto-provision a user account based on OIDC claims.
     * Only accepts a real email (no preferred_username fallback); validates email format.
     * Retries username with random suffix on collision (up to 5 attempts).
     */
    private function autoProvisionUser(array $claims, ?string $email, string $providerId, string $subject): ?array
    {
        $app = App::getInstance(true);

        if ($email === null || !is_string($email) || trim($email) === '') {
            return null;
        }
        $emailValue = trim($email);
        if (!filter_var($emailValue, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        $domainRejection = EmailDomainValidator::getRejection($app->getConfig(), $emailValue);
        if ($domainRejection !== null) {
            $app->getLogger()->warning(
                'OIDC auto-provision rejected email domain policy: ' . $emailValue . ' (' . $domainRejection['code'] . ')'
            );

            return null;
        }

        $usernameSource = $claims['preferred_username'] ?? $claims['name'] ?? $emailValue;
        if (!is_string($usernameSource) || trim($usernameSource) === '') {
            $usernameSource = $emailValue;
        }

        $baseUsername = preg_replace('/[^a-zA-Z0-9_]/', '_', strtolower($usernameSource)) ?: 'user';
        $baseUsername = substr($baseUsername, 0, 27);

        $firstName = '';
        $lastName = '';

        if (isset($claims['given_name']) && is_string($claims['given_name'])) {
            $firstName = $claims['given_name'];
        }
        if (isset($claims['family_name']) && is_string($claims['family_name'])) {
            $lastName = $claims['family_name'];
        }

        if ($firstName === '' && $lastName === '' && isset($claims['name']) && is_string($claims['name'])) {
            $parts = explode(' ', $claims['name'], 2);
            $firstName = $parts[0] ?? '';
            $lastName = $parts[1] ?? '';
        }

        $uuid = User::generateUuid();
        $password = bin2hex(random_bytes(32));
        $hashedPassword = \App\Helpers\PasswordHasher::hash($password);
        $ip = CloudFlareRealIP::getRealIP();

        if (PanelIpBlockGuard::isBlocked($ip)) {
            $app->getLogger()->warning('OIDC auto-provision blocked by panel IP ban for IP ' . $ip);

            return null;
        }

        $abuseDecision = AbuseIPDBRegistrationGuard::evaluate($ip);
        if (AbuseIPDBRegistrationGuard::shouldBlock($abuseDecision)) {
            $app->getLogger()->warning(
                'OIDC auto-provision blocked by AbuseIPDB for IP ' . $ip
                . ' (score=' . ($abuseDecision['score'] ?? 0) . ')'
            );

            return null;
        }

        $maxAttempts = 5;
        $userId = false;
        $username = '';

        for ($attempt = 0; $attempt < $maxAttempts; ++$attempt) {
            if ($attempt === 0) {
                $username = substr($baseUsername, 0, 32);
            } else {
                $suffix = bin2hex(random_bytes(2));
                $username = substr($baseUsername . '_' . $suffix, 0, 32);
            }

            if ($firstName === '') {
                $firstName = $username;
            }
            if ($lastName === '') {
                $lastName = 'OIDC';
            }

            $userId = User::createUser([
                'username' => $username,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $emailValue,
                'password' => $hashedPassword,
                'uuid' => $uuid,
                'remember_token' => User::generateAccountToken(),
                'oidc_provider' => $providerId,
                'oidc_subject' => $subject,
                'oidc_email' => $emailValue,
                'first_ip' => $ip,
                'last_ip' => $ip,
            ], true);

            if ($userId !== false) {
                break;
            }
        }

        if (!$userId) {
            $app->getLogger()->error('Failed to auto-provision OIDC user: ' . $emailValue);

            return null;
        }

        User::updateUser($uuid, ['password_set' => 'false']);
        AbuseIPDBRegistrationGuard::applyAutoBanIfNeeded($uuid, $abuseDecision);
        WebhookDispatcher::dispatch('user.created', static fn (): array => [
            'user' => WebhookPayloads::user(User::getUserByUuid($uuid)),
            'source' => 'oidc',
            'actor' => null,
        ]);

        return User::getUserByUuid($uuid);
    }

    /**
     * Fetch JSON from an HTTP endpoint with timeouts and error handling.
     */
    private function fetchJson(string $url): ?array
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_FAILONERROR, true);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_errno($ch);
        $ch = null;
        if ($curlErr !== 0 || $response === false || $httpCode < 200 || $httpCode >= 300) {
            return null;
        }
        $data = json_decode($response, true);

        return is_array($data) ? $data : null;
    }
}

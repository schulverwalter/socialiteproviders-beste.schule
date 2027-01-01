<?php

namespace SocialiteProviders\BesteSchule;

use Illuminate\Support\Arr;
use InvalidArgumentException;
use SocialiteProviders\OpenIDConnect\Provider as OpenIdConnectProvider;

/**
 * Signs in with OpenID Connect. The parent verifies the ID token, this class loads and maps the person.
 */
class OpenIdProvider extends OpenIdConnectProvider
{
    public const IDENTIFIER = 'BESTESCHULE';

    /**
     * {@inheritdoc}
     */
    protected $scopes = ['openid', 'api:read'];

    /**
     * Keys that weaken the verification, such as `verify_jwt` or `use_nonce`, are left out on purpose.
     *
     * {@inheritdoc}
     */
    public static function additionalConfigKeys(): array
    {
        return ['url', 'userinfo_uri', 'http_timeout', 'http_connect_timeout', 'proxy'];
    }

    /**
     * {@inheritdoc}
     */
    protected function configDefaults(array $config): array
    {
        $url = rtrim(($config['url'] ?? null) ?: config('services.besteschule.url') ?: 'https://beste.schule', '/');

        return [
            'base_url' => $url,
            // Without this, the parent skips the check when the discovery document has no issuer.
            'issuer' => $url,
            'jwt_algorithm' => 'RS256',
            'token_auth_method' => 'client_secret_post',
            'userinfo_uri' => 'api/me',
            'clock_skew' => 60,
        ];
    }

    final protected function shouldVerifyJwt(): bool
    {
        return true;
    }

    final protected function usesNonce(): bool
    {
        return true;
    }

    final protected function usesPKCE(): bool
    {
        return true;
    }

    /**
     * {@inheritdoc}
     */
    protected function validateIdTokenClaims($payload, ?string $alg, ?string $accessToken): void
    {
        parent::validateIdTokenClaims($payload, $alg, $accessToken);

        // The parent accepts other audiences next to this client, but none of them is trusted.
        if (Arr::wrap($payload->aud) !== [$this->clientId]) {
            throw new InvalidArgumentException('JWT: Untrusted additional audience.', 401);
        }
    }

    /**
     * The parent loads the user data only when the ID token has no email address, but it is always needed.
     */
    protected function hasEmptyEmail(array|\stdClass $payload): bool
    {
        return true;
    }

    protected function getUserInfoUrl(): string
    {
        return $this->getBaseUrl().'/'.ltrim($this->getConfig('userinfo_uri'), '/');
    }

    /**
     * {@inheritdoc}
     */
    protected function getUserByToken($token)
    {
        $response = parent::getUserByToken($token);

        return $response['data'] ?? $response;
    }

    /**
     * Use only the loaded data, after the parent has compared its account with the one of the ID token.
     */
    protected function mergeUserInfoClaims(array $claims, $userInfo): array
    {
        $data = is_array($userInfo) ? $userInfo : [];

        parent::mergeUserInfoClaims($claims, ['sub' => $this->accountId($data)]);

        return $data;
    }

    /**
     * Get the account id from the claims of the userinfo endpoint (`sub`) or the user data of the API (`id`).
     */
    private function accountId(array $data): ?string
    {
        $id = $data['sub'] ?? $data['id'] ?? null;

        return is_scalar($id) ? (string) $id : null;
    }

    /**
     * {@inheritdoc}
     */
    protected function mapUserToObject(array $user)
    {
        return (new BesteSchuleUser())->setRaw($user)->map([
            'id' => $this->accountId($user),
            'avatar' => null,
            'email' => ($user['email'] ?? null) ?: null,
            'email_verified' => ($user['email_verified'] ?? null) === true,
            ...(isset($user['sub']) ? $this->mapClaims($user) : $this->mapApiData($user)),
        ]);
    }

    private function mapApiData(array $data): array
    {
        $person = $data['teacher'] ?? $data['guardian'] ?? $data['students'][0] ?? [];
        $school = $data['school'] ?? null;

        return [
            'nickname' => $data['username'] ?? null,
            'name' => trim(($person['forename'] ?? '').' '.($person['name'] ?? '')) ?: $data['username'] ?? null,
            'role' => $data['config']['role'] ?? $data['role'] ?? null,
            'school' => $this->mapSchool($school['id'] ?? null, $school['name'] ?? null, $school['customer'] ?? null),
        ];
    }

    private function mapClaims(array $claims): array
    {
        return [
            'nickname' => $claims['preferred_username'] ?? null,
            'name' => $claims['name'] ?? $claims['preferred_username'] ?? null,
            'role' => $claims['roles'][0] ?? null,
            'school' => $this->mapSchool($claims['tenant_id'] ?? null, $claims['tenant_name'] ?? null, $claims['tenant_customer'] ?? null),
        ];
    }

    private function mapSchool(int|string|null $id, ?string $name, mixed $customer): ?array
    {
        return $id === null ? null : ['id' => (int) $id, 'name' => $name, 'customer' => $customer === true];
    }
}

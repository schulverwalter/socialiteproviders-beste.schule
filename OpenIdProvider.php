<?php

namespace SocialiteProviders\BesteSchule;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Throwable;

/**
 * Signs in with OpenID Connect: PKCE, state, nonce and a verified ID token.
 */
class OpenIdProvider extends Provider
{
    private const NONCE_KEY = 'besteschule_nonce';

    /**
     * Seconds the clocks of both servers may differ.
     */
    private const LEEWAY = 60;

    /**
     * {@inheritdoc}
     */
    protected $scopes = ['openid', 'api:read'];

    /**
     * {@inheritdoc}
     */
    protected $usesPKCE = true;

    /**
     * {@inheritdoc}
     */
    public static function additionalConfigKeys()
    {
        return [...parent::additionalConfigKeys(), 'url', 'issuer', 'jwks_uri'];
    }

    /**
     * Without the scope `openid` there is no ID token, so it is always requested.
     *
     * @return array
     */
    public function getScopes()
    {
        return array_values(array_unique(['openid', ...parent::getScopes()]));
    }

    /**
     * {@inheritdoc}
     */
    public function user()
    {
        if ($this->user) {
            return $this->user;
        }

        $user = parent::user();

        // Only a verified person is kept, also when the application catches the exception.
        $this->user = null;

        $subject = $this->verifyIdToken((string) Arr::get($this->credentialsResponseBody, 'id_token'));

        if ((string) $this->accountId($user->getRaw()) !== $subject) {
            throw new InvalidIdTokenException('The ID token and the user data belong to different accounts.');
        }

        return $this->user = $user;
    }

    /**
     * {@inheritdoc}
     */
    protected function getCodeFields($state = null)
    {
        $this->request->session()->put(self::NONCE_KEY, $nonce = Str::random(40));

        return [...parent::getCodeFields($state), 'nonce' => $nonce];
    }

    /**
     * Verify the ID token and get the account id it was issued for.
     *
     * @throws InvalidIdTokenException
     */
    protected function verifyIdToken(string $idToken): string
    {
        $nonce = $this->request->session()->pull(self::NONCE_KEY);
        $claims = $this->decodeIdToken($idToken);

        $errors = array_keys(array_filter([
            'iss' => ($claims['iss'] ?? null) !== $this->getIssuer(),
            'aud' => array_map(strval(...), Arr::wrap($claims['aud'] ?? null)) !== [(string) $this->clientId],
            'exp' => ! isset($claims['exp']),
            'nonce' => ! is_string($nonce) || ! hash_equals($nonce, (string) ($claims['nonce'] ?? '')),
            'sub' => ! is_string($claims['sub'] ?? null) || $claims['sub'] === '',
        ]));

        if ($errors) {
            throw new InvalidIdTokenException('The ID token has invalid claims: '.implode(', ', $errors).'.');
        }

        return $claims['sub'];
    }

    /**
     * Check the signature and the times of the ID token.
     *
     * @return array<string, mixed>
     */
    private function decodeIdToken(string $idToken): array
    {
        $leeway = JWT::$leeway;
        JWT::$leeway = self::LEEWAY;

        try {
            return (array) JWT::decode($idToken, JWK::parseKeySet($this->getKeySet()));
        } catch (Throwable $exception) {
            throw new InvalidIdTokenException('The ID token could not be verified.', previous: $exception);
        } finally {
            JWT::$leeway = $leeway;
        }
    }

    /**
     * Get the public keys that beste.schule signs its ID tokens with.
     *
     * @return array
     */
    protected function getKeySet()
    {
        $response = $this->getHttpClient()->get($this->getBesteSchulePassportUrl('jwks_uri'));

        return (array) json_decode($response->getBody()->getContents(), true);
    }

    protected function getIssuer(): string
    {
        return rtrim($this->getConfig('issuer', $this->getBaseUrl()), '/');
    }

    protected function getBaseUrl(): string
    {
        $url = $this->getConfig('url') ?: config('services.besteschule.url') ?: 'https://beste.schule';

        return rtrim($url, '/');
    }

    /**
     * {@inheritdoc}
     */
    protected function getBesteSchulePassportUrl($type)
    {
        return $this->getBaseUrl().'/'.ltrim($this->getConfig($type, [
            'authorize_uri' => 'oauth/authorize',
            'token_uri'     => 'oauth/token',
            'userinfo_uri'  => 'api/me',
            'jwks_uri'      => 'oauth/jwks',
        ][$type]), '/');
    }

    /**
     * Get the account id from the user data of the API (`id`) or of the userinfo endpoint (`sub`).
     */
    private function accountId(array $data): int|string|null
    {
        return $data['sub'] ?? $data['id'] ?? null;
    }

    /**
     * Map the user data of the API, or the claims of the userinfo endpoint.
     *
     * @return BesteSchuleUser
     */
    protected function mapUserToObject(array $user)
    {
        $data = $user['data'] ?? $user;

        return (new BesteSchuleUser())->setRaw($data)->map(
            isset($data['sub']) ? $this->mapClaims($data) : $this->mapApiData($data)
        );
    }

    private function mapApiData(array $data): array
    {
        $person = $data['teacher'] ?? $data['guardian'] ?? $data['students'][0] ?? [];
        $school = $data['school'] ?? null;

        return [
            'id'             => (string) $this->accountId($data),
            'nickname'       => $data['username'] ?? null,
            'name'           => trim(($person['forename'] ?? '').' '.($person['name'] ?? '')) ?: $data['username'] ?? null,
            'email'          => $data['email'] ?? null,
            'email_verified' => ($data['email_verified'] ?? null) === true,
            'avatar'         => null,
            'role'           => $data['config']['role'] ?? $data['role'] ?? null,
            'school'         => $this->mapSchool($school['id'] ?? null, $school['name'] ?? null, $school['customer'] ?? null),
        ];
    }

    private function mapClaims(array $claims): array
    {
        return [
            'id'             => (string) $this->accountId($claims),
            'nickname'       => $claims['preferred_username'] ?? null,
            'name'           => $claims['name'] ?? $claims['preferred_username'] ?? null,
            'email'          => $claims['email'] ?? null,
            'email_verified' => ($claims['email_verified'] ?? null) === true,
            'avatar'         => null,
            'role'           => $claims['roles'][0] ?? null,
            'school'         => $this->mapSchool($claims['tenant_id'] ?? null, $claims['tenant_name'] ?? null, $claims['tenant_customer'] ?? null),
        ];
    }

    private function mapSchool(int|string|null $id, ?string $name, mixed $customer): ?array
    {
        return $id === null ? null : ['id' => (int) $id, 'name' => $name, 'customer' => $customer === true];
    }
}

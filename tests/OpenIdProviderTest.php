<?php

namespace SocialiteProviders\BesteSchule\Tests;

use Firebase\JWT\JWT;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Laravel\Socialite\Two\InvalidStateException;
use PHPUnit\Framework\Attributes\DataProvider;
use SocialiteProviders\BesteSchule\BesteSchuleUser;
use SocialiteProviders\BesteSchule\OpenIdProvider;
use SocialiteProviders\Manager\SocialiteWasCalled;

class OpenIdProviderTest extends TestCase
{
    private const API_DATA = [
        'id' => 42,
        'username' => 'mmuster',
        'email' => 'maria@example.test',
        'email_verified' => true,
        'teacher' => ['id' => 7, 'forename' => 'Maria', 'name' => 'Muster'],
        'guardian' => null,
        'students' => [],
        'config' => ['role' => 'teacher'],
        'school' => ['id' => 3, 'customer' => true, 'name' => 'Beispielschule', 'city' => 'Dresden'],
    ];

    private static ?\OpenSSLAsymmetricKey $key = null;

    protected function listener(): callable|array
    {
        return fn (SocialiteWasCalled $event) => $event->extendSocialite('besteschule', OpenIdProvider::class);
    }

    private static function key(): \OpenSSLAsymmetricKey
    {
        return self::$key ??= self::newKey();
    }

    private static function newKey(): \OpenSSLAsymmetricKey
    {
        return openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    }

    private static function discovery(): array
    {
        return [
            'issuer' => 'https://beste.test',
            'authorization_endpoint' => 'https://beste.test/oauth/authorize',
            'token_endpoint' => 'https://beste.test/oauth/token',
            'jwks_uri' => 'https://beste.test/oauth/jwks',
            'id_token_signing_alg_values_supported' => ['RS256'],
            'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
        ];
    }

    private static function keySet(?\OpenSSLAsymmetricKey $key = null, string $kid = 'key'): array
    {
        $rsa = openssl_pkey_get_details($key ?? self::key())['rsa'];

        return ['keys' => [[
            'alg' => 'RS256',
            'kty' => 'RSA',
            'use' => 'sig',
            'kid' => $kid,
            'n' => JWT::urlsafeB64Encode($rsa['n']),
            'e' => JWT::urlsafeB64Encode($rsa['e']),
        ]]];
    }

    private function start(?callable $configure = null): array
    {
        $driver = $this->driver(responses: ['/.well-known/openid-configuration' => self::discovery()]);

        return $this->authorizeQuery($configure ? $configure($driver) : $driver);
    }

    /**
     * Sign in, with the given claims in the ID token. A claim with null is left out.
     */
    private function signIn(array $claims = [], array $responses = [], ?callable $configure = null): BesteSchuleUser
    {
        return $this->callbackDriver($this->start($configure), $claims, $responses, $configure)->user();
    }

    private function callbackDriver(array $query, array $claims = [], array $responses = [], ?callable $configure = null): OpenIdProvider
    {
        $driver = $this->driver(['code' => 'code', 'state' => $query['state']], [
            '/.well-known/openid-configuration' => self::discovery(),
            '/oauth/token' => self::tokens(self::idToken(['nonce' => $query['nonce'], ...$claims])),
            '/api/me' => ['data' => self::API_DATA],
            '/oauth/jwks' => self::keySet(),
            ...$responses,
        ]);

        return $configure ? $configure($driver) : $driver;
    }

    private static function tokens(?string $idToken): array
    {
        return array_filter(['access_token' => 'token', 'expires_in' => 60, 'scope' => 'openid api:read', 'id_token' => $idToken]);
    }

    private static function idToken(array $claims, ?\OpenSSLAsymmetricKey $key = null, string $kid = 'key'): string
    {
        $now = microtime(true);

        return JWT::encode(array_filter([
            'iss' => 'https://beste.test',
            'aud' => 'client',
            'sub' => '42',
            'iat' => $now,
            'exp' => $now + 3600,
            ...$claims,
        ], fn ($claim) => $claim !== null), $key ?? self::key(), 'RS256', $kid);
    }

    /**
     * Expect that the ID token is rejected, before the user data is requested.
     */
    private function assertRejected(callable $signIn, string $message): void
    {
        try {
            $signIn();
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
            $this->assertNotContains('https://beste.test/api/me', $this->sentTo());

            return;
        }

        $this->fail('The ID token must be rejected.');
    }

    public function test_the_redirect_has_pkce_state_and_nonce(): void
    {
        $query = $this->start();

        $this->assertSame('openid api:read', $query['scope']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertNotEmpty($query['code_challenge']);
        $this->assertNotEmpty($query['state']);
        $this->assertNotEmpty($query['nonce']);
        $this->assertNotSame($query['nonce'], $this->start()['nonce']);
    }

    public function test_the_scope_openid_is_always_requested(): void
    {
        $query = $this->start(fn (OpenIdProvider $driver) => $driver->setScopes(['api:read', 'api:write']));

        $this->assertSame('openid api:read api:write', $query['scope']);
    }

    public function test_the_code_is_exchanged_with_the_verifier_of_the_challenge(): void
    {
        $query = $this->start();
        $this->sent = [];
        $this->callbackDriver($query)->user();

        parse_str((string) $this->sent[0]['request']->getBody(), $body);
        $this->assertSame('client', $body['client_id']);
        $this->assertSame($query['code_challenge'], JWT::urlsafeB64Encode(hash('sha256', $body['code_verifier'], true)));
        // The ID token is verified before the user data is requested.
        $this->assertSame(['https://beste.test/oauth/token', 'https://beste.test/oauth/jwks', 'https://beste.test/api/me'], $this->sentTo());
    }

    public function test_the_user_has_the_permanent_id_and_the_school(): void
    {
        $user = $this->signIn();

        $this->assertSame('42', $user->getId());
        $this->assertSame('mmuster', $user->getNickname());
        $this->assertSame('Maria Muster', $user->getName());
        $this->assertSame('maria@example.test', $user->getEmail());
        $this->assertTrue($user->email_verified);
        $this->assertSame('teacher', $user->role);
        $this->assertSame(['id' => 3, 'name' => 'Beispielschule', 'customer' => true], $user->school);
        $this->assertSame(self::API_DATA, $user->getRaw());
        $this->assertSame('token', $user->token);
        $this->assertNotEmpty($user->accessTokenResponseBody['id_token']);
    }

    public function test_the_user_data_is_loaded_when_the_id_token_has_an_email_address(): void
    {
        $user = $this->signIn(['email' => 'other@example.test', 'email_verified' => true]);

        $this->assertSame('maria@example.test', $user->getEmail());
        $this->assertSame(self::API_DATA, $user->getRaw());
    }

    public function test_missing_data_counts_as_unconfirmed(): void
    {
        $user = $this->signIn(responses: ['/api/me' => ['data' => [
            'id' => 42,
            'username' => 'anna1',
            'email' => null,
            'email_verified' => false,
            'students' => [['forename' => 'Anna', 'name' => 'Muster']],
            'school' => ['id' => 3, 'name' => 'Beispielschule'],
        ]]]);

        $this->assertSame('Anna Muster', $user->getName());
        $this->assertNull($user->getEmail());
        $this->assertFalse($user->email_verified);
        $this->assertNull($user->role);
        $this->assertFalse($user->school['customer']);
    }

    public function test_the_claims_of_the_userinfo_endpoint_give_the_same_user(): void
    {
        config(['services.besteschule.userinfo_uri' => 'oauth/userinfo']);

        $user = $this->signIn(responses: ['/oauth/userinfo' => [
            'sub' => '42',
            'preferred_username' => 'mmuster',
            'name' => 'Maria Muster',
            'email' => 'maria@example.test',
            'email_verified' => true,
            'roles' => ['teacher'],
            'tenant_id' => '3',
            'tenant_name' => 'Beispielschule',
            'tenant_customer' => true,
        ]]);

        $this->assertSame('42', $user->getId());
        $this->assertSame('mmuster', $user->getNickname());
        $this->assertSame('Maria Muster', $user->getName());
        $this->assertTrue($user->email_verified);
        $this->assertSame('teacher', $user->role);
        $this->assertSame(['id' => 3, 'name' => 'Beispielschule', 'customer' => true], $user->school);
    }

    public static function invalidClaims(): array
    {
        return [
            'another issuer' => [['iss' => 'https://evil.test'], 'issuer'],
            'no issuer' => [['iss' => null], 'issuer'],
            'another client' => [['aud' => 'other'], 'audience'],
            'no client' => [['aud' => null], 'audience'],
            'an additional client' => [['aud' => ['client', 'other']], 'azp'],
            'an additional client, authorized to this one' => [['aud' => ['client', 'other'], 'azp' => 'client'], 'additional audience'],
            'authorized to another client' => [['azp' => 'other'], 'azp'],
            'another access token' => [['at_hash' => 'other'], 'at_hash'],
            'another nonce' => [['nonce' => 'other'], 'nonce'],
            'no nonce' => [['nonce' => null], 'nonce'],
            'expired' => [['exp' => 1000], 'Expired'],
            'no expiry' => [['exp' => null], 'exp'],
            'issued in the future' => [['iat' => 99999999999], 'iat'],
            'no account' => [['sub' => null], 'sub'],
        ];
    }

    #[DataProvider('invalidClaims')]
    public function test_an_id_token_with_invalid_claims_is_rejected(array $claims, string $message): void
    {
        $this->assertRejected(fn () => $this->signIn($claims), $message);
    }

    public function test_an_id_token_signed_with_another_key_is_rejected(): void
    {
        $query = $this->start();
        $idToken = self::idToken(['nonce' => $query['nonce']], self::newKey());

        $this->assertRejected(fn () => $this->callbackDriver($query, responses: ['/oauth/token' => self::tokens($idToken)])->user(), 'Signature');
    }

    public function test_an_id_token_signed_with_the_public_key_as_secret_is_rejected(): void
    {
        $idToken = JWT::encode(['sub' => '42'], openssl_pkey_get_details(self::key())['key'], 'HS256', 'key');

        $this->assertRejected(fn () => $this->signIn(responses: ['/oauth/token' => self::tokens($idToken)]), 'Disallowed signing algorithm');
    }

    public function test_an_unsigned_id_token_is_rejected(): void
    {
        $query = $this->start();
        [, $payload] = explode('.', self::idToken(['nonce' => $query['nonce']]));
        $idToken = JWT::urlsafeB64Encode('{"alg":"none"}').'.'.$payload.'.';

        $this->assertRejected(fn () => $this->callbackDriver($query, responses: ['/oauth/token' => self::tokens($idToken)])->user(), 'Disallowed signing algorithm');
    }

    public function test_a_response_without_an_id_token_is_rejected(): void
    {
        $this->assertRejected(fn () => $this->signIn(responses: ['/oauth/token' => self::tokens(null)]), 'no id_token');
    }

    public function test_user_data_of_another_account_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('sub does not match');

        $this->signIn(responses: ['/api/me' => ['data' => ['id' => 43] + self::API_DATA]]);
    }

    public function test_user_data_without_an_account_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('sub does not match');

        $this->signIn(responses: ['/api/me' => ['message' => 'Unavailable']]);
    }

    public function test_the_verification_cannot_be_switched_off(): void
    {
        config(['services.besteschule' => [
            ...config('services.besteschule'),
            'verify_jwt' => false,
            'use_nonce' => false,
            'issuer' => 'https://evil.test',
            'jwt_algorithm' => 'HS256',
            'jwt_public_key' => 'secret',
        ]]);
        $disable = fn (OpenIdProvider $driver) => $driver->withoutNonce()->withoutPKCE()->stateless();

        $query = $this->start($disable);
        $this->assertNotEmpty($query['nonce']);
        $this->assertNotEmpty($query['code_challenge']);

        $this->assertRejected(fn () => $this->callbackDriver(
            ['state' => ''] + $query,
            ['nonce' => 'other'],
            configure: $disable
        )->user(), 'nonce');

        $idToken = self::idToken(['nonce' => $query['nonce']], self::newKey());
        $this->assertRejected(fn () => $this->callbackDriver(
            ['state' => ''] + $query,
            responses: ['/oauth/token' => self::tokens($idToken)],
            configure: $disable
        )->user(), 'Signature');
    }

    public function test_a_subclass_cannot_switch_off_the_signature_check(): void
    {
        $provider = new class(Request::create('/'), 'client', 'secret', '/') extends OpenIdProvider {
            protected bool $verifyJwt = false;

            public function verifiesSignature(): bool
            {
                return $this->shouldVerifyJwt();
            }
        };

        $this->assertTrue($provider->verifiesSignature());
    }

    public function test_an_issuer_is_required_when_the_discovery_document_has_none(): void
    {
        $discovery = ['/.well-known/openid-configuration' => array_diff_key(self::discovery(), ['issuer' => true])];
        $query = $this->authorizeQuery($this->driver(responses: $discovery));

        $this->assertRejected(fn () => $this->callbackDriver($query, ['iss' => null], $discovery)->user(), 'issuer');
    }

    public function test_new_keys_are_fetched_when_beste_schule_has_changed_them(): void
    {
        $this->signIn();
        $this->sent = [];

        $newKey = self::newKey();
        $query = $this->start();
        $user = $this->callbackDriver($query, responses: [
            '/oauth/token' => self::tokens(self::idToken(['nonce' => $query['nonce']], $newKey, 'new')),
            '/oauth/jwks' => self::keySet($newKey, 'new'),
        ])->user();

        $this->assertSame('42', $user->getId());
        $this->assertContains('https://beste.test/oauth/jwks', $this->sentTo());
    }

    public function test_the_discovery_document_and_the_keys_are_cached(): void
    {
        $this->signIn();
        $this->sent = [];
        $this->signIn();

        $this->assertSame(['https://beste.test/oauth/token', 'https://beste.test/api/me'], $this->sentTo());
    }

    public function test_a_rejected_user_is_not_available_later(): void
    {
        $provider = $this->callbackDriver($this->start(), ['aud' => 'other']);
        $this->assertRejected(fn () => $provider->user(), 'audience');

        $this->expectException(InvalidStateException::class);
        $provider->user();
    }

    public function test_an_invalid_state_is_rejected(): void
    {
        $this->expectException(InvalidStateException::class);

        $this->callbackDriver(['state' => 'other'] + $this->start())->user();
    }

    public function test_http_is_only_allowed_on_this_computer(): void
    {
        config(['services.besteschule.url' => 'http://localhost:8000/']);
        $this->assertNotEmpty($this->start()['nonce']);

        config(['services.besteschule.url' => 'http://beste.test']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must use https');
        $this->start();
    }
}

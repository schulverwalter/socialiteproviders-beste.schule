<?php

namespace SocialiteProviders\BesteSchule\Tests;

use Firebase\JWT\JWT;
use Laravel\Socialite\Two\InvalidStateException;
use PHPUnit\Framework\Attributes\DataProvider;
use SocialiteProviders\BesteSchule\BesteSchuleUser;
use SocialiteProviders\BesteSchule\InvalidIdTokenException;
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

    private static function keySet(): array
    {
        $rsa = openssl_pkey_get_details(self::key())['rsa'];

        return ['keys' => [[
            'alg' => 'RS256',
            'kty' => 'RSA',
            'use' => 'sig',
            'kid' => 'key',
            'n' => JWT::urlsafeB64Encode($rsa['n']),
            'e' => JWT::urlsafeB64Encode($rsa['e']),
        ]]];
    }

    /**
     * Sign in, with the given claims in the ID token. A claim with null is left out.
     */
    private function signIn(array $claims = [], array $userData = ['data' => self::API_DATA], ?string $idToken = null): BesteSchuleUser
    {
        $query = $this->authorizeQuery();

        return $this->callbackDriver($query, $claims, $userData, $idToken)->user();
    }

    private function callbackDriver(array $query, array $claims = [], array $userData = ['data' => self::API_DATA], ?string $idToken = null): OpenIdProvider
    {
        $now = microtime(true);
        $idToken ??= JWT::encode(array_filter([
            'iss' => 'https://beste.test',
            'aud' => 'client',
            'sub' => '42',
            'iat' => $now,
            'exp' => $now + 3600,
            'nonce' => $query['nonce'],
            ...$claims,
        ], fn ($claim) => $claim !== null), self::key(), 'RS256', 'key');

        return $this->driver(['code' => 'code', 'state' => $query['state']], [
            ['access_token' => 'token', 'expires_in' => 60, 'scope' => 'openid api:read', 'id_token' => $idToken],
            $userData,
            self::keySet(),
        ]);
    }

    public function test_the_redirect_has_pkce_state_and_nonce(): void
    {
        $query = $this->authorizeQuery();

        $this->assertSame('openid api:read', $query['scope']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertNotEmpty($query['code_challenge']);
        $this->assertNotEmpty($query['state']);
        $this->assertNotEmpty($query['nonce']);
        $this->assertNotSame($query['nonce'], $this->authorizeQuery()['nonce']);
    }

    public function test_the_scope_openid_is_always_requested(): void
    {
        $query = $this->authorizeQuery($this->driver()->setScopes(['api:read', 'api:write']));

        $this->assertSame('openid api:read api:write', $query['scope']);
    }

    public function test_the_code_is_exchanged_with_the_verifier_of_the_challenge(): void
    {
        $query = $this->authorizeQuery();
        $this->callbackDriver($query)->user();

        parse_str((string) $this->sent[0]['request']->getBody(), $body);
        $this->assertSame($query['code_challenge'], JWT::urlsafeB64Encode(hash('sha256', $body['code_verifier'], true)));
        $this->assertSame(
            ['https://beste.test/oauth/token', 'https://beste.test/api/me', 'https://beste.test/oauth/jwks'],
            array_map(fn (array $sent) => (string) $sent['request']->getUri(), $this->sent)
        );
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

    public function test_missing_data_counts_as_unconfirmed(): void
    {
        $user = $this->signIn(userData: ['data' => [
            'id' => 42,
            'username' => 'anna1',
            'email' => null,
            'email_verified' => false,
            'students' => [['forename' => 'Anna', 'name' => 'Muster']],
            'school' => ['id' => 3, 'name' => 'Beispielschule'],
        ]]);

        $this->assertSame('Anna Muster', $user->getName());
        $this->assertNull($user->getEmail());
        $this->assertFalse($user->email_verified);
        $this->assertNull($user->role);
        $this->assertFalse($user->school['customer']);
    }

    public function test_the_claims_of_the_userinfo_endpoint_give_the_same_user(): void
    {
        config(['services.besteschule.userinfo_uri' => 'oauth/userinfo']);

        $user = $this->signIn(userData: [
            'sub' => '42',
            'preferred_username' => 'mmuster',
            'name' => 'Maria Muster',
            'email' => 'maria@example.test',
            'email_verified' => true,
            'roles' => ['teacher'],
            'tenant_id' => '3',
            'tenant_name' => 'Beispielschule',
            'tenant_customer' => true,
        ]);

        $this->assertSame('https://beste.test/oauth/userinfo', (string) $this->sent[1]['request']->getUri());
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
            'another issuer' => [['iss' => 'https://evil.test']],
            'another client' => [['aud' => 'other']],
            'an additional client' => [['aud' => ['client', 'other']]],
            'another nonce' => [['nonce' => 'other']],
            'no nonce' => [['nonce' => null]],
            'expired' => [['exp' => 1000]],
            'no expiry' => [['exp' => null]],
            'issued in the future' => [['iat' => 99999999999]],
            'another account' => [['sub' => '43']],
            'no account' => [['sub' => null]],
        ];
    }

    #[DataProvider('invalidClaims')]
    public function test_an_id_token_with_invalid_claims_is_rejected(array $claims): void
    {
        $this->expectException(InvalidIdTokenException::class);

        $this->signIn($claims);
    }

    public function test_an_id_token_signed_with_another_key_is_rejected(): void
    {
        $this->expectException(InvalidIdTokenException::class);

        $this->signIn(idToken: JWT::encode(['sub' => '42'], self::newKey(), 'RS256', 'key'));
    }

    public function test_an_id_token_signed_with_the_public_key_as_secret_is_rejected(): void
    {
        $this->expectException(InvalidIdTokenException::class);

        $this->signIn(idToken: JWT::encode(['sub' => '42'], openssl_pkey_get_details(self::key())['key'], 'HS256', 'key'));
    }

    public function test_a_response_without_an_id_token_is_rejected(): void
    {
        $this->expectException(InvalidIdTokenException::class);

        $this->signIn(idToken: '');
    }

    public function test_a_rejected_user_is_not_available_later(): void
    {
        $provider = $this->callbackDriver($this->authorizeQuery(), ['aud' => 'other']);

        try {
            $provider->user();
            $this->fail('The ID token must be rejected.');
        } catch (InvalidIdTokenException) {
        }

        $this->expectException(InvalidStateException::class);
        $provider->user();
    }

    public function test_an_invalid_state_is_rejected(): void
    {
        $this->expectException(InvalidStateException::class);

        $this->callbackDriver(['state' => 'other'] + $this->authorizeQuery())->user();
    }

    public function test_the_url_of_the_driver_wins(): void
    {
        config(['services.besteschule.url' => 'https://beste.test/mock/']);

        $this->assertStringStartsWith('https://beste.test/mock/oauth/authorize?', $this->driver()->redirect()->getTargetUrl());
        $this->assertSame('42', $this->signIn(['iss' => 'https://beste.test/mock'])->getId());
    }
}

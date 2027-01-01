<?php

namespace SocialiteProviders\BesteSchule\Tests;

use SocialiteProviders\BesteSchule\BesteSchuleExtendSocialite;

/**
 * Applications that haven't switched to OpenID Connect depend on this behaviour.
 */
class ProviderTest extends TestCase
{
    protected function listener(): callable|array
    {
        return [BesteSchuleExtendSocialite::class, 'handle'];
    }

    public function test_the_oauth_provider_keeps_its_behaviour(): void
    {
        $query = $this->authorizeQuery($this->driver());
        $this->assertSame(['client_id', 'redirect_uri', 'scope', 'response_type', 'state'], array_keys($query));
        $this->assertSame('', $query['scope']);

        $data = [
            'id' => 42,
            'username' => 'mmuster',
            'email' => null,
            'teacher' => ['forename' => 'Maria', 'name' => 'Muster'],
            'students' => [],
        ];
        $user = $this->driver(['code' => 'code', 'state' => $query['state']], [
            '/oauth/token' => ['access_token' => 'token', 'expires_in' => 60],
            '/api/user' => ['data' => $data],
        ])->user();

        $this->assertSame('mmuster', $user->getId());
        $this->assertSame('mmuster', $user->getNickname());
        $this->assertSame('Maria Muster', $user->getName());
        $this->assertSame('mmuster@besteschule.local', $user->getEmail());
        $this->assertSame($data, $user->getRaw());
        $this->assertSame(['https://beste.test/oauth/token', 'https://beste.test/api/user'], $this->sentTo());
    }
}

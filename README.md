# beste.schule for Laravel Socialite

Sign in with [beste.schule](https://beste.schule) through [Laravel Socialite](https://laravel.com/docs/socialite).

The package has two providers:

| Provider | Protocol | `getId()` |
| --- | --- | --- |
| `OpenIdProvider` | OpenID Connect with PKCE, state, nonce and a verified ID token | the permanent account id |
| `Provider` | OAuth2, for applications that haven't switched yet | the username |

Use `OpenIdProvider` in new applications.

## Installation

The package is not on Packagist, so add the repository to `composer.json`:

```json
"repositories": [
    {
        "type": "vcs",
        "url": "https://github.com/schulverwalter/socialiteproviders-beste.schule"
    }
]
```

```bash
composer require socialiteproviders/besteschule:dev-main
```

Add the credentials to `config/services.php`:

```php
'besteschule' => [
    'url' => env('BESTESCHULE_URL', 'https://beste.schule'),
    'client_id' => env('BESTESCHULE_CLIENT_ID'),
    'client_secret' => env('BESTESCHULE_CLIENT_SECRET'),
    'redirect' => env('BESTESCHULE_REDIRECT_URI'),
],
```

Register the driver in the `boot()` method of a service provider:

```php
use Illuminate\Support\Facades\Event;
use SocialiteProviders\BesteSchule\OpenIdProvider;
use SocialiteProviders\Manager\SocialiteWasCalled;

Event::listen(function (SocialiteWasCalled $event) {
    $event->extendSocialite('besteschule', OpenIdProvider::class);
});
```

## Usage

```php
return Socialite::driver('besteschule')->redirect();
```

```php
$user = Socialite::driver('besteschule')->user();

$user->getId();          // permanent account id (`sub`), as a string
$user->getNickname();    // username
$user->getName();
$user->getEmail();       // null without an address
$user->email_verified;   // whether beste.schule has confirmed the address
$user->role;             // role at the active school, such as "teacher"
$user->school;           // ['id' => 3, 'name' => '...', 'customer' => true] or null
$user->getRaw();         // all the data of the endpoint
$user->accessTokenResponseBody['id_token'];
```

- Recognise people by `getId()` only.
- Link an existing account by its email address only when `email_verified` is true and your application has confirmed the address too.
- `school['customer']` is true only when beste.schule confirms it. Missing data counts as false, as it does for `email_verified`.

A failed sign-in throws an exception: Socialite's `InvalidStateException` for a wrong state, an `InvalidArgumentException` for an ID token that can't be verified or a sign-in that the person cancelled, and Guzzle's exceptions for failed requests.

### What is verified

[`socialiteproviders/openidconnect`](https://github.com/SocialiteProviders/OpenIDConnect) handles the protocol and verifies the ID token as described in [OpenID Connect Core, section 3.1.3.7](https://openid.net/specs/openid-connect-core-1_0.html#IDTokenValidation): signature, algorithm, issuer, audience, authorized party, times and nonce. It also handles the discovery document, PKCE and changed keys.

`OpenIdProvider` adds these rules:

- The signature check, the nonce and PKCE can't be switched off.
- The issuer must be the configured `url`, the algorithm must be RS256, and the ID token must be for your application only.
- The user data is loaded after the ID token is verified, and it must belong to the same account.

### Scopes and user data

The provider requests `openid` and `api:read`, and reads the user data from `api/me`. Add other scopes with `scopes()`, or replace them with `setScopes()`. `openid` is always requested.

An application that doesn't need the API can read the claims of the userinfo endpoint instead:

```php
// config/services.php
'besteschule' => [
    // ...
    'userinfo_uri' => 'oauth/userinfo',
],
```

```php
return Socialite::driver('besteschule')
    ->setScopes(['openid', 'profile:names', 'email', 'roles', 'tenant'])
    ->redirect();
```

There, `customer` comes from the claim `tenant_customer`. As long as the server doesn't send that claim, `customer` is false.

### Optional configuration

| Key | Default |
| --- | --- |
| `userinfo_uri` | `api/me` |
| `http_connect_timeout` | 5 seconds |
| `http_timeout` | 10 seconds |
| `proxy` | none |

`url` must use `https`. Only `localhost`, `127.0.0.1`, `::1` and `*.localhost` can use `http`. The discovery document and the keys are kept in the cache of the application for an hour. New keys are fetched as soon as an ID token uses them.

## Switching from `Provider` to `OpenIdProvider`

`Provider` is unchanged, so updating the package changes nothing. To switch:

1. Replace the stored usernames with the account ids. The id is `getRaw()['id']` with the old provider, too. Do this together with the next step, because the username no longer matches afterwards. Don't guess by the format: a username can consist of digits only.
2. Register `OpenIdProvider::class` instead of `Provider::class` or the listener `BesteSchuleExtendSocialite`.
3. Handle `getEmail()` returning null. `Provider` returns `<username>@besteschule.local` instead.
4. Use `email_verified` and `school` from the user.

`getRaw()` keeps its format, because `api/me` and `api/user` return the same data. The names of guardians are now their real names instead of the username.

A test server or mock needs:

- `.well-known/openid-configuration` with `authorization_endpoint`, `token_endpoint` and `jwks_uri`, where the addresses work from the application
- a key set at the `jwks_uri`
- ID tokens that are signed with RS256 and contain `kid` in the header and `iss` (the configured `url`), `aud`, `sub`, `exp` and `nonce`

## Tests

```bash
composer test
```

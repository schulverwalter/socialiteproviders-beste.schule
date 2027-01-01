<?php

namespace SocialiteProviders\BesteSchule\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\SocialiteServiceProvider;
use Laravel\Socialite\Two\AbstractProvider;
use SocialiteProviders\Manager\ServiceProvider;
use SocialiteProviders\Manager\SocialiteWasCalled;

abstract class TestCase extends \Orchestra\Testbench\TestCase
{
    /**
     * The requests sent to beste.schule.
     */
    protected array $sent = [];

    protected function getPackageProviders($app)
    {
        return [SocialiteServiceProvider::class, ServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('services.besteschule', [
            'url' => 'https://beste.test',
            'client_id' => 'client',
            'client_secret' => 'secret',
            'redirect' => 'https://app.test/callback',
        ]);
        $app['events']->listen(SocialiteWasCalled::class, $this->listener());
    }

    /**
     * Get the listener that registers the driver, as an application does.
     */
    abstract protected function listener(): callable|array;

    /**
     * Get a new driver for a request with the given query, in the session of the test.
     */
    protected function driver(array $query = [], array $responses = []): AbstractProvider
    {
        $request = Request::create('/callback', 'GET', $query);
        $request->setLaravelSession($this->app['session.store']);
        $this->app->instance('request', $request);

        $stack = HandlerStack::create(new MockHandler(array_map(
            fn (array $body) => new Response(200, ['Content-Type' => 'application/json'], json_encode($body)),
            $responses
        )));
        $stack->push(Middleware::history($this->sent));

        return Socialite::forgetDrivers()->driver('besteschule')->setHttpClient(new Client(['handler' => $stack]));
    }

    /**
     * Start the sign-in and get the query that the browser sends to beste.schule.
     */
    protected function authorizeQuery(?AbstractProvider $driver = null): array
    {
        parse_str(parse_url(($driver ?? $this->driver())->redirect()->getTargetUrl(), PHP_URL_QUERY), $query);

        return $query;
    }
}

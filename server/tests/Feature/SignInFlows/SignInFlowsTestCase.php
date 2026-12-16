<?php

declare(strict_types=1);

namespace Tests\Feature\SignInFlows;

use App\Enums\AddressVoucher;
use App\Enums\CredentialType;
use App\Services\SignInPages\SignInFlows;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\PublicId;
use Illuminate\Http\Request;
use Illuminate\Support\Once;
use Tests\Feature\SecondFactorPages\SecondFactorPagesTestCase;

/**
 * The base of the flows' integration tests: a flow is called as a page's controller or an operation's
 * calls it, on a request of its own with the browser's session from the database store, the guards and
 * the flow made afresh, as in a new process. A request comes either as one of the server's pages, with no
 * caller, or as a call a first-party frontend passed on through its key, which states the browser's
 * address. The browser's session id is kept between requests as the pages' cookie would keep it.
 */
abstract class SignInFlowsTestCase extends SecondFactorPagesTestCase
{
    /** The address of the frontend's own connection, which a frontend's key calls from. */
    protected const string FRONTEND_CONNECTION = '2001:db8:99::1';

    /**
     * A request of the browser, with its session started.
     *
     * @param  ?PublicId  $key  The frontend's key the call came through; null for one of the server's pages.
     * @param  array<string, string>  $attributes  Request attributes the step that passes a frontend's call sets.
     * @param  string  $userAgent  What the browser itself says it is.
     */
    protected function flowRequest(?PublicId $key = null, array $attributes = [], string $userAgent = 'A test browser'): Request
    {
        Once::flush();
        $this->app->make('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->make('auth')->forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $request = Request::create('/', 'POST', [], [], [], [
            'REMOTE_ADDR' => $key === null ? $this->browserAddress : self::FRONTEND_CONNECTION,
            'HTTP_USER_AGENT' => $userAgent,
        ]);
        $store = $this->app->make('session')->driver();
        if ($this->cookie !== null) {
            $store->setId($this->cookie);
        }
        $store->start();
        $request->setLaravelSession($store);
        if ($key === null) {
            (new AddressDetails($this->browserAddress))->keepOn($request);
        } else {
            (new AddressDetails(self::FRONTEND_CONNECTION, $this->browserAddress, AddressVoucher::FrontendKey, $key))->keepOn($request);
            (new Caller(CredentialType::IntegrationKey, integrationKeyId: $key))->keepOn($request);
        }
        foreach ($attributes as $name => $value) {
            $request->attributes->set($name, $value);
        }
        $this->swap('request', $request);

        return $request;
    }

    /**
     * End a request: its session is saved, and the browser keeps its id.
     *
     * @param  Request  $request  The request.
     */
    protected function finish(Request $request): void
    {
        $request->session()->save();
        $this->cookie = $request->session()->getId();
    }

    /**
     * The flows, made afresh as a controller would have them.
     */
    protected function flows(): SignInFlows
    {
        return $this->app->make(SignInFlows::class);
    }

    /**
     * A new key's public id, as the caller step would name it.
     */
    protected static function newKey(): PublicId
    {
        return PublicId::fromStream(random_bytes(...));
    }
}

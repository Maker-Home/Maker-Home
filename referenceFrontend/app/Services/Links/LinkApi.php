<?php

declare(strict_types=1);

namespace App\Services\Links;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiTransport;
use App\Enums\EnvironmentName;
use App\Services\Api\ApiCallLog;
use App\Services\Api\HttpApiTransport;
use App\Services\Api\RecordingApiTransport;
use Illuminate\Contracts\Container\Container;

/**
 * The API as a page opened from a link reaches it (docs/design.md SEC-32, decision 57 of the phase 2
 * plan): the generated client over the same transport as every other call, made with the link's token in
 * place of the signed-in person's. So a call from a link's page carries that token and never the token of
 * whoever is signed in through this browser, and a member who opens their own pay link pays as the link,
 * with what the link may do and nothing more. The transport is the one the container gives every call,
 * made to send the link's token ({@see HttpApiTransport::withTokens()}); a transport that is not the HTTP
 * one, as a test's fake, is used as it is.
 */
final readonly class LinkApi
{
    /**
     * @param  Container  $container  Makes the transport for the token.
     */
    public function __construct(private Container $container) {}

    /**
     * The client whose every call carries the token.
     *
     * @param  ?string  $token  The link's token; null for the exchange of a link, which then carries no
     *                          token at all, the signed-in person's included.
     */
    public function client(#[\SensitiveParameter] ?string $token): ApiClient
    {
        $transport = $this->container->make(ApiTransport::class);
        if ($transport instanceof HttpApiTransport) {
            $transport = $transport->withTokens(new LinkToken($token));
        }

        return new ApiClient($this->container->make(EnvironmentName::class)->servesDevelopmentPages()
            ? new RecordingApiTransport($transport, $this->container->make(ApiCallLog::class))
            : $transport);
    }
}

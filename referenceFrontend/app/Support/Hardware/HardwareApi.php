<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiTransport;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Enums\EnvironmentName;
use App\Services\Api\ApiCallLog;
use App\Services\Api\HttpApiTransport;
use App\Services\Api\RecordingApiTransport;
use Illuminate\Contracts\Container\Container;

/**
 * The API as the hardware that this browser is reaches it (docs/design.md HW-13): the generated client
 * over the same transport as every other call, made to call for the hardware
 * ({@see HttpApiTransport::withHardwareKey()}), so each call carries the hardware's key beside the
 * frontend's own and never the token of whoever is signed in through the browser. A transport that is not
 * the HTTP one, as a test's fake, is used as it is. On a development site the calls are recorded for the
 * development bar as every call is, and what it keeps of their headers hides the hardware's key.
 *
 * An answer of `noCredential` to a call for the hardware means the server no longer takes the key (it was
 * revoked, or its hardware retired), so the key is forgotten ({@see forgetsOn()}), and the next load of the
 * hardware's page shows the set-up page.
 */
final readonly class HardwareApi
{
    /**
     * @param  Container  $container  Makes the transport.
     * @param  HardwareKeys  $keys  The key this browser keeps.
     */
    public function __construct(
        private Container $container,
        private HardwareKeys $keys,
    ) {}

    /**
     * The client whose every call is the hardware's.
     *
     * @param  string  $key  The hardware's key.
     */
    public function client(#[\SensitiveParameter] string $key): ApiClient
    {
        $transport = $this->container->make(ApiTransport::class);
        if ($transport instanceof HttpApiTransport) {
            $transport = $transport->withHardwareKey($key);
        }

        return $this->recorded($transport);
    }

    /**
     * The client of the call that sets this browser up as hardware: the frontend's key and the code
     * alone, never the token of a person signed in through the browser ({@see NoPersonToken}).
     */
    public function setUpClient(): ApiClient
    {
        $transport = $this->container->make(ApiTransport::class);
        if ($transport instanceof HttpApiTransport) {
            $transport = $transport->withTokens(new NoPersonToken);
        }

        return $this->recorded($transport);
    }

    /**
     * Forget the key where a call for the hardware was answered as having no credential the server takes.
     *
     * @param  Refusal  $refusal  The call's refusal.
     * @return bool Whether the key was forgotten.
     */
    public function forgetsOn(Refusal $refusal): bool
    {
        if ($refusal->error->code !== RefusalCode::NoCredential->value) {
            return false;
        }
        $this->keys->forget();

        return true;
    }

    /**
     * The client over a transport, recorded for the development bar on a development site alone.
     *
     * @param  ApiTransport  $transport  The transport.
     */
    private function recorded(ApiTransport $transport): ApiClient
    {
        return new ApiClient($this->container->make(EnvironmentName::class)->servesDevelopmentPages()
            ? new RecordingApiTransport($transport, $this->container->make(ApiCallLog::class))
            : $transport);
    }
}

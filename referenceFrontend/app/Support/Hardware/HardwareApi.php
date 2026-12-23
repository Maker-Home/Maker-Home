<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiTransport;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Api\ApiCallLog;
use App\Services\Api\ApiCallStarts;
use App\Services\Api\HttpApiTransport;
use App\Services\Api\RecordingApiTransport;
use Illuminate\Contracts\Container\Container;

/**
 * The API as the hardware that this browser is reaches it: the generated client over the same transport as
 * every other call, made to call for the hardware, so each call carries the hardware's key beside the
 * frontend's own and never the token of whoever is signed in through the browser (HW-13).
 *
 * A transport that is not the HTTP one, as a test's fake, is used as it is. The calls are recorded for the
 * development bar as every call is, and what a development site keeps of their headers hides the hardware's
 * key. An answer that the key is refused means the server does not take it, revoked or its hardware retired,
 * so the key is forgotten and the next load of the hardware's page shows the set-up page.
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
     */
    public function client(#[\SensitiveParameter] string $key): ApiClient
    {
        $transport = $this->container->make(ApiTransport::class);
        if ($transport instanceof HttpApiTransport) {
            $transport = $transport->withCallerKey($key);
        }

        return $this->recorded($transport);
    }

    /**
     * Forget the key where a call for the hardware was answered as having no credential the server takes.
     *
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
     * The client over a transport, recorded for the development bar as every call is.
     */
    private function recorded(ApiTransport $transport): ApiClient
    {
        return new ApiClient(new RecordingApiTransport($transport, $this->container->make(ApiCallLog::class), $this->container->make(ApiCallStarts::class)));
    }
}

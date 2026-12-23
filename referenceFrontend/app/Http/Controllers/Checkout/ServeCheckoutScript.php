<?php

declare(strict_types=1);

namespace App\Http\Controllers\Checkout;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /checkout/plugins/{pluginId}/script.js`: a payment plugin's own small checkout script, served from
 * the frontend's own address (PAY-2, SEC-19). The text is the server's, read with the integrity value the
 * checkout page loads it under, so a changed text does not run, and the frontend holds no code for any one
 * payment company. A plugin that has no script, or is not on offer, is not found.
 */
final readonly class ServeCheckoutScript
{
    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * The script.
     *
     * @param  string  $pluginId  The plugin's id.
     *
     * @throws NotFoundHttpException When the API gives no script for the plugin.
     */
    public function __invoke(string $pluginId): Response
    {
        $script = $this->api->readPaymentPluginCheckoutScript($pluginId);
        if ($script instanceof Refusal) {
            throw new NotFoundHttpException;
        }

        return new Response($script->text, 200, ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'no-cache']);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Models\SignIn\Client;
use App\Support\FirstParty\FrontendOrigin;

/**
 * The origins of the registered clients' return addresses (docs/design.md API-14, SEC-18): where the
 * sign-in pages send a browser back to once it has signed in or given a reauthentication, and so where the
 * pages' content security policy lets a form's post end up. Each origin is made canonical by the one
 * function that makes an origin canonical ({@see FrontendOrigin}), so the pages and the first-party
 * step agree about every return address; an address it gives no origin for is left out.
 */
final readonly class ClientOrigins
{
    /**
     * Every origin a client still registered returns to, each once, in order.
     *
     * @return list<string> Each as `https://host[:port]`, the port only where it is not the scheme's default.
     */
    public function all(): array
    {
        $origins = [];
        foreach (Client::query()->where('revoked', false)->get() as $client) {
            foreach ($client->redirect_uris as $address) {
                $origin = FrontendOrigin::ofAddress($address);
                if ($origin !== null) {
                    $origins[] = $origin->text();
                }
            }
        }
        $origins = array_values(array_unique($origins));
        sort($origins);

        return $origins;
    }
}

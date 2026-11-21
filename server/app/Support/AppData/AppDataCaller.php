<?php

declare(strict_types=1);

namespace App\Support\AppData;

use App\Models\SignIn\Client;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\SignIn\CurrentAccessToken;
use Illuminate\Http\Request;

/**
 * Whose app data a call reaches (docs/design.md API-27): a call that comes through an app, a person's
 * token issued to a registered client, reaches that app's data alone; one that comes through no app, a
 * personal token, reaches its person's data of any app. The person is the permission function's: only
 * the relationship own gives the permission. Nothing here refuses a caller for being a token or a key.
 */
final readonly class AppDataCaller
{
    /**
     * The refusal of a call through an app other than the one the path names, as not found, exactly as
     * an app that does not exist; null where the call may reach the app's data.
     *
     * @param  Request  $request  The call, past the permission steps.
     * @param  Client  $client  The app the path names.
     */
    public static function refusal(Request $request, Client $client): ?Refusal
    {
        $through = CurrentAccessToken::of($request)?->clientId;

        return $through === null || $through === $client->public_id ? null : StandardRefusals::notFound();
    }
}

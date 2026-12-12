<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AppData;

use App\Http\Requests\AppData\ChangeAppDataRequest;
use App\Http\Resources\AppData\AppData;
use App\Models\People\Person;
use App\Services\AppData\AppDataService;
use App\Support\AppData\AppDataCaller;
use App\Support\Refusal;
use App\Support\SignIn\PersonClient;

/**
 * Change what an app keeps about a person (docs/design.md API-27), by a JSON Merge Patch (RFC 7396) of
 * the object: each property named is set, a property set to null is removed, a property that is an object
 * changes the one kept the same way inside, and every property not named stays. An object left with no
 * properties is removed. The change depends on nothing the app was shown, so two sent at once both land,
 * and sending it twice does what once did. Only the person changes it, through the app whose object it
 * is, or through a personal token; a call through another app is answered exactly as an app that does not exist.
 */
final readonly class ChangeAppData
{
    /**
     * @param  AppDataService  $appData  What apps keep.
     * @param  AppDataCaller  $callers  Whose app data the call reaches.
     */
    public function __construct(
        private AppDataService $appData,
        private AppDataCaller $callers,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeAppDataRequest  $request  The change.
     * @param  Person  $personId  The person the path names.
     * @param  PersonClient  $clientId  The app the path names, as the person has it.
     * @return AppData|Refusal A refusal where the call comes through another app, the one an app that does
     *                         not exist is answered; `invalidArgument` on `data` where the object once changed
     *                         would be over its size; `notFound` where the person was merged or the app
     *                         removed while the call waited.
     */
    public function __invoke(ChangeAppDataRequest $request, Person $personId, PersonClient $clientId): AppData|Refusal
    {
        $refused = $this->callers->refusal($request, $clientId->client);
        if ($refused !== null) {
            return $refused;
        }
        $changed = $this->appData->change($personId, $clientId->client, $request->changes());

        return $changed instanceof Refusal ? $changed : AppData::of($personId, $clientId->client, $changed);
    }
}

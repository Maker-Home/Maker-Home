<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AppData;

use App\Http\Resources\AppData\AppData;
use App\Models\People\Person;
use App\Services\AppData\AppDataService;
use App\Support\AppData\AppDataCaller;
use App\Support\Refusal;
use App\Support\SignIn\PersonClient;
use Illuminate\Http\Request;

/**
 * Read what an app keeps about a person (API-27): the one JSON object, the app's own, or
 * an empty object where nothing is kept. Only the person reads it. A call through an app reads that app's
 * alone, and another app's is answered exactly as an app that does not exist; a personal token, which
 * comes through no app, reads the person's object of any app it names.
 */
final readonly class ReadAppData
{
    /**
     * Holds what apps keep and the check of whose data a call reaches.
     *
     * @param  AppDataCaller  $callers  Whose app data the call reaches.
     */
    public function __construct(
        private AppDataService $appData,
        private AppDataCaller $callers,
    ) {}

    /**
     * The object.
     *
     * @param  Request  $request  The call, whose token says which app it comes through.
     * @param  Person  $personId  The person the path names.
     * @param  PersonClient  $clientId  The app the path names, as the person has it.
     * @return AppData|Refusal A refusal where the call comes through another app, the one an app that does
     *                         not exist is answered.
     */
    public function __invoke(Request $request, Person $personId, PersonClient $clientId): AppData|Refusal
    {
        $refused = $this->callers->refusal($request, $clientId->client);
        if ($refused !== null) {
            return $refused;
        }

        return AppData::of($personId, $clientId->client, $this->appData->read($personId, $clientId->client));
    }
}

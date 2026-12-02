<?php

declare(strict_types=1);

namespace App\Services\AppData;

use App\ApiClient\ApiClient;
use App\ApiClient\AppData;
use App\ApiClient\ChangeAppDataRequest;
use App\ApiClient\CurrentToken;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\CurrentPerson;
use App\Support\FrontendWiring;
use Illuminate\Container\Attributes\Scoped;
use Psr\Log\LoggerInterface;

/**
 * The app data the server keeps for this frontend and the signed-in person (docs/design.md API-27): one
 * JSON object, which holds the guided tours taken (App\Services\Tours\ToursTaken) and the theme chosen
 * (App\Services\Theme\ThemeChoice), each under a key of its own.
 *
 * It comes with the read of who is calling, which names it as an include (`readCurrentToken` with
 * `include=appData`), so no call reads it alone. Nobody signed in, a refusal, a server that is away, an
 * include not given and an answer that cannot be read are each "unknown" (null). Each write names its own keys alone
 * (`changeAppData`, a merge), so a write of one key never undoes another. One instance serves one
 * request.
 */
#[Scoped]
final class FrontendAppData
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  Who is signed in.
     * @param  FrontendWiring  $wiring  The frontend's own client id.
     * @param  LoggerInterface  $log  Where an answer that cannot be read is told.
     */
    public function __construct(
        private readonly ApiClient $api,
        private readonly CurrentPerson $person,
        private readonly FrontendWiring $wiring,
        private readonly LoggerInterface $log,
    ) {}

    /**
     * The app data, as the read of who is calling gave it.
     *
     * @return ?\stdClass Null where nobody is signed in, the read was refused, or the app data was not given.
     */
    public function data(): ?\stdClass
    {
        $token = $this->person->token();

        return $token instanceof CurrentToken ? $token->included?->appData?->data : null;
    }

    /**
     * Send one merge of the app data, naming these keys alone.
     *
     * @param  \stdClass  $patch  The keys to set.
     * @return bool Whether the server kept it; false where nobody is signed in.
     */
    public function change(\stdClass $patch): bool
    {
        $personId = $this->person->id();
        if ($personId === null) {
            return false;
        }
        try {
            $changed = $this->api->changeAppData($personId, $this->wiring->clientId(), new ChangeAppDataRequest($patch));
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The app data could not be changed', ['reason' => $failure->getMessage()]);

            return false;
        }

        return $changed instanceof AppData;
    }
}

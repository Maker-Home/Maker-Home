<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Requests\People\IdentifyPersonRequest;
use App\Http\Resources\People\Person;
use App\Services\People\PersonIdentifications;
use App\Services\People\PersonListSight;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * Find a person by a scan of their badge (docs/design.md MEM-22, ACC-5, ACC-28, SEC-10, SEC-28), called by
 * the onboarding tool when an admin scans the badge a new member shows on their phone. It takes a badge's
 * code alone and uses it once, so the same code shown again is refused as used already.
 *
 * A code that is nobody's, a credential of another type, or a badge that does not work now is answered
 * `credentialNotAccepted` with its reason, and names nobody. Codes that belong to nobody are capped for
 * the caller by the hour and by the day, and past either every scan is answered `overLimit` with the time
 * to wait, whoever's code it is. It says who the person is, never whether they may come in, and writes
 * nothing but the code's one use. It is read by a caller who may read the list of people, and the person
 * is answered as a row of that list shows them, with the fields the caller may see there: their whole
 * record is read by readPerson, which records the read. Each refused scan writes a log
 * line with its refusal's code, and never anything of the code scanned.
 */
final readonly class IdentifyPerson
{
    /**
     * @param  PersonIdentifications  $identifications  Whose badge the code is.
     * @param  PersonListSight  $sight  Whether the caller may read the list of people.
     * @param  PersonViews  $views  Reads what the answer says.
     * @param  LoggerInterface  $log  Where a refused scan is logged.
     */
    public function __construct(
        private PersonIdentifications $identifications,
        private PersonListSight $sight,
        private PersonViews $views,
        private LoggerInterface $log,
    ) {}

    /**
     * Find them.
     *
     * @param  IdentifyPersonRequest  $request  The code scanned.
     * @return Person|Refusal|RefusalResponse The person whose badge this is. A refusal: `credentialNotAccepted`
     *                                        with its reason; `overLimit` past a cap; `permissionMissing`
     *                                        for a caller who may not see everyone's name.
     */
    public function __invoke(IdentifyPersonRequest $request): Person|Refusal|RefusalResponse
    {
        $caller = Caller::of($request);
        $may = $this->sight->mayRead($caller, []);
        if ($may !== true) {
            return $may;
        }
        $found = $this->identifications->personOf($caller, $request->code());
        if ($found instanceof Refusal || $found instanceof RefusalResponse) {
            $refusal = $found instanceof RefusalResponse ? $found->refusal : $found;
            $this->log->warning('Scan refused at identifying a person', [
                'code' => $refusal->codeText(),
                ...($refusal->reason === null ? [] : ['reason' => $refusal->reason->value]),
            ]);

            return $found;
        }

        return Person::row($this->views->many([$found], $caller)[0]);
    }
}

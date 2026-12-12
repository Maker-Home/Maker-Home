<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Requests\People\IdentifyPersonRequest;
use App\Http\Resources\People\Person;
use App\Services\People\PersonIdentifications;
use App\Services\People\PersonListVisibility;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * Find a person by a scan of their badge (docs/design.md MEM-22, ACC-5, ACC-28, SEC-7, SEC-10), called by
 * the onboarding tool when an admin scans the badge a new member shows on their phone. It takes a badge's
 * code alone and uses it once, so the same code shown again is refused as used already.
 *
 * A code that is nobody's, a credential of another type, or a badge that does not work now is answered
 * `credentialNotAccepted` with its reason, and names nobody. Each such refusal is a failure of the
 * check-in class, and past its number every scan of the caller is answered `overLimit` with the time to
 * wait, whoever's code it is, until the minute ends. It says who the person is, never whether they may come in, and writes
 * nothing but the code's one use. It is read by a caller who may read the list of people, and the person
 * is answered as a row of that list shows them, with the fields the caller may see there: their whole
 * record is read by readPerson, which records the read. Each refused scan writes a log
 * line with its refusal's code, and never anything of the code scanned.
 */
final readonly class IdentifyPerson
{
    /**
     * @param  PersonIdentifications  $identifications  Whose badge the code is.
     * @param  PersonListVisibility  $visibility  Whether the caller may read the list of people.
     * @param  PersonViews  $views  Reads what the answer says.
     * @param  LoggerInterface  $log  Where a refused scan is logged.
     */
    public function __construct(
        private PersonIdentifications $identifications,
        private PersonListVisibility $visibility,
        private PersonViews $views,
        private LoggerInterface $log,
    ) {}

    /**
     * Find them.
     *
     * @param  IdentifyPersonRequest  $request  The code scanned.
     * @return Person|Refusal The person whose badge this is. A refusal: `credentialNotAccepted` with its
     *                        reason; `permissionMissing` for a caller who does not hold the permission to view people.
     */
    public function __invoke(IdentifyPersonRequest $request): Person|Refusal
    {
        $caller = Caller::of($request);
        $may = $this->visibility->mayRead($caller, []);
        if ($may !== true) {
            return $may;
        }
        $found = $this->identifications->personOf($request->code());
        if ($found instanceof Refusal) {
            $this->log->warning('Scan refused at identifying a person', [
                'code' => $found->codeText(),
                ...($found->reason === null ? [] : ['reason' => $found->reason->value]),
            ]);

            return $found;
        }

        return Person::row($this->views->many([$found], $caller)[0]);
    }
}

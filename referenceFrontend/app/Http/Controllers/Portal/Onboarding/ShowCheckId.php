<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiPool;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\IdempotencyKeys;
use App\Support\IdentityDocuments;
use App\Support\Portal\OnboardingFrom;
use App\Support\Portal\OnboardingWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/onboarding/{personId}/identity-checks/new`: Check ID, step 2 of onboarding (docs/design.md
 * MEM-22, MEM-13, MEM-18, recordIdentityCheck), a form's own page that the person's page opens in the
 * modal. The person is read with their ID checks, for their legal name, whether it is locked and the day
 * the check that locked it was made. Legal name stands above Document type, filled in, for the person
 * checking the ID to compare with it and correct; where it is locked it is drawn disabled with the day.
 * The form carries an idempotency key ({@see IdempotencyKeys}), so a press after an unsure answer records
 * no second check.
 */
final readonly class ShowCheckId
{
    /** The page's title. */
    public const string TITLE = 'Check ID';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the person cannot be read.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  OrganizationTime  $organization  The time zone a day is written in.
     * @param  UrlGenerator  $urls  The person's page and the form's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalResponses $responses,
        private IdempotencyKeys $keys,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $this->access->token();
        $person = $this->pool->readPerson($personId, PersonInclude::IdentityChecks->value)->answer();
        if ($person instanceof Refusal) {
            return $this->responses->refusedPage($person, 'readPerson', self::TITLE);
        }
        $accepting = IdentityDocuments::accepting($person, $person->included?->identityChecks->items ?? []);
        $locked = $person->legalNameLocked === true;

        return new Response($this->views->make('portal.onboarding.identityCheck', [
            'title' => self::TITLE,
            'person' => $person,
            'locked' => $locked,
            'hint' => match (true) {
                ! $locked => 'Check that the ID shows this name. Correct it if it does not. After you save, only an admin can change it.',
                $accepting === null => 'Checked against an ID. An admin can change it.',
                default => 'Checked against an ID on '.OnboardingWords::day($accepting->checkedAt, $this->organization->zone()).'. An admin can change it.',
            },
            'types' => IdentityDocuments::all(),
            'back' => $this->urls->route('portal.onboarding.person', ['personId' => $personId, ...OnboardingFrom::query($request)]),
            'action' => $this->urls->route('portal.onboarding.identityChecks.store', ['personId' => $personId, ...OnboardingFrom::query($request)]),
            'idempotencyKey' => $this->keys->forForm($request, RecordIdentityCheck::FORM),
        ])->render());
    }
}

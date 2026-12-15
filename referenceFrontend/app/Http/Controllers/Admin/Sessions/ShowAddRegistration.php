<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\CertificationHolding;
use App\ApiClient\CertificationState;
use App\ApiClient\Reference;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\OperationPermission;
use App\Support\Sessions\PricingLevelChoices;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/sessions/{sessionId}/registrations/new/{personId}`: the form by which an admin registers a
 * person for a session (docs/design.md ADM-1, `registerPersonForSession`): the reason, and whether at no
 * charge or with an invoice left for the person to pay. No saved method of anyone's is charged. It is a
 * form's own page, which the list of people found opens in a modal, and a page of its own with script
 * off. The person's name is read where the admin may read it; a person the API does not find is not
 * found here either. Where the class requires certifications (readSession) it names them, and where the
 * admin may see every holding of the person's (listPersonCertificationHoldings, given them with no limit
 * by their own permissions, listPersonPermissions) it names those the person does not hold, current or
 * due for renewal. Where the admin's view is limited to a program or an area, what they lack is not said,
 * since a holding outside the limit is not seen. An admin's registration is not refused for them (CERT-5),
 * so the admin goes on.
 */
final readonly class ShowAddRegistration
{
    /** The page's title. */
    public const string TITLE = 'Add a person';

    /** The most of a person's holdings read. */
    private const int HOLDINGS_READ = 200;

    /** The most pages of the admin's own permissions read. */
    private const int PERMISSION_PAGES = 5;

    /** The permissions read on one page. */
    private const int PERMISSION_PAGE = 200;

    /** The form's name, as its refusal names it. */
    public const string FORM = 'addRegistration';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $responses  The page when the API does not find the person.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $access  Who the admin is, and whether they may see a person's certifications.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $responses,
        private IdempotencyKeys $keys,
        private Factory $views,
        private CurrentPerson $access,
    ) {}

    /**
     * The form.
     *
     * @param  Request  $request  The request, with what the last sending left.
     * @param  string  $sessionId  The session's id, from the path.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId, string $personId): Response
    {
        $this->access->token();
        $askedPerson = $this->pool->readPerson($personId);
        $askedEvent = $this->pool->readSession($sessionId);
        $person = $askedPerson->answer();
        if ($person instanceof Refusal && $person->error->code === RefusalCode::NotFound->value) {
            return $this->responses->refusedPage($person, 'readPerson', self::TITLE);
        }

        $session = $askedEvent->answer();
        $required = $session instanceof Refusal ? [] : ($session->requiredCertifications ?? []);

        return new Response($this->views->make('admin.sessions.addRegistration', [
            'sessionId' => $sessionId,
            'personId' => $personId,
            'name' => $person instanceof Refusal ? null : $person->displayName,
            'key' => $this->keys->forForm($request, self::FORM),
            'required' => array_map(static fn (Reference $certification): string => $certification->name, $required),
            'lacking' => $this->lacking($required, $personId),
            'levels' => $session instanceof Refusal ? [] : PricingLevelChoices::options($session),
        ])->render());
    }

    /**
     * The names of the certifications the class requires that the person does not hold, current or due
     * for renewal; null where the admin's view of the person's holdings is not whole, so that what they
     * lack cannot be said.
     *
     * @param  list<Reference>  $required  What the class requires.
     * @param  string  $personId  The person's id.
     * @return ?list<string> Empty where it requires none, or the person holds all of it.
     */
    private function lacking(array $required, string $personId): ?array
    {
        if ($required === []) {
            return [];
        }
        if (! $this->access->mayCall('listPersonCertificationHoldings') || ! $this->seesEveryHolding()) {
            return null;
        }
        $holdings = $this->pool->listPersonCertificationHoldings($personId, limit: self::HOLDINGS_READ)->answer();
        if ($holdings instanceof Refusal || $holdings->nextCursor !== null) {
            return null;
        }
        $held = array_map(
            static fn (CertificationHolding $holding): string => $holding->certification->id,
            array_filter($holdings->items, static fn (CertificationHolding $holding): bool => in_array($holding->state, [CertificationState::Current, CertificationState::DueForRenewal], true)),
        );

        return array_values(array_map(
            static fn (Reference $certification): string => $certification->name,
            array_filter($required, static fn (Reference $certification): bool => ! in_array($certification->id, $held, true)),
        ));
    }

    /**
     * Whether the admin may see a person's holdings with no limit to a program or an area, as their own
     * permissions answer it; false where the answer cannot be read.
     */
    private function seesEveryHolding(): bool
    {
        $me = $this->access->id();
        if ($me === null) {
            return false;
        }
        $cursor = null;
        for ($page = 0; $page < self::PERMISSION_PAGES; $page++) {
            $read = $this->pool->listPersonPermissions($me, $cursor, self::PERMISSION_PAGE)->answer();
            if ($read instanceof Refusal) {
                return false;
            }
            foreach ($read->items as $held) {
                if ($held->permission === OperationPermission::of('listPersonCertificationHoldings')) {
                    return $held->limitedTo === [];
                }
            }
            $cursor = $read->nextCursor;
            if ($cursor === null) {
                return false;
            }
        }

        return false;
    }
}

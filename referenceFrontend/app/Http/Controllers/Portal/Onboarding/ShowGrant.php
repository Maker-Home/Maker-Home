<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\Certification;
use App\ApiClient\CertificationState;
use App\ApiClient\Person;
use App\ApiClient\PersonInclude;
use App\ApiClient\Reference;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\OnboardingFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/onboarding/{personId}/grant`: Grant, the last step of a person's onboarding
 * (docs/design.md MEM-22, CERT-15, grantCertification), the confirm that the person's page opens in the
 * modal. Opened from a program ({@see OnboardingFrom}), it names the certifications the program grants that
 * the person does not hold (`readProgram`); opened with no program, those entering requires
 * (`listCertifications` with `requiredToEnter`); in either list's order, and only those the person does
 * not hold, current or due for renewal, read again with their certifications. With none left, it says
 * so and offers only Close. Note is filled in and open to change. The form carries an idempotency key
 * ({@see IdempotencyKeys}), from which each grant's own is made.
 */
final readonly class ShowGrant
{
    /** The page's title. */
    public const string TITLE = 'Grant';

    /** What the confirm says where nothing is left to grant. */
    public const string NOTHING_LEFT = 'There is nothing left to grant.';

    /** What Note is filled in with. */
    public const string NOTE = 'Onboarded after the tour.';

    /** The most certifications required to enter read: the largest page the API gives. */
    public const int REQUIRED = 200;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  The API.
     * @param  PortalResponses  $responses  The page when the person or what is granted cannot be read.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  UrlGenerator  $urls  The person's page and the form's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private ApiClient $api,
        private PortalResponses $responses,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left and where the person's page was opened from.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $this->access->token();
        $person = $this->pool->readPerson($personId, PersonInclude::CertificationHoldings->value)->answer();
        if ($person instanceof Refusal) {
            return $this->responses->refusedPage($person, 'readPerson', self::TITLE);
        }
        $from = OnboardingFrom::query($request);
        $granted = self::granted($this->api, $from[OnboardingFrom::PROGRAM] ?? null);
        if ($granted instanceof Refusal) {
            return $this->responses->refusedPage($granted, isset($from[OnboardingFrom::PROGRAM]) ? 'readProgram' : 'listCertifications', self::TITLE);
        }

        return new Response($this->views->make('portal.onboarding.grant', [
            'title' => self::TITLE,
            'person' => $person,
            'certifications' => self::stillToGrant($person, $granted),
            'note' => self::NOTE,
            'back' => $this->urls->route('portal.onboarding.person', ['personId' => $personId, ...$from]),
            'action' => $this->urls->route('portal.onboarding.grant.store', ['personId' => $personId, ...$from]),
            'idempotencyKey' => $this->keys->forForm($request, null),
        ])->render());
    }

    /**
     * What the step grants, each by id and name, in order: the certifications the program grants, or,
     * with no program, those entering requires.
     *
     * @param  ApiClient  $api  The API.
     * @param  ?string  $programId  The program the person's page was opened from; null for none.
     * @return list<array{id: string, name: string}>|Refusal The refusal of the program's read or of the list.
     */
    public static function granted(ApiClient $api, ?string $programId): array|Refusal
    {
        if ($programId !== null) {
            $program = $api->readProgram($programId);

            return $program instanceof Refusal ? $program : array_map(static fn (Reference $certification): array => ['id' => $certification->id, 'name' => $certification->name], $program->grantedCertifications ?? []);
        }
        $required = $api->listCertifications(requiredToEnter: true, limit: self::REQUIRED);

        return $required instanceof Refusal ? $required : array_map(static fn (Certification $certification): array => ['id' => $certification->id, 'name' => $certification->name], $required->items);
    }

    /**
     * Those of the certifications given that the person does not hold, current or due for renewal, in
     * their order.
     *
     * @param  Person  $person  The person, read with their certifications.
     * @param  list<array{id: string, name: string}>  $granted  What the step grants.
     * @return list<array{id: string, name: string}>
     */
    public static function stillToGrant(Person $person, array $granted): array
    {
        $held = [];
        foreach ($person->included?->certificationHoldings->items ?? [] as $holding) {
            $state = $holding->state instanceof CertificationState ? $holding->state : CertificationState::tryFrom($holding->state);
            if ($state === CertificationState::Current || $state === CertificationState::DueForRenewal) {
                $held[$holding->certification->id] = true;
            }
        }

        return array_values(array_filter($granted, static fn (array $certification): bool => ! isset($held[$certification['id']])));
    }
}

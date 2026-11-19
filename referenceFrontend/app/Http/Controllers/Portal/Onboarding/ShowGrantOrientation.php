<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\Certification;
use App\ApiClient\CertificationList;
use App\ApiClient\CertificationState;
use App\ApiClient\Person;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalAnswers;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/onboarding/{personId}/orientation/grant`: Grant, on step 5 of a person's onboarding
 * (docs/design.md MEM-22, CERT-15, grantCertification), the confirm that the person's page opens in the
 * modal. It reads the person with their certifications and what entering requires again, so it names only
 * the certifications required to enter that the person does not hold, current or due for renewal, in the
 * list's order; with none left, it says so and offers only Close. Note is filled in and open to change. The form carries an idempotency key
 * ({@see IdempotencyKeys}), from which each grant's own is made.
 */
final readonly class ShowGrantOrientation
{
    /** The page's title. */
    public const string TITLE = 'Grant orientation';

    /** What the confirm says where nothing is left to grant. */
    public const string NOTHING_LEFT = 'There is nothing left to grant.';

    /** What Note is filled in with. */
    public const string NOTE = 'Onboarded after the tour.';

    /** The most certifications required to enter read: the largest page the API gives. */
    public const int REQUIRED = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalAnswers  $answers  The page when the person or what entering requires cannot be read.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  UrlGenerator  $urls  The person's page and the form's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalAnswers $answers,
        private IdempotencyKeys $keys,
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
        $person = $this->api->readPerson($personId, PersonInclude::CertificationHoldings->value);
        if ($person instanceof Refusal) {
            return $this->answers->refusedPage($person, 'readPerson', self::TITLE);
        }
        $required = $this->api->listCertifications(requiredToEnter: true, limit: self::REQUIRED);
        if ($required instanceof Refusal) {
            return $this->answers->refusedPage($required, 'listCertifications', self::TITLE);
        }
        $toGrant = self::stillToGrant($person, $required);

        return new Response($this->views->make('portal.onboarding.grantOrientation', [
            'title' => self::TITLE,
            'person' => $person,
            'certifications' => array_map(static fn (Certification $certification): array => ['id' => $certification->id, 'name' => $certification->name], $toGrant),
            'note' => self::NOTE,
            'back' => $this->urls->route('portal.onboarding.person', ['personId' => $personId]),
            'action' => $this->urls->route('portal.onboarding.orientation.store', ['personId' => $personId]),
            'idempotencyKey' => $this->keys->forForm($request, null),
        ])->render());
    }

    /**
     * The certifications required to enter that the person does not hold, current or due for renewal,
     * in the list's order.
     *
     * @param  Person  $person  The person, read with their certifications.
     * @param  CertificationList  $required  What entering requires.
     * @return list<Certification>
     */
    public static function stillToGrant(Person $person, CertificationList $required): array
    {
        $held = [];
        foreach ($person->included?->certificationHoldings->items ?? [] as $holding) {
            $state = $holding->state instanceof CertificationState ? $holding->state : CertificationState::tryFrom($holding->state);
            if ($state === CertificationState::Current || $state === CertificationState::DueForRenewal) {
                $held[$holding->certification->id] = true;
            }
        }

        return array_values(array_filter($required->items, static fn (Certification $certification): bool => ! isset($held[$certification->id])));
    }
}

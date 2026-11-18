<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CertificationHolding;
use App\ApiClient\CertificationState;
use App\ApiClient\CertificationSummary;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}/registrations/new/{personId}`: the form by which an admin registers a
 * person for an event (docs/design.md ADM-1, `registerPersonForEvent`): the reason, and whether at no
 * charge or with an invoice left for the person to pay. No saved method of anyone's is charged. It is a
 * form's own page, which the list of people found opens in a modal, and a page of its own with script
 * off. The person's name is read where the admin may read it; a person the API does not find is not
 * found here either. Where the class requires certifications (readEvent) and the admin may see the
 * person's holdings (listPersonCertificationHoldings), it names those the person does not hold, current
 * or due for renewal: an admin's registration is not refused for them (CERT-5), so the admin goes on.
 */
final readonly class ShowAddRegistration
{
    /** The page's title. */
    public const string TITLE = 'Add a person';

    /** The most of a person's holdings read. */
    private const int HOLDINGS_READ = 200;

    /** The form's name, as its refusal names it. */
    public const string FORM = 'addRegistration';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API does not find the person.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $access  Whether the admin may see a person's certifications.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private IdempotencyKeys $keys,
        private Factory $views,
        private CurrentPerson $access,
    ) {}

    /**
     * The form.
     *
     * @param  Request  $request  The request, with what the last sending left.
     * @param  string  $eventId  The event's id, from the path.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $eventId, string $personId): Response
    {
        $person = $this->api->readPerson($personId);
        if ($person instanceof Refusal && $person->error->code === RefusalCode::NotFound->value) {
            return $this->answers->refusedPage($person, 'readPerson', self::TITLE);
        }

        return new Response($this->views->make('admin.events.addRegistration', [
            'eventId' => $eventId,
            'personId' => $personId,
            'name' => $person instanceof Refusal ? null : $person->name,
            'key' => $this->keys->forForm($request, self::FORM),
            'lacking' => $this->lacking($eventId, $personId),
        ])->render());
    }

    /**
     * The names of the certifications the class requires that the person does not hold, current or due
     * for renewal, by name; empty where it requires none, or the admin may not see the person's holdings.
     *
     * @param  string  $eventId  The event's id.
     * @param  string  $personId  The person's id.
     * @return list<string>
     */
    private function lacking(string $eventId, string $personId): array
    {
        if (! $this->access->holds(PermissionKey::CertificationsHoldingView)) {
            return [];
        }
        $event = $this->api->readEvent($eventId);
        $required = $event instanceof Refusal ? [] : ($event->requiredCertifications ?? []);
        if ($required === []) {
            return [];
        }
        $holdings = $this->api->listPersonCertificationHoldings($personId, limit: self::HOLDINGS_READ);
        if ($holdings instanceof Refusal) {
            return [];
        }
        $held = array_map(
            static fn (CertificationHolding $holding): string => $holding->certification->id,
            array_filter($holdings->items, static fn (CertificationHolding $holding): bool => in_array($holding->state, [CertificationState::Current, CertificationState::DueForRenewal], true)),
        );

        return array_values(array_map(
            static fn (CertificationSummary $certification): string => $certification->name,
            array_filter($required, static fn (CertificationSummary $certification): bool => ! in_array($certification->id, $held, true)),
        ));
    }
}

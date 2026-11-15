<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminAnswers;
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
 * found here either.
 */
final readonly class ShowAddRegistration
{
    /** The page's title. */
    public const string TITLE = 'Add a person';

    /** The form's name, as its refusal names it. */
    public const string FORM = 'addRegistration';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API does not find the person.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private IdempotencyKeys $keys,
        private Factory $views,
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
        ])->render());
    }
}

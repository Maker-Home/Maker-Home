<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Services;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\Service;
use App\Services\Admin\AdminAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/services/new`: the form that gives a person a service (docs/design.md
 * SVC-2, assignService): the person (readPerson), and each price of each service on offer to choose from
 * (listServices), a service with no free unit said so and not offered; then whether its first term is
 * given without charge, with the reason, or charged to the saved card of the person who pays for them.
 * Two calls. It is opened from the person's page. The form carries an idempotency key
 * ({@see IdempotencyKeys}), the one it last sent where that sending's outcome is not known, so a press
 * after an unsure answer gives no second holding.
 */
final readonly class ShowAssignService
{
    /** The page's title. */
    public const string TITLE = 'Assign a service';

    /** How many services are offered: the largest page the API gives. */
    private const int SERVICES_READ = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  The services' refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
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
        $person = $this->api->readPerson($personId);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', self::TITLE);
        }
        $services = $this->api->listServices(null, self::SERVICES_READ);

        return new Response($this->views->make('admin.services.assign', [
            'person' => $person,
            'services' => $services instanceof Refusal ? [] : array_values(array_filter($services->items, static fn (Service $service): bool => $service->offered)),
            'servicesRefusal' => $services instanceof Refusal ? $this->refusals->forPerson($services, 'listServices') : null,
            'idempotencyKey' => $this->keys->forForm($request, AssignService::FORM),
        ])->render());
    }
}

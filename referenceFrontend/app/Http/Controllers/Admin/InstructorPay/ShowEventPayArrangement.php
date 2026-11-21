<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarInstructor;
use App\ApiClient\PayShare;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}/payArrangement`: the Instructor pay form of a class (docs/design.md INS-3,
 * EVT-11, setEventPayArrangement), its own page, which the class's page opens in a modal. It is filled from
 * the arrangement in force that readEvent answers, its course's where the class has none of its own,
 * and a flat fee for the class where nothing is set. A class taught by more than one has a percent for each
 * instructor, filled with the shares in force, or empty for a person not given the arrangement. A class
 * that can no longer change is still drawn here: its save is answered by the server's refusal.
 */
final readonly class ShowEventPayArrangement
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  OrganizationTime  $organization  The organization's currency.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The form's address and the class's page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private OrganizationTime $organization,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(string $eventId): Response
    {
        $unopened = $this->pages->unlessRoleGives(PermissionKey::EventsEventViewAll, 'Instructor pay');
        if ($unopened !== null) {
            return $unopened;
        }
        $managed = $this->api->readEvent($eventId);
        if ($managed instanceof Refusal) {
            return $this->pages->refusedPage($managed, 'readEvent', 'Instructor pay');
        }
        $arrangement = $managed->payArrangement;
        $shares = $arrangement !== null
            ? array_map(static fn (PayShare $share): array => ['personId' => $share->personId, 'name' => $share->name, 'percent' => (string) $share->percent], $arrangement->shares)
            : array_map(static fn (CalendarInstructor $instructor): array => ['personId' => $instructor->id, 'name' => $instructor->name, 'percent' => ''], $managed->instructors ?? []);

        return new Response($this->views->make('admin.instructorPay.form', [
            'action' => $this->urls->route('admin.events.payArrangement.set', ['eventId' => $managed->id]),
            'back' => $this->urls->route('admin.events.show', ['eventId' => $managed->id]),
            'currency' => $this->organization->organization()->currency ?? 'USD',
            'drawn' => PayArrangementInput::drawn($arrangement),
            'shares' => count($shares) > 1 ? $shares : [],
            'etag' => $managed->etag,
        ])->render());
    }
}

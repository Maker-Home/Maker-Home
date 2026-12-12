<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Models\Courses\Course;
use App\Services\Courses\Courses;
use App\Services\Purchases\PurchasePlacing;
use App\Services\Registrations\EventPurchases;
use App\Services\Registrations\RegistrationLinks;
use App\Services\Registrations\RegistrationReader;
use App\Support\Events\CourseDetails;
use App\Support\Refusal;
use App\Support\Registrations\EventPurchaseAsk;
use App\Support\System\SystemSettings;
use Psr\Clock\ClockInterface;

/**
 * What the browser specs of the pages a nonmember's confirmation leads to build on
 * (docs/codingStandards.md, Browser tests; docs/design.md EVT-4, EVT-7, SEC-32): a registration a
 * nonmember made by buying a seat, with the two links its confirmation carries.
 *
 * Every call makes an area, a category, a course, an event and an address of its own, so what one spec
 * makes never meets what another made. Each is made through the parts' own services, the purchase as the
 * panel opens it and completed with nothing to pay as its press completes it. The caller sets who is
 * acting, as with {@see EventFixture}.
 */
final readonly class NonmemberRegisterScreensFixture
{
    /** The address of the caller the purchase is opened from, one set aside for examples. */
    private const string CALLER_ADDRESS = '198.51.100.20';

    /**
     * @param  AreaFixture  $areas  The area.
     * @param  EventCategoryFixture  $categories  The category.
     * @param  CourseFixture  $courses  The course's shape.
     * @param  Courses  $coursesPart  Answers a course's facts.
     * @param  EventFixture  $events  The event.
     * @param  EventPurchases  $purchases  Opens the purchase of a seat.
     * @param  PurchasePlacing  $placing  Completes it with nothing to pay.
     * @param  RegistrationReader  $registrations  The registration it made.
     * @param  RegistrationLinks  $links  The two links, as the confirmation's worker makes them.
     * @param  SettingsReader  $settings  The frontend's address, which each link opens.
     * @param  RandomSource  $random  The tail of the address typed.
     * @param  ClockInterface  $clock  Now, from which the event is placed.
     */
    public function __construct(
        private AreaFixture $areas,
        private EventCategoryFixture $categories,
        private CourseFixture $courses,
        private Courses $coursesPart,
        private EventFixture $events,
        private EventPurchases $purchases,
        private PurchasePlacing $placing,
        private RegistrationReader $registrations,
        private RegistrationLinks $links,
        private SettingsReader $settings,
        private RandomSource $random,
        private ClockInterface $clock,
    ) {}

    /**
     * A free class for everyone that asks no agreement, three days on, for which "Sample Visitor" bought one
     * seat at a new address nobody signs in with, completed with nothing to pay; and the two links of its
     * confirmation, each as the frontend's path with its query.
     *
     * @return array{registrationId: string, manage: string, confirm: string}
     *
     * @throws \LogicException When a part refuses what is made, or no frontend's address is set.
     */
    public function confirmationLinks(): array
    {
        $start = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->setTime(18, 0)->modify('+3 days');
        $course = $this->getDetails($this->courses->withTwoPrices(0, 0, 0, 8));
        $event = $this->events->event('Free class for anyone', [$this->categories->category()], EventFixture::area($this->areas->area()), $start, ['courseId' => $course->id, 'agreementsAsked' => false]);
        $email = 'visitor-'.bin2hex($this->random->bytes(4)).'@example.org';
        $started = $this->purchases->start(new EventPurchaseAsk($event, null, true, [], 'Sample Visitor', $email, null, [], self::CALLER_ADDRESS));
        if ($started instanceof Refusal) {
            throw new \LogicException("The sample seat was refused: {$started->devMessage}");
        }
        $completed = $this->placing->completeFree($started->view->purchase);
        if ($completed instanceof Refusal) {
            throw new \LogicException("The sample seat was not completed: {$completed->devMessage}");
        }
        $registration = $this->registrations->ofPurchase($started->view->purchase->id)[0] ?? throw new \LogicException('The sample seat made no registration.');

        return [
            'registrationId' => $registration->public_id,
            'manage' => $this->path($this->links->manageLink($registration)),
            'confirm' => $this->path($this->links->confirmAddressLink($registration)),
        ];
    }

    /**
     * A link as the frontend's path with its query.
     *
     * @param  ?string  $link  The link's whole address; null where none was made.
     *
     * @throws \LogicException Where no link was made, as where no frontend's address is set.
     */
    private function path(?string $link): string
    {
        $frontend = rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/');
        if ($link === null || $frontend === '' || ! str_starts_with($link, $frontend)) {
            throw new \LogicException('No link was made: the frontend\'s address is not set.');
        }

        return substr($link, strlen($frontend));
    }

    /**
     * A course's facts, as the events part reads them.
     *
     * @param  Course  $course  The course.
     *
     * @throws \LogicException When the course is not on record.
     */
    private function getDetails(Course $course): CourseDetails
    {
        return $this->coursesPart->find($course->public_id) ?? throw new \LogicException('The sample course is not on record.');
    }
}

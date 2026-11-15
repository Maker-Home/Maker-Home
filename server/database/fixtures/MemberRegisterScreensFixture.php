<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Enums\Integrations\PluginWork;
use App\Models\Agreements\Agreement;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Agreements\AgreementBook;
use App\Services\Courses\Courses;
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Services\Payments\PaymentMethods;
use App\Support\Agreements\NewAgreement;
use App\Support\EventGround\CourseFacts;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;

/**
 * What the browser specs of a member registering build on (docs/codingStandards.md, Browser tests;
 * docs/design.md EVT-3, EVT-7, EVT-12): a free class, a priced class that asks the waiver, and a class
 * whose one seat is taken, each made through the events part's services from the clock, under placeholder
 * names, with a waiver of their own named as the one events ask; and a member in good standing who signs
 * in with a password and, where the development payment plugin is on the machine, as it is on the browser
 * stage, a saved card it gave through a checkout that charges nothing.
 *
 * Every call makes rooms, a category, courses and a waiver of its own, so what one spec makes never meets
 * what another made. The setting that names the waiver is the one thing every call changes for all: the
 * stage's specs run one at a time. The caller sets who is acting, as with {@see EventFixture}.
 */
final readonly class MemberRegisterScreensFixture
{
    /** The development payment plugin, by its manifest's name. */
    private const string PLUGIN = 'SamplePayments';

    /**
     * @param  RoomFixture  $rooms  The rooms.
     * @param  EventCategoryFixture  $categories  The categories.
     * @param  CourseFixture  $courses  The courses' shapes.
     * @param  Courses  $coursesPart  Answers a course's facts.
     * @param  EventFixture  $events  The events.
     * @param  SignInPagesFixture  $signIns  People who sign in.
     * @param  MembershipFixture  $memberships  A membership in good standing.
     * @param  RegistrationFixture  $registrations  The one who takes the full class's seat.
     * @param  AgreementBook  $agreementBook  Makes the waiver.
     * @param  SettingFixture  $settings  Names it as the waiver events ask.
     * @param  PluginRegistry  $registry  The plugins on this machine.
     * @param  PluginAdministration  $administration  Puts the development payment plugin in use.
     * @param  PaymentMethods  $methods  Saves the member's card.
     * @param  ConnectionInterface  $database  The transactions the waiver and the plugin's state are made in.
     * @param  ClockInterface  $clock  Now, from which every event is placed.
     */
    public function __construct(
        private RoomFixture $rooms,
        private EventCategoryFixture $categories,
        private CourseFixture $courses,
        private Courses $coursesPart,
        private EventFixture $events,
        private SignInPagesFixture $signIns,
        private MembershipFixture $memberships,
        private RegistrationFixture $registrations,
        private AgreementBook $agreementBook,
        private SettingFixture $settings,
        private PluginRegistry $registry,
        private PluginAdministration $administration,
        private PaymentMethods $methods,
        private ConnectionInterface $database,
        private ClockInterface $clock,
    ) {}

    /**
     * The events, from tomorrow on, and the waiver they ask: a class for everyone that is free for members
     * and asks no waiver; a class for everyone at a member's price of 160 and a nonmember's of 220 that
     * asks the waiver; and a free class of one seat, taken by another member.
     *
     * @return array{freeClass: Event, pricedClass: Event, fullClass: Event, waiver: Agreement}
     *
     * @throws \LogicException When a part refuses what is made.
     */
    public function events(): array
    {
        $room = $this->rooms->room('Room one');
        $other = $this->rooms->room('Room two');
        $category = $this->categories->category('Sample category');
        $day = fn (int $days, int $hour): \DateTimeImmutable => \DateTimeImmutable::createFromInterface($this->clock->now())
            ->setTimezone(new \DateTimeZone('UTC'))->setTime($hour, 0)->modify("+{$days} days");
        $waiver = $this->database->transaction(fn (): Agreement|Refusal => $this->agreementBook->create(new NewAgreement('waiver'.bin2hex(random_bytes(5)), 'Liability waiver', "A sample waiver.\nYou take part at your own risk.", false, null)));
        if ($waiver instanceof Refusal) {
            throw new \LogicException("The sample waiver was refused: {$waiver->devMessage}");
        }
        $this->settings->set(RegistrationSettings::WAIVER_AGREEMENT, $waiver->key);
        $free = $this->facts($this->courses->withTwoPrices(0, 4000, 0, 8));
        $priced = $this->facts($this->courses->withTwoPrices(16000, 22000, 0, 8));
        $one = $this->facts($this->courses->withTwoPrices(0, 0, 0, 1));
        $full = $this->events->event('Class of one seat', [$category], EventFixture::room($other), $day(3, 18), ['courseId' => $one->id, 'waiverAsked' => false]);
        $this->registrations->registered($full, $this->signIns->withoutPassword()['person']);

        return [
            'freeClass' => $this->events->event('Free sample class', [$category], EventFixture::room($room), $day(1, 18), ['courseId' => $free->id, 'waiverAsked' => false]),
            'pricedClass' => $this->events->event('Priced sample class', [$category], EventFixture::room($other), $day(2, 18), ['courseId' => $priced->id, 'waiverAsked' => true]),
            'fullClass' => $full,
            'waiver' => $waiver,
        ];
    }

    /**
     * A member who signs in with a password and holds a membership in good standing today, with a saved
     * card where the development payment plugin is on this machine.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, membership: Membership, card: bool}
     */
    public function member(string $password): array
    {
        $made = $this->signIns->withPassword($password);

        return [
            ...$made,
            'membership' => $this->memberships->inGoodStanding(null, $made['person']),
            'card' => $this->saveCard($made['person']),
        ];
    }

    /**
     * Save a card for a person through a checkout of the development payment plugin that charges nothing,
     * as a person's own would; outside any transaction, since the plugin keeps a checkout it began only
     * once the transaction it began in has ended. The plugin is put in use where it is not.
     *
     * @param  Person  $person  Whose card it is.
     * @return bool Whether a card was saved: false where the plugin is not on this machine.
     */
    private function saveCard(Person $person): bool
    {
        $plugin = $this->plugin();
        $handed = $plugin === null ? null : $this->registry->paymentPlugin($plugin, PluginWork::New);
        if ($plugin === null || ! $handed instanceof GuardedPaymentPlugin) {
            return false;
        }
        $reference = 'screens-card-'.$person->public_id;
        $nothing = $this->events->money(0);
        $start = $handed->beginCheckout(new PaymentCheckoutRequest($reference, 'key-'.$reference, $nothing, true, 'A saved card'));
        if (! $start instanceof PaymentCheckoutStart) {
            return false;
        }
        $outcome = $handed->completeCheckout(new PaymentCheckoutCompletion($reference, 'key-'.$reference, $nothing, true, 'A saved card', ['checkout' => $start->companyReference, 'testOutcome' => 'succeeded'], $start->companyReference));
        if (! $outcome instanceof PaymentCheckoutOutcome || $outcome->savedMethod === null) {
            return false;
        }

        return ! $this->methods->save($person, $plugin, $outcome->savedMethod) instanceof Refusal;
    }

    /**
     * The development payment plugin, in use: put in use where it is not; null where it is not on this
     * machine.
     */
    private function plugin(): ?InstalledPlugin
    {
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->manifest->capability !== Capability::PaymentInterface || $plugin->manifest->name !== self::PLUGIN) {
                continue;
            }
            if ($plugin->state === PluginState::InUse) {
                return $plugin;
            }
            $changed = $this->database->transaction(fn (): InstalledPlugin|Refusal => $this->administration->changeState($plugin, PluginState::InUse));

            return $changed instanceof InstalledPlugin ? $changed : null;
        }

        return null;
    }

    /**
     * A course's facts, as the events part reads them.
     *
     * @param  Course  $course  The course.
     *
     * @throws \LogicException When the course is not on record.
     */
    private function facts(Course $course): CourseFacts
    {
        return $this->coursesPart->find($course->public_id) ?? throw new \LogicException('The sample course is not on record.');
    }
}

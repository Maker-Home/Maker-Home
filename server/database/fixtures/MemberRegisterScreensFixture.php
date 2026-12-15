<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Enums\Sessions\ProgramType;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Documents\AttachedDocuments;
use App\Services\Documents\DocumentRepository;
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Services\Payments\PaymentMethods;
use App\Services\Programs\Programs;
use App\Support\ActedBy;
use App\Support\Documents\DocumentWriting;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Programs\NewProgram;
use App\Support\Refusal;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\ProgramDetails;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;

/**
 * What the browser specs of a member registering build on (docs/codingStandards.md, Browser tests;
 * docs/design.md EVT-3, EVT-7, EVT-12): a free class, a priced class that asks the agreement, and a class
 * whose one seat is taken, each made through the events part's services from the clock, under placeholder
 * names, with an agreement of their own named as the one events ask; a class whose program carries an
 * agreement to sign and a handout, named with the caller's word (CNT-7, AGR-5); and a member in good
 * standing who signs in with a password and, where the development payment plugin is on the machine, as it
 * is on the browser stage, a saved card it gave through a checkout that charges nothing.
 *
 * Every call makes areas, a category, programs and an agreement of its own, so what one spec makes never meets
 * what another made. The setting that names the agreement is the one thing every call changes for all: the
 * stage's specs run one at a time. The caller sets who is acting, as with {@see SessionFixture}.
 */
final readonly class MemberRegisterScreensFixture
{
    /** The development payment plugin, by its manifest's name. */
    private const string PLUGIN = PaymentPluginUsesFixture::DEVELOPMENT_PLUGIN;

    /**
     * @param  AreaFixture  $areas  The areas.
     * @param  CategoryFixture  $categories  The categories.
     * @param  ProgramFixture  $programs  The programs' shapes.
     * @param  Programs  $programsPart  Answers a program's facts.
     * @param  SessionFixture  $sessions  The sessions.
     * @param  SignInPagesFixture  $signIns  People who sign in.
     * @param  MembershipFixture  $memberships  A membership in good standing.
     * @param  RegistrationFixture  $registrations  The one who takes the full class's seat.
     * @param  AgreementFixture  $agreementFixture  Makes the agreement.
     * @param  PluginRegistry  $registry  The plugins on this machine.
     * @param  PluginAdministration  $administration  Puts the development payment plugin in use.
     * @param  PaymentMethods  $methods  Saves the member's card.
     * @param  ConnectionInterface  $database  The transactions the agreement and the plugin's state are made in.
     * @param  ClockInterface  $clock  Now, from which every session is placed.
     * @param  PaymentPluginUsesFixture  $uses  Gives the plugin a yes in every column of the payment settings.
     * @param  DocumentRepository  $documents  Makes the handout of the class whose program carries an agreement.
     * @param  AttachedDocuments  $attached  Sets that program's list of documents.
     * @param  SignedAgreementFixture  $signedAgreements  Lists the agreement on the area of the class that asks it.
     */
    public function __construct(
        private AreaFixture $areas,
        private CategoryFixture $categories,
        private ProgramFixture $programs,
        private Programs $programsPart,
        private SessionFixture $sessions,
        private SignInPagesFixture $signIns,
        private MembershipFixture $memberships,
        private RegistrationFixture $registrations,
        private AgreementFixture $agreementFixture,
        private PluginRegistry $registry,
        private PluginAdministration $administration,
        private PaymentMethods $methods,
        private ConnectionInterface $database,
        private ClockInterface $clock,
        private PaymentPluginUsesFixture $uses,
        private DocumentRepository $documents,
        private AttachedDocuments $attached,
        private SignedAgreementFixture $signedAgreements,
    ) {}

    /**
     * The events, from tomorrow on, and the agreement they ask: a class for everyone that is free for members
     * and asks no agreement; a class for everyone at a member's price of 160 and a nonmember's of 220 that
     * asks the agreement; and a free class of one seat, taken by another member.
     *
     * @return array{freeClass: Session, pricedClass: Session, fullClass: Session, placeAgreement: Document}
     *
     * @throws \LogicException When a part refuses what is made.
     */
    public function events(): array
    {
        $area = $this->areas->area('Area one');
        $other = $this->areas->area('Area two');
        $category = $this->categories->category('Sample category');
        $day = fn (int $days, int $hour): \DateTimeImmutable => \DateTimeImmutable::createFromInterface($this->clock->now())
            ->setTimezone(new \DateTimeZone('UTC'))->setTime($hour, 0)->modify("+{$days} days");
        $placeAgreement = $this->database->transaction(fn (): Document => $this->agreementFixture->make('Liability release', "A sample release.\nYou take part at your own risk."));
        // The area of the class that asks the agreement lists it, so the class asks it (ACC-30, AGR-4).
        $this->signedAgreements->requireOn((new Area)->newQuery()->whereKey($other->key)->firstOrFail(), $placeAgreement);
        $free = $this->getDetails($this->programs->withTwoPrices(0, 4000, 0, 8));
        $priced = $this->getDetails($this->programs->withTwoPrices(16000, 22000, 0, 8));
        $one = $this->getDetails($this->programs->withTwoPrices(0, 0, 0, 1));
        $full = $this->sessions->event('Class of one seat', [$category], SessionFixture::area($other), $day(3, 18), ['programId' => $one->id]);
        $this->registrations->registered($full, $this->signIns->withoutPassword()['person']);

        return [
            'freeClass' => $this->sessions->event('Free sample class', [$category], SessionFixture::area($area), $day(1, 18), ['programId' => $free->id]),
            'pricedClass' => $this->sessions->event('Priced sample class', [$category], SessionFixture::area($other), $day(2, 18), ['programId' => $priced->id]),
            'fullClass' => $full,
            'placeAgreement' => $placeAgreement,
        ];
    }

    /**
     * A class whose program carries an agreement and a handout, for the spec programAgreement: from tomorrow at
     * 18:00, free for everyone and asking no agreement, in an area and a category of its own, of a program that
     * carries, in this order, the agreement "{word} safety rules", which its classes ask to be signed, and
     * the handout "{word} handout", for members in good standing.
     *
     * @param  string  $word  The caller's own word, which names everything made.
     * @return array{event: Session, agreement: Document, handout: Document}
     *
     * @throws \LogicException When a part refuses what is made.
     */
    public function programAgreementClass(string $word): array
    {
        $area = $this->areas->area("{$word} area");
        $category = $this->categories->category("{$word} classes");
        $nothing = $this->sessions->money(0);
        $program = $this->programs->program(new NewProgram("{$word} program", 'A sample class.', [new PricingLevelInput(null, null, null, $nothing, $nothing, null, null)], 7200, 8, [], ProgramType::ClassProgram));
        [$agreement, $handout] = $this->database->transaction(function () use ($word, $program): array {
            $agreement = $this->agreementFixture->make("{$word} safety rules", "I will follow the sample safety rules.\n");
            $handout = $this->documents->create(new DocumentWriting("{$word} handout", "# What we cover\n\nThe sample machine and how to stop it.\n"), new PeopleSetChoice(PeopleSetKey::GoodStanding), false, ActedBy::system());
            if ($handout instanceof Refusal || $this->attached->setOnProgram($program, [$agreement, $handout]) instanceof Refusal) {
                throw new \LogicException('The program\'s documents were refused.');
            }

            return [$agreement, $handout];
        });
        $start = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->setTime(18, 0)->modify('+1 days');

        return [
            'event' => $this->sessions->event("{$word} class", [$category], SessionFixture::area($area), $start, ['programId' => $this->getDetails($program)->id]),
            'agreement' => $agreement,
            'handout' => $handout,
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
        $handed = $plugin === null ? null : $this->registry->paymentPlugin($plugin);
        if ($plugin === null || ! $handed instanceof GuardedPaymentPlugin) {
            return false;
        }
        $reference = 'screens-card-'.$person->public_id;
        $nothing = $this->sessions->money(0);
        $start = $handed->createCheckout(new PaymentCheckoutRequest($reference, 'key-'.$reference, $nothing, true, 'A saved card'));
        if (! $start instanceof PaymentCheckout) {
            return false;
        }
        $outcome = $handed->completeCheckout(new PaymentCheckoutCompletion($reference, 'key-'.$reference, $nothing, true, 'A saved card', ['checkout' => $start->providerReference, 'testOutcome' => 'succeeded'], $start->providerReference));
        if (! $outcome instanceof PaymentCheckoutResult || $outcome->savedMethod === null) {
            return false;
        }

        return ! $this->methods->save($person, $plugin, $outcome->savedMethod) instanceof Refusal;
    }

    /**
     * The development payment plugin, in use: put in use where it is not, with a yes in every column of the
     * payment settings; null where it is not on this machine.
     */
    private function plugin(): ?InstalledPlugin
    {
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->manifest->capability !== Capability::PaymentInterface || $plugin->manifest->name !== self::PLUGIN) {
                continue;
            }
            $inUse = $plugin->state === PluginState::InUse ? $plugin : $this->database->transaction(fn (): InstalledPlugin|Refusal => $this->administration->changeState($plugin, PluginState::InUse));
            if (! $inUse instanceof InstalledPlugin) {
                return null;
            }
            $this->uses->giveEveryYes($inUse);

            return $inUse;
        }

        return null;
    }

    /**
     * A program's facts, as the events part reads them.
     *
     * @param  Program  $program  The program.
     *
     * @throws \LogicException When the program is not on record.
     */
    private function getDetails(Program $program): ProgramDetails
    {
        return $this->programsPart->find($program->public_id) ?? throw new \LogicException('The sample program is not on record.');
    }
}

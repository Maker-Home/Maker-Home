<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Models\Programs\Program;
use App\Services\Programs\Programs;
use App\Services\Purchases\PurchasePlacing;
use App\Services\Registrations\RegistrationLinks;
use App\Services\Registrations\RegistrationReader;
use App\Services\Registrations\SessionPurchases;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\Refusal;
use App\Support\Registrations\SessionPurchaseAsk;
use App\Support\Sessions\ProgramDetails;
use Psr\Clock\ClockInterface;

/**
 * What the browser specs of the pages a nonmember's confirmation leads to build on
 * (docs/codingStandards.md, Browser tests; docs/design.md EVT-4, EVT-7, SEC-32): a registration a
 * nonmember made by buying a seat, with the two links its confirmation carries.
 *
 * Every call makes an area, a category, a program, a session and an address of its own, so what one spec
 * makes never meets what another made. Each is made through the parts' own services, the purchase as the
 * panel opens it and completed with nothing to pay as its press completes it. The caller sets who is
 * acting, as with {@see SessionFixture}.
 */
final readonly class NonmemberRegisterScreensFixture
{
    /** The address of the caller the purchase is opened from, one set aside for examples. */
    private const string CALLER_ADDRESS = '198.51.100.20';

    /**
     * @param  AreaFixture  $areas  The area.
     * @param  CategoryFixture  $categories  The category.
     * @param  ProgramFixture  $programs  The program's shape.
     * @param  Programs  $programsPart  Answers a program's facts.
     * @param  SessionFixture  $sessions  The session.
     * @param  SessionPurchases  $purchases  Opens the purchase of a seat.
     * @param  PurchasePlacing  $placing  Completes it with nothing to pay.
     * @param  RegistrationReader  $registrations  The registration it made.
     * @param  RegistrationLinks  $links  The two links, as the confirmation's worker makes them.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  RandomSource  $random  The tail of the address typed.
     * @param  ClockInterface  $clock  Now, from which the session is placed.
     */
    public function __construct(
        private AreaFixture $areas,
        private CategoryFixture $categories,
        private ProgramFixture $programs,
        private Programs $programsPart,
        private SessionFixture $sessions,
        private SessionPurchases $purchases,
        private PurchasePlacing $placing,
        private RegistrationReader $registrations,
        private RegistrationLinks $links,
        private FrontendHome $frontendHome,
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
     * @throws \LogicException When a part refuses what is made, or no first-party frontend is registered.
     */
    public function confirmationLinks(): array
    {
        $start = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->setTime(18, 0)->modify('+3 days');
        $program = $this->getDetails($this->programs->withTwoPrices(0, 0, 0, 8));
        $session = $this->sessions->event('Free class for anyone', [$this->categories->category()], SessionFixture::area($this->areas->area()), $start, ['programId' => $program->id]);
        $email = 'visitor-'.bin2hex($this->random->bytes(4)).'@example.org';
        $started = $this->purchases->start(new SessionPurchaseAsk($session, null, true, [], 'Sample Visitor', $email, null, [], self::CALLER_ADDRESS));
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
     * @throws \LogicException Where no link was made, as where no first-party frontend is registered.
     */
    private function path(?string $link): string
    {
        $frontend = FrontendLinks::of($this->frontendHome)->base();
        if ($link === null || $frontend === '' || ! str_starts_with($link, $frontend)) {
            throw new \LogicException('No link was made: the frontend\'s address is not set.');
        }

        return substr($link, strlen($frontend));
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

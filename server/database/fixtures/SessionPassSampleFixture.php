<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Services\Programs\Programs;
use App\Services\Registrations\RegistrationLinks;
use App\Services\Registrations\RegistrationReader;
use App\Services\Registrations\SessionPasses;
use App\Support\Registrations\SessionPassText;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;

/**
 * The sample session pass (docs/design.md EVT-33, SEC-36, D303): a sample nonmember, Greta Sample, registered
 * by the sample admin for a free class for anyone a week after the samples are first loaded, and given a
 * pass of a known text. `mh db load-samples` makes it.
 *
 * The text is this class's constant and is in the repository, so anyone who can reach the server can use
 * it: it is development's own, as the sample reader's codes are, and the service that issues a pass of a
 * given text refuses in production. Everything is made through the parts' services, in one transaction,
 * and where the pass is already there the sample is left as it is, so loading the samples twice makes it
 * once. The caller sets who is acting.
 */
final readonly class SessionPassSampleFixture
{
    /** The sample pass: a development value, and no secret. */
    public const string PASS = 'mhp_devSampleSessionPassForDevelopmentOnly00000';

    /** The sample nonmember the pass is for. */
    public const string PERSON = 'Greta Sample';

    /** How many days after the first load the sample class is held. */
    private const int DAYS_AHEAD = 7;

    /**
     * @param  ConnectionInterface  $database  The one transaction.
     * @param  SampleAdminFixture  $sampleAdmin  The admin who registers her.
     * @param  PersonFixture  $people  Makes her.
     * @param  AreaFixture  $areas  The session's area.
     * @param  CategoryFixture  $categories  Its category.
     * @param  ProgramFixture  $programs  Its program.
     * @param  Programs  $programsPart  The program's facts.
     * @param  SessionFixture  $sessions  The class.
     * @param  RegistrationFixture  $registrations  Registers her.
     * @param  RegistrationReader  $reader  The registration the pass is for.
     * @param  SessionPasses  $passes  Issues the pass.
     * @param  RegistrationLinks  $links  The page that shows it.
     * @param  ClockInterface  $clock  Now, from which the class is placed.
     */
    public function __construct(
        private ConnectionInterface $database,
        private SampleAdminFixture $sampleAdmin,
        private PersonFixture $people,
        private AreaFixture $areas,
        private CategoryFixture $categories,
        private ProgramFixture $programs,
        private Programs $programsPart,
        private SessionFixture $sessions,
        private RegistrationFixture $registrations,
        private RegistrationReader $reader,
        private SessionPasses $passes,
        private RegistrationLinks $links,
        private ClockInterface $clock,
    ) {}

    /**
     * Make the sample where it is not there yet, and say what there is: the pass, whose it is, and the
     * page that shows it, each time, and that anyone who can reach the server can use it.
     *
     * @return list<string> The lines to print.
     *
     * @throws \LogicException In production, or when a part refuses the sample.
     */
    public function sample(): array
    {
        $text = self::text();
        $registration = $this->database->transaction(function () use ($text): Registration {
            $pass = $this->passes->ofText($text);
            if ($pass !== null) {
                return $this->reader->byKey($pass->registration_id) ?? throw new \LogicException('The sample pass names a registration on file.');
            }
            $start = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->setTime(18, 0)->modify('+'.self::DAYS_AHEAD.' days');
            $program = $this->programs->withTwoPrices(0, 0, 0, 8);
            $session = $this->sessions->event('Sample class with a pass', [$this->categories->category()], SessionFixture::area($this->areas->area()), $start, ['programId' => $this->getDetails($program)]);
            $registration = $this->registrations->byAdmin($session, $this->people->person(name: self::PERSON), $this->sampleAdmin->sampleAdmin());
            $this->passes->issueKnown($registration, $text);

            return $registration;
        });
        $link = $this->links->passLink($registration, $text);

        return [
            'The sample session pass for '.self::PERSON.', a nonmember registered for a sample class: '.self::PASS,
            $link === null ? 'Its page has no address, since no first-party frontend is registered.' : "Its page: {$link}",
            'Anyone who can reach this server can use this pass, since its text is in the repository.',
        ];
    }

    /**
     * The sample pass's text.
     *
     * @throws \LogicException Where the constant is not the shape of a pass.
     */
    public static function text(): SessionPassText
    {
        return SessionPassText::parse(self::PASS) ?? throw new \LogicException('The sample pass has the shape of a pass.');
    }

    /**
     * The public id of a program, as the events part reads it.
     *
     * @param  Program  $program  The program.
     *
     * @throws \LogicException When the program is not on record.
     */
    private function getDetails(Program $program): string
    {
        return ($this->programsPart->find($program->public_id) ?? throw new \LogicException('The sample program is not on record.'))->id;
    }
}

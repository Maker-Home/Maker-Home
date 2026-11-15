<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Memberships\Memberships;
use App\Contracts\People\Suspensions;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyScreens;
use App\Services\Memberships\MembershipDays;
use App\Services\PrintedCodes\PrintedCodes;
use App\Support\IntegrationKeys\KeyScreen;
use App\Support\IntegrationKeys\KeyText;
use App\Support\Memberships\MembershipFacts;
use App\Support\Memberships\NewMembership;
use App\Support\PrintedCodes\PrintedCodeText;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * The samples a reader on a bench needs (docs/design.md ACC-4, ACC-8, D209): an integration key that may
 * ask the access check, and one sample person in each standing the check answers for a person, each with
 * one printed code of a known text, and one more code that is revoked. `mh db load-samples` makes them.
 *
 * The key is named Sample reader and holds `access.check.start`, made by the sample admin
 * ({@see SampleAdminFixture}), whose role gives it, and is not marked as expected to call, so a machine
 * with no reader announces no quiet key. When it is made it is given the words it shows while it waits,
 * once, so words an admin changes later are kept. Each person stays in their standing for years, whatever the day:
 * a member in good standing is paid for years ahead, one in grace is under a plan whose grace lasts
 * years, a lapsed or a paused one stays so until someone acts, and one whose joining is not finished
 * holds a membership with nothing paid. The texts are this class's constants and are in the repository,
 * so anyone who can reach the server can use them: they are development's own, as the development
 * frontend's key is, and the services that take a given text refuse in production.
 *
 * Everything is made through the services, in one transaction, and a sample whose code or key is already
 * there is left as it is, so loading the samples twice makes the set once. The caller sets who is acting.
 */
final readonly class AccessBenchFixture
{
    /** The sample reader's integration key: a development value, and no secret. */
    public const string KEY = 'mhk_devBenchRead_sampleReaderKeyForDevelopmentUse';

    /** The name the sample reader's key is given. */
    public const string KEY_NAME = 'Sample reader';

    /** The code of a member in good standing. */
    public const string GOOD_STANDING = 'mhc_devSampleGoodStandingCodeForDevelopmentOnly';

    /** The code of a member whose payment is overdue, inside the grace period. */
    public const string IN_GRACE = 'mhc_devSampleInGraceCodeForDevelopmentOnly00000';

    /** The code of a suspended person, whose membership is in good standing. */
    public const string SUSPENDED = 'mhc_devSampleSuspendedCodeForDevelopmentOnly000';

    /** The code of a person with no membership. */
    public const string NO_MEMBERSHIP = 'mhc_devSampleNoMembershipCodeForDevelopmentOnly';

    /** The code of a person whose joining is not finished. */
    public const string NOT_JOINED_YET = 'mhc_devSampleNotJoinedYetCodeForDevelopmentOnly';

    /** The code of a member past the grace period. */
    public const string LAPSED = 'mhc_devSampleLapsedCodeForDevelopmentOnly000000';

    /** The code of a member who paused. */
    public const string PAUSED = 'mhc_devSamplePausedCodeForDevelopmentOnly000000';

    /** A code of the member in good standing that was revoked, which works for nobody. */
    public const string REVOKED = 'mhc_devSampleRevokedCodeForDevelopmentOnly00000';

    /** Each sample person's code, with their name and their standing in words, in the order they are made. */
    public const array PEOPLE = [
        self::GOOD_STANDING => ['Ansel Sample', 'a member in good standing'],
        self::IN_GRACE => ['Bruno Sample', 'a member whose payment is overdue, inside the grace period'],
        self::SUSPENDED => ['Celia Sample', 'a suspended person'],
        self::NO_MEMBERSHIP => ['Dario Sample', 'a person with no membership'],
        self::NOT_JOINED_YET => ['Emmet Sample', 'a person whose joining is not finished'],
        self::LAPSED => ['Freya Sample', 'a member past the grace period'],
        self::PAUSED => ['Gideon Sample', 'a member who paused'],
    ];

    /**
     * The values the sample reader's key is told to show while it waits, in this order: the
     * organization's words as an admin would type them.
     */
    public const array SCREEN_VALUES = ['heading' => 'Welcome', 'place' => 'Sample place', 'link' => 'https://example.org', 'note' => 'Scan your code here'];

    /** The layout the sample reader's key is told to show. */
    public const string SCREEN_LAYOUT = 'welcome';

    /** The label every sample code is given. */
    public const string LABEL = 'Sample tag';

    /** How long a sample member is paid ahead, and how long a sample plan's grace lasts, in days: years. */
    private const int YEARS_IN_DAYS = 3650;

    /**
     * @param  ConnectionInterface  $database  The one transaction.
     * @param  IntegrationKeyService  $keys  Makes the key.
     * @param  KeyScreens  $screens  Gives the key, when it is made, the words it shows while it waits.
     * @param  SampleAdminFixture  $sampleAdmin  The key's maker, who suspends and pauses.
     * @param  PersonFixture  $people  Makes the people.
     * @param  MembershipFixture  $plans  Makes the plans.
     * @param  Memberships  $memberships  Opens the memberships and records their spans and pauses.
     * @param  Suspensions  $suspensions  Suspends a person.
     * @param  PrintedCodes  $codes  Makes and revokes the codes.
     * @param  MembershipDays  $days  Today.
     */
    public function __construct(
        private ConnectionInterface $database,
        private IntegrationKeyService $keys,
        private KeyScreens $screens,
        private SampleAdminFixture $sampleAdmin,
        private PersonFixture $people,
        private MembershipFixture $plans,
        private Memberships $memberships,
        private Suspensions $suspensions,
        private PrintedCodes $codes,
        private MembershipDays $days,
    ) {}

    /**
     * Make what is not there yet, and say what there is: the key and each code with its label, each
     * time, and that anyone who can reach the server can use them.
     *
     * @return list<string> The lines to print.
     *
     * @throws \LogicException In production, or when a service refuses a sample.
     */
    public function bench(): array
    {
        $this->database->transaction(function (): void {
            $admin = $this->sampleAdmin->sampleAdmin();
            if ($this->keys->liveKeyOf(self::KEY) === null) {
                $madeKey = $this->keys->makeKnown(self::text(self::KEY), self::KEY_NAME, [Permission::AccessCheckStart], $admin->publicId());
                self::accepted($this->screens->set($madeKey->key, new KeyScreen(self::SCREEN_LAYOUT, self::SCREEN_VALUES)));
            }
            $made = array_filter(array_keys(self::PEOPLE), fn (string $code): bool => $this->codes->ofText(self::code($code)) === null);
            $plan = null;
            foreach ($made as $code) {
                $plan ??= $this->plans->plan(graceDays: self::YEARS_IN_DAYS);
                $person = $this->people->person(name: self::PEOPLE[$code][0]);
                $this->stand($code, $person, $admin, $plan);
                $this->codes->makeKnown($person, self::LABEL, self::code($code));
                if ($code === self::GOOD_STANDING && $this->codes->ofText(self::code(self::REVOKED)) === null) {
                    $this->codes->revoke($this->codes->makeKnown($person, self::LABEL, self::code(self::REVOKED))->code);
                }
            }
        });

        return $this->lines();
    }

    /**
     * Put a sample person in the standing their code is for.
     *
     * @param  string  $code  The code, which says the standing.
     * @param  Person  $person  The person.
     * @param  Person  $admin  The sample admin, who suspends and pauses.
     * @param  Plan  $plan  The plan whose grace lasts years.
     */
    private function stand(string $code, Person $person, Person $admin, Plan $plan): void
    {
        match ($code) {
            self::GOOD_STANDING => $this->paid($person, $plan, -10, self::YEARS_IN_DAYS),
            self::IN_GRACE => $this->paid($person, $plan, -40, -10),
            self::SUSPENDED => $this->suspend($person, $admin, $plan),
            self::NOT_JOINED_YET => self::accepted($this->memberships->open(new NewMembership($person, $plan))),
            self::LAPSED => $this->paid($person, $this->plans->plan(), -60, -30),
            self::PAUSED => self::accepted($this->memberships->pause($this->paid($person, $plan, -10, self::YEARS_IN_DAYS), $this->day(-2), null, 'Sample pause.', $admin)),
            default => null,
        };
    }

    /**
     * Suspend a person in good standing, until lifted.
     *
     * @param  Person  $person  The person.
     * @param  Person  $admin  Who suspends them.
     * @param  Plan  $plan  The plan they are paid on.
     */
    private function suspend(Person $person, Person $admin, Plan $plan): void
    {
        $this->paid($person, $plan, -10, self::YEARS_IN_DAYS);
        self::accepted($this->suspensions->suspend($person, 'Sample suspension.', $admin));
    }

    /**
     * A membership of one person with one paid span, from and to days counted from today.
     *
     * @param  Person  $holder  Who holds it.
     * @param  Plan  $plan  The plan.
     * @param  int  $from  The span's first day, in days from today.
     * @param  int  $through  Its last paid day, in days from today.
     */
    private function paid(Person $holder, Plan $plan, int $from, int $through): Membership
    {
        $membership = self::accepted($this->memberships->open(new NewMembership($holder, $plan)));
        self::accepted($this->memberships->recordPeriod($membership, $this->day($from), $this->day($through), MembershipWriter::Payment));

        return $membership;
    }

    /**
     * A day some days from today, `Y-m-d`; a negative count goes back.
     *
     * @param  int  $days  How many days on.
     */
    private function day(int $days): string
    {
        return MembershipFacts::addDays($this->days->today(), $days);
    }

    /**
     * What the command prints: the key, each code with its label and its person, and the warning.
     *
     * @return list<string>
     */
    private function lines(): array
    {
        $lines = ['The sample reader\'s key, '.self::KEY_NAME.', may check access: '.self::KEY];
        foreach (self::PEOPLE as $code => [$name, $standing]) {
            $lines[] = self::LABEL." for {$name}, {$standing}: {$code}";
        }
        $lines[] = self::LABEL.' for '.self::PEOPLE[self::GOOD_STANDING][0].', revoked, so it works for nobody: '.self::REVOKED;
        $lines[] = 'Anyone who can reach this server can use this key and these codes, since their texts are in the repository.';

        return $lines;
    }

    /**
     * A sample key's text.
     *
     * @param  string  $text  One of this class's key texts.
     *
     * @throws \LogicException When it is not the shape of a key.
     */
    private static function text(#[\SensitiveParameter] string $text): KeyText
    {
        return self::accepted(KeyText::parse($text));
    }

    /**
     * A sample code's text.
     *
     * @param  string  $text  One of this class's code texts.
     *
     * @throws \LogicException When it is not the shape of a code.
     */
    private static function code(#[\SensitiveParameter] string $text): PrintedCodeText
    {
        return self::accepted(PrintedCodeText::parse($text));
    }

    /**
     * Stop at a refusal, or at nothing, that a sample should never meet.
     *
     * @template TAnswer of object
     *
     * @param  TAnswer|Refusal|null  $answer  What a service answered.
     * @return TAnswer
     *
     * @throws \LogicException When it refused, or there was nothing.
     */
    private static function accepted(?object $answer): object
    {
        if ($answer instanceof Refusal) {
            throw new \LogicException("A bench sample was refused: {$answer->devMessage}");
        }
        if ($answer === null) {
            throw new \LogicException('A bench sample\'s text is not of its shape.');
        }

        return $answer;
    }
}

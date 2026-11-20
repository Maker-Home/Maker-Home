<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Agreements\Agreements;
use App\Contracts\Memberships\Memberships;
use App\Contracts\People\Guardianships;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\Suspensions;
use App\Contracts\SettingsReader;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\HardwareLayout;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Certifications\GrantMethod;
use App\Enums\EventGround\AgeLine;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Access\PlaceAgeLines;
use App\Services\AccessCards\AccessCards;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Areas\Areas;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Memberships\MembershipDays;
use App\Services\PrintedCodes\PrintedCodes;
use App\Services\Registrations\RegistrationChecks;
use App\Services\Tools\Tools;
use App\Support\AccessCards\AccessCardNumber;
use App\Support\ActedBy;
use App\Support\Agreements\SignatureToRecord;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Hardware\Screen;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\IntegrationKeys\KeyText;
use App\Support\Memberships\MembershipFacts;
use App\Support\Memberships\NewMembership;
use App\Support\People\PostalAddress;
use App\Support\PrintedCodes\PrintedCodeText;
use App\Support\Refusal;
use Database\Fixtures\Samples\CertificationSamples;
use Database\Fixtures\Samples\SampleIdentityChecks;
use Database\Fixtures\Samples\SampleSetWords;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;

/**
 * The samples a reader on a bench needs (docs/design.md ACC-4, ACC-8, D209, D38): a reader, which is
 * hardware with a key of a known text, and one sample person in each standing the check answers for a
 * person, each with one printed code of a known text, and one more code that is revoked, and each with
 * one access card of a known number ({@see CARDS}). `mh db load-samples` makes them. The bench reader
 * reads every type of credential, the access card included, so the reader's team can try the sample cards
 * as well as the codes; it is given them as it is added, so what an admin sets later is kept. Every other
 * reader starts from the codes alone.
 *
 * The reader is named Sample reader, added by the sample admin ({@see SampleAdminFixture}), and its key
 * holds the reader's shape, `access.check.start`, and is not marked as expected to call, so a machine with
 * no reader announces no quiet key. When it is added it is given the words it shows while it waits, once,
 * so words an admin changes later are kept. The building's network is set to every private and loopback
 * range ({@see BUILDING_NETWORK}), where it lists nothing yet, so the bench reader is answered on the
 * development site, by the address of this machine or of the containers' own network; a list someone
 * set is kept. A database whose sample key was made before readers were
 * hardware had the key made a reader by its upgrade, so the key is found and left as it is.
 *
 * The key's short id is never given again, so where an admin revoked the reader's key, or retired the
 * reader, it was done on purpose, often to set a real reader up by its own set-up code: the reader is left
 * exactly as it is, no key is made, no set-up code is started, and the lines say so.
 *
 * Each person stays in their standing for years, whatever the day:
 * a member in good standing is paid for years ahead, one in grace is under a plan whose grace lasts
 * years, a lapsed one stays so until someone acts, and one whose joining is not finished
 * holds a membership with nothing paid. The texts are this class's constants and are in the repository,
 * so anyone who can reach the server can use them: they are development's own, as the development
 * frontend's key is, and the services that take a given text refuse in production.
 *
 * Where the sample set's orientation is there, each sample person who does not hold it is granted it, at
 * each load, since the sample building marks it as required ({@see CertificationSamples}), their ID check
 * recorded first by the sample admin where the orientation requires one ({@see SampleIdentityChecks}). In
 * the same way, where a waiver is named, each sample person not current in it signs it at each load, since
 * every door asks it (AGR-4): the member under 16 with their guardian, both parts (AGR-8).
 *
 * The member under 16 is made at {@see UNDER_16_AGE} with the member in good standing tied as their
 * guardian, and the sample building is given the line with a guardian for the band that starts at 0 where it
 * has no line of its own, so the bench reader refuses them until their guardian scans, and lets them in
 * after (AGE-4, AGE-5). They turn 16 a year after they are made, and the reader then lets them in alone.
 *
 * Everything is made through the services, in one transaction, and a sample whose code or key is already
 * there is left as it is, so loading the samples twice makes the set once. The caller sets who is acting.
 */
final readonly class AccessBenchFixture
{
    /** The sample reader's integration key: a development value, and no secret. */
    public const string KEY = 'mhk_devBenchRead_sampleReaderKeyForDevelopmentUse';

    /** The short id of the sample reader's key, as its text carries it. */
    private const string KEY_SHORT_ID = 'devBenchRead';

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

    /**
     * The code of a member in good standing aged 15, whose guardian on record is the member in good standing,
     * and who has signed the waiver with them.
     */
    public const string UNDER_16 = 'mhc_devSampleUnder16CodeForDevelopmentOnly00000';

    /** The age the member under 16 is made at. */
    public const int UNDER_16_AGE = 15;

    /** A code of the member in good standing that was revoked, which works for nobody. */
    public const string REVOKED = 'mhc_devSampleRevokedCodeForDevelopmentOnly00000';

    /**
     * The number of each sample person's access card, by the code of the same person: development's own
     * numbers, in the repository, which only a development environment assigns.
     */
    public const array CARDS = [
        self::GOOD_STANDING => '0000510001',
        self::IN_GRACE => '0000510002',
        self::SUSPENDED => '0000510003',
        self::NO_MEMBERSHIP => '0000510004',
        self::NOT_JOINED_YET => '0000510005',
        self::LAPSED => '0000510006',
    ];

    /** The name every sample card is given. */
    public const string CARD_NAME = 'Sample card';

    /** Each sample person's code, with their name and their standing in words, in the order they are made. */
    public const array PEOPLE = [
        self::GOOD_STANDING => ['Ansel Sample', 'a member in good standing'],
        self::IN_GRACE => ['Bruno Sample', 'a member whose payment is overdue, inside the grace period'],
        self::SUSPENDED => ['Celia Sample', 'a suspended person'],
        self::NO_MEMBERSHIP => ['Dario Sample', 'a person with no membership'],
        self::NOT_JOINED_YET => ['Emmet Sample', 'a person whose joining is not finished'],
        self::LAPSED => ['Freya Sample', 'a member past the grace period'],
        self::UNDER_16 => ['Gemma Sample', 'a member aged 15, whose guardian is Ansel Sample'],
    ];

    /**
     * The values the sample reader's key is told to show while it waits, in this order: the
     * organization's words as an admin would type them.
     */
    public const array SCREEN_VALUES = ['heading' => 'Welcome', 'place' => 'Sample place', 'link' => 'https://example.org', 'note' => 'Scan your code here'];

    /** The name of the sample wall display. */
    public const string WALL_DISPLAY_NAME = 'Sample wall display';

    /** The name of the sample check-in tablet. */
    public const string TABLET_NAME = 'Sample check-in tablet';

    /** The layout the sample reader's key is told to show. */
    public const string SCREEN_LAYOUT = 'welcome';

    /**
     * The building's network of a development site: loopback and every private range, of both versions.
     */
    public const array BUILDING_NETWORK = ['127.0.0.0/8', '::1', '192.0.2.1/8', '192.0.2.1/12', '192.0.2.1/16', 'fc00::/7'];

    /** The sample site, the one area at the top, which every other sample area is inside. */
    public const string SITE = SampleSetWords::SITE;

    /** The sample building, inside the site, where the bench reader is placed. */
    public const string READER_AREA = SampleSetWords::BUILDING;

    /**
     * The sample areas inside the building, each with the areas inside it and each of those with its
     * tools.
     *
     * @var array<string, array<string, list<string>>>
     */
    public const array PLACES = [
        'Classroom' => [],
        'Wood shop' => [
            'Wood room' => ['Table saw', 'Bandsaw', 'Jointer', 'Planer'],
        ],
        'Welding shop' => [
            'Welding bay' => ['MIG welder', 'Plasma cutter', 'Metal lathe'],
        ],
        'Electronics lab' => [
            'Electronics bench' => ['Soldering station', 'Oscilloscope bench', '3D printer'],
        ],
        'Textiles' => [
            'Sewing room' => ['Sewing machine', 'Embroidery machine'],
        ],
    ];

    /** The note of each sample person's orientation. */
    private const string ORIENTED = 'Walked through the building at the bench.';

    /** The label every sample code is given. */
    public const string LABEL = 'Sample tag';

    /** How long a sample member is paid ahead, and how long a sample plan's grace lasts, in days: years. */
    private const int YEARS_IN_DAYS = 3650;

    /**
     * @param  ConnectionInterface  $database  The one transaction.
     * @param  IntegrationKeyService  $keys  Makes the key.
     * @param  HardwareService  $hardware  Adds the reader with its key, and gives it, when it is added,
     *                                     the words it shows while it waits.
     * @param  SampleAdminFixture  $sampleAdmin  The key's maker, who suspends.
     * @param  PersonFixture  $people  Makes the people.
     * @param  MembershipFixture  $plans  Makes the plans.
     * @param  Memberships  $memberships  Opens the memberships and records their spans.
     * @param  Suspensions  $suspensions  Suspends a person.
     * @param  PrintedCodes  $codes  Makes and revokes the codes.
     * @param  MembershipDays  $days  Today.
     * @param  SettingsReader  $settings  Whether the building's network lists anything yet.
     * @param  SettingFixture  $setting  Sets the building's network.
     * @param  Areas  $areas  Makes the sample areas.
     * @param  Tools  $tools  Makes the sample tools.
     * @param  AccessCards  $cards  Assigns the sample cards.
     * @param  PersonRecords  $records  Finds the person a sample code is of.
     * @param  ClockInterface  $clock  The moment a sample code is looked up at.
     * @param  RuntimeEnvironment  $environment  Where this runs, since production assigns no sample card.
     * @param  Certifications  $certifications  Finds the sample orientation.
     * @param  CertificationHoldings  $holdings  Grants it.
     * @param  SampleIdentityChecks  $identityChecks  Records a person's ID check before it is granted.
     * @param  Guardianships  $guardianships  Ties the member under 16 to their guardian.
     * @param  RegistrationChecks  $waivers  Which agreement is the waiver.
     * @param  Agreements  $agreements  Whether a sample person is current in it.
     * @param  AgreementDocuments  $agreementBook  Its current version.
     * @param  AgreementSignatures  $signatures  Records their signatures.
     * @param  PlaceAgeLines  $ageLines  Gives the building its line, and reads its own.
     */
    public function __construct(
        private ConnectionInterface $database,
        private IntegrationKeyService $keys,
        private HardwareService $hardware,
        private SampleAdminFixture $sampleAdmin,
        private PersonFixture $people,
        private MembershipFixture $plans,
        private Memberships $memberships,
        private Suspensions $suspensions,
        private PrintedCodes $codes,
        private MembershipDays $days,
        private SettingsReader $settings,
        private SettingFixture $setting,
        private Areas $areas,
        private Tools $tools,
        private AccessCards $cards,
        private PersonRecords $records,
        private ClockInterface $clock,
        private RuntimeEnvironment $environment,
        private Certifications $certifications,
        private CertificationHoldings $holdings,
        private SampleIdentityChecks $identityChecks,
        private Guardianships $guardianships,
        private RegistrationChecks $waivers,
        private Agreements $agreements,
        private AgreementDocuments $agreementBook,
        private AgreementSignatures $signatures,
        private PlaceAgeLines $ageLines,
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
            if ($this->keys->withShortId(self::KEY_SHORT_ID) === null) {
                $reader = $this->hardware->addKnown(self::KEY_NAME, HardwareType::Reader, self::text(self::KEY), $admin, AccessCredentialType::cases());
                self::accepted($this->hardware->setScreen($reader->hardware, new Screen(self::SCREEN_LAYOUT, self::SCREEN_VALUES)));
            }
            $this->places();
            $this->buildingLine();
            $this->placeReader();
            $this->wallDisplay($admin);
            $this->checkInTablet($admin);
            if ($this->settings->structured(IntegrationKeySettings::BUILDING_NETWORK_RANGES) === []) {
                $this->setting->set(IntegrationKeySettings::BUILDING_NETWORK_RANGES, self::BUILDING_NETWORK);
            }
            $made = array_filter(array_keys(self::PEOPLE), fn (string $code): bool => $this->codes->ofText(self::code($code)) === null);
            $plan = null;
            foreach ($made as $code) {
                $plan ??= $this->plans->plan(graceDays: self::YEARS_IN_DAYS);
                $person = $this->people->person(age: $code === self::UNDER_16 ? self::UNDER_16_AGE : 34, name: self::PEOPLE[$code][0]);
                if ($code === self::UNDER_16) {
                    $this->tieGuardian($person);
                }
                $this->stand($code, $person, $admin, $plan);
                $this->codes->makeKnown($person, self::LABEL, self::code($code));
                if ($code === self::GOOD_STANDING && $this->codes->ofText(self::code(self::REVOKED)) === null) {
                    $this->codes->revoke($this->codes->makeKnown($person, self::LABEL, self::code(self::REVOKED))->code);
                }
            }
            $this->cards();
            foreach (array_keys(self::PEOPLE) as $code) {
                $holder = $this->codes->holderAt($code, $this->days->now());
                $person = $holder === null ? null : $this->records->find($holder->value);
                if ($person !== null) {
                    $this->orient($person, $admin);
                    $this->signWaiver($person);
                }
            }
        });

        return $this->lines();
    }

    /**
     * Assign each sample person their card where it is not assigned yet, a person found by their code, so
     * a set loaded before the cards gains them.
     *
     * @throws \LogicException In production, where no card of a number in the repository is assigned, or
     *                         when a sample is refused.
     */
    private function cards(): void
    {
        if ($this->environment->isProduction()) {
            throw new \LogicException('The sample access cards are assigned only in development and in a test run.');
        }
        foreach (self::CARDS as $code => $text) {
            $number = self::accepted(AccessCardNumber::parse($text));
            if ($this->cards->assignedOf($number) !== null) {
                continue;
            }
            $holder = self::accepted($this->codes->holderAt($code, $this->clock->now()));
            $person = self::accepted($this->records->find($holder->value));
            self::accepted($this->cards->assign($person, $number, self::CARD_NAME, null, ActedBy::system()));
        }
    }

    /**
     * Make the sample site with its address, the building inside it, the areas inside that and their
     * tools where the first sample area is not there yet. The sample set's certifications are managed from
     * these areas, so it makes them too where it loads first.
     */
    public function places(): void
    {
        if ($this->areas->named(array_keys(self::PLACES)[1]) !== null) {
            return;
        }
        $site = self::accepted($this->areas->create(self::SITE, null, self::siteAddress()));
        $building = self::accepted($this->areas->create(self::READER_AREA, $site, null));
        foreach (self::PLACES as $areaName => $inside) {
            $area = self::accepted($this->areas->create($areaName, $building, null));
            foreach ($inside as $innerName => $tools) {
                $inner = self::accepted($this->areas->create($innerName, $area, null));
                foreach ($tools as $toolName) {
                    $this->tools->create($toolName, $inner);
                }
            }
        }
    }

    /**
     * Grant a sample person the sample set's orientation, where it is there and they do not hold it, so
     * that the building, which marks it as required, lets in whoever their standing lets in (MEM-5).
     *
     * @param  Person  $person  The person.
     * @param  Person  $admin  The sample admin, who grants it.
     */
    private function orient(Person $person, Person $admin): void
    {
        $name = CertificationSamples::CERTIFICATIONS['orientation'][0];
        $found = $this->certifications->named($name);
        $orientation = $found === null ? null : $this->certifications->inUseForUpdate($found->public_id);
        if ($orientation !== null && $this->holdings->countingOf($person, [$orientation->id]) === []) {
            $this->identityChecks->before($person, [$orientation], $admin);
        }
        $holding = $orientation === null ? null : $this->holdings->grant($person, $orientation, GrantMethod::Hand, ActedBy::person($admin), self::ORIENTED);
        if ($holding instanceof Refusal && $holding->code !== RefusalCode::CertificationHeld) {
            self::accepted($holding);
        }
    }

    /**
     * Tie the member under 16 to the member in good standing as their guardian.
     *
     * @param  Person  $child  The member under 16.
     *
     * @throws \LogicException When the member in good standing is not there, or the tie is refused.
     */
    private function tieGuardian(Person $child): void
    {
        $holder = self::accepted($this->codes->holderAt(self::GOOD_STANDING, $this->clock->now()));
        $guardian = self::accepted($this->records->find($holder->value));
        $tied = $this->guardianships->add($guardian, $child);
        if ($tied instanceof Refusal) {
            self::accepted($tied);
        }
    }

    /**
     * Sign the waiver that is named for a sample person not current in it, with every guardian of theirs on
     * record beside a person under 18; nothing where no waiver is named. The caller's transaction is open.
     *
     * @param  Person  $person  The person.
     */
    public function signWaiver(Person $person): void
    {
        $waiver = $this->waivers->waiverAgreement();
        if ($waiver === null || $this->agreements->isCurrent($person, $waiver, $this->days->now())) {
            return;
        }
        $version = $this->agreementBook->currentVersions([$waiver])[$waiver->id];
        foreach ($this->guardianships->guardiansOf($person) as $guardian) {
            self::accepted($this->signatures->record(new SignatureToRecord($version, $person, $guardian->display_name, AgreementSigningPlace::Joining, $guardian)));
        }
        self::accepted($this->signatures->record(new SignatureToRecord($version, $person, $person->display_name, AgreementSigningPlace::Joining)));
    }

    /**
     * Give the sample building the line with a guardian for the youngest band, where it has no line of its
     * own, so a member under 16 comes in at the bench reader only while their guardian is there.
     */
    private function buildingLine(): void
    {
        $building = $this->areas->named(self::READER_AREA);
        if ($building === null) {
            return;
        }
        foreach ($this->ageLines->inForceAt($building) as $line) {
            if ($line->own !== AgeLine::Alone) {
                return;
            }
        }
        self::accepted($this->ageLines->setForArea($building, [['fromAge' => 0, 'line' => AgeLine::WithGuardian]]));
    }

    /**
     * Place the bench reader at the building, its way in, where it is placed nowhere yet.
     */
    private function placeReader(): void
    {
        $key = $this->keys->liveKeyOf(self::KEY);
        $reader = $key === null ? null : $this->hardware->ofKey($key);
        $building = $this->areas->named(self::READER_AREA);
        if ($reader !== null && $building !== null && $reader->tool_id === null && $reader->area_id === null) {
            self::accepted($this->hardware->setLocation($reader, self::accepted($this->areas->inUseForUpdate($building->public_id))));
        }
    }

    /**
     * Add the sample wall display, located at the sample site, the area at the top, showing who's here,
     * and not set up, where it is not there yet: a wall display is set up on its own device, with a code
     * an admin makes for it then (HW-14).
     *
     * @param  Person  $admin  The sample admin, who adds it.
     */
    private function wallDisplay(Person $admin): void
    {
        $site = $this->areas->named(self::SITE);
        if ($site === null || (new Hardware)->newQuery()->where('type', HardwareType::WallDisplay->value)->where('name', self::WALL_DISPLAY_NAME)->exists()) {
            return;
        }
        $added = self::accepted($this->hardware->add(self::WALL_DISPLAY_NAME, HardwareType::WallDisplay, ActedBy::person($admin), self::accepted($this->areas->inUseForUpdate($site->public_id))));
        self::accepted($this->hardware->setScreen($added->hardware, new Screen(HardwareLayout::WhosHere->value, [])));
    }

    /**
     * Add the sample check-in tablet, located at the bench's area, where the bench reader is, and not set
     * up, where it is not there yet: a tablet is set up from a browser on the bench, with a code an admin
     * makes for it then.
     *
     * @param  Person  $admin  The sample admin, who adds it.
     */
    private function checkInTablet(Person $admin): void
    {
        $area = $this->areas->named(self::READER_AREA);
        if ($area === null || (new Hardware)->newQuery()->where('type', HardwareType::CheckInTablet->value)->where('name', self::TABLET_NAME)->exists()) {
            return;
        }
        self::accepted($this->hardware->add(self::TABLET_NAME, HardwareType::CheckInTablet, ActedBy::person($admin), self::accepted($this->areas->inUseForUpdate($area->public_id))));
    }

    /**
     * The sample site's address, which every sample area inside it takes.
     */
    public static function siteAddress(): PostalAddress
    {
        $words = SampleSetWords::SITE_ADDRESS;

        return new PostalAddress($words['lines'], $words['city'], $words['region'], $words['postalCode'], $words['country']);
    }

    /**
     * Put a sample person in the standing their code is for.
     *
     * @param  string  $code  The code, which says the standing.
     * @param  Person  $person  The person.
     * @param  Person  $admin  The sample admin, who suspends.
     * @param  Plan  $plan  The plan whose grace lasts years.
     */
    private function stand(string $code, Person $person, Person $admin, Plan $plan): void
    {
        match ($code) {
            self::GOOD_STANDING, self::UNDER_16 => $this->paid($person, $plan, -10, self::YEARS_IN_DAYS),
            self::IN_GRACE => $this->paid($person, $plan, -40, -10),
            self::SUSPENDED => $this->suspend($person, $admin, $plan),
            self::NOT_JOINED_YET => self::accepted($this->memberships->open(new NewMembership($person, $plan))),
            self::LAPSED => $this->paid($person, $this->plans->plan(), -60, -30),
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
        self::accepted($this->suspensions->suspend($person, 'Sample suspension.', ActedBy::person($admin)));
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
     * What the command prints: the key, or what became of it, each code with its label and its person,
     * each card's number with its person, where the reader is placed, where the wall display is, and
     * the warning.
     *
     * @return list<string>
     */
    private function lines(): array
    {
        $key = $this->keys->liveKeyOf(self::KEY);
        $reader = $key === null ? null : $this->hardware->ofKey($key);
        $lines = [$key === null
            ? 'The bench reader\'s key was revoked, so it is left as it is.'
            : 'The sample reader, '.self::KEY_NAME.', checks access with this key: '.self::KEY];
        foreach (self::PEOPLE as $code => [$name, $standing]) {
            $lines[] = self::LABEL." for {$name}, {$standing}: {$code}";
        }
        $lines[] = self::LABEL.' for '.self::PEOPLE[self::GOOD_STANDING][0].', revoked, so it works for nobody: '.self::REVOKED;
        foreach (self::CARDS as $code => $number) {
            $lines[] = self::CARD_NAME.' for '.self::PEOPLE[$code][0].": {$number}";
        }
        $place = $reader === null ? null : $this->hardware->locationOf($reader);
        $lines[] = $place === null ? 'The sample reader is placed nowhere.' : 'The sample reader is placed at '.$place->name.($place instanceof Area && $place->parent_id === null ? ', the way into the building.' : '.');
        $lines[] = 'The '.lcfirst(self::WALL_DISPLAY_NAME).' is placed at '.self::SITE.' and is not set up: make a set-up code for it on the hardware page.';
        $lines[] = 'Anyone who can reach this server can use this key, these codes and these cards, since they are in the repository.';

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

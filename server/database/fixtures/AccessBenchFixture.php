<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Memberships\Memberships;
use App\Contracts\People\Guardianships;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\Suspensions;
use App\Contracts\SettingsReader;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\ToolSessionMode;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\HardwareLayout;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Certifications\GrantMethod;
use App\Enums\EventGround\AgeLine;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\People\ContactPointType;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\PlaceAgeLines;
use App\Services\AccessCards\AccessCards;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Areas\AreaRequirements;
use App\Services\Areas\Areas;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Memberships\MembershipDays;
use App\Services\Registrations\RegistrationChecks;
use App\Services\Tools\Tools;
use App\Support\AccessCards\AccessCardNumber;
use App\Support\ActedBy;
use App\Support\Agreements\SignatureToRecord;
use App\Support\Areas\AreaChain;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Hardware\Screen;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\IntegrationKeys\KeyText;
use App\Support\Memberships\MembershipFacts;
use App\Support\Memberships\NewMembership;
use App\Support\People\DetailsChange;
use App\Support\People\PostalAddress;
use App\Support\Refusal;
use App\Support\Tools\ToolChange;
use Database\Fixtures\Samples\CertificationSamples;
use Database\Fixtures\Samples\SampleAreas;
use Database\Fixtures\Samples\SampleRequirements;
use Database\Fixtures\Samples\SampleSetWords;
use Illuminate\Database\ConnectionInterface;

/**
 * The samples a reader on a bench needs (docs/design.md ACC-4, ACC-8, D209, D38): a reader, which is
 * hardware with a key of a known text, and one sample person in each standing the check answers for a
 * person, each but the member under 16 with one access card of a known number ({@see CARDS}). Each is
 * reached at the bench by their card, or by their badge once they enroll a phone, as any member is.
 * `mh db load-samples` makes them. The bench reader reads every type of credential, the access card
 * included, so the reader's team can try the sample cards as well as the badges and class passes; it is
 * given them as it is added, so what an admin sets later is kept. Every other reader starts from the codes
 * a camera or a 2D scanner reads.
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
 * reader, it was done on purpose, often to set a real reader up with a key of its own: the reader is left
 * exactly as it is, no key is made, and the lines say so.
 *
 * Each person stays in their standing for years, whatever the day:
 * a member in good standing is paid for years ahead, one in grace is under a plan whose grace lasts
 * years, a lapsed one stays so until someone acts, and one whose joining is not finished
 * holds a membership with nothing paid. The key's text and the cards' numbers are this class's constants
 * and are in the repository, so anyone who can reach the server can use them: they are development's own,
 * as the development frontend's key is, and the services that take a given text refuse in production.
 *
 * Where the sample set's orientation is there, each sample person who does not hold it is granted it, at
 * each load, since the sample site and building mark it as required ({@see CertificationSamples}), given first
 * what its joined list asks that they lack, the site's among it ({@see SampleRequirements}). In
 * the same way, each sample person signs at each load what they are not current in of the waiver that is
 * named, which registration asks (AGR-4), and every agreement the bench reader's area and the areas above it
 * list, which the doors ask (ACC-30): the member under 16 with their guardian, both parts (AGR-8).
 *
 * The sample laser cutter stands in a laser room inside the electronics lab, on and off for four hours,
 * and the sample soldering station runs on only for half an hour a session, where it still runs as a new
 * tool does, so the bench tries both ways a tool session runs (ACC-9).
 *
 * The member under 16 is made at {@see UNDER_16_AGE} with the member in good standing tied as their
 * guardian, and the sample building is given the line with a guardian for the band that starts at 0 where it
 * has no line of its own, so the bench reader refuses them until their guardian scans, and lets them in
 * after (AGE-4, AGE-5). They turn 16 a year after they are made, and the reader then lets them in alone.
 *
 * Everything is made through the services, in one transaction. A sample person is found by the bench card
 * they hold, then by their email address ({@see addressOf()}), as the sample set's people are, and the
 * member under 16, who holds no card, as their guardian's child; a key is found by its short id. A person
 * found whose address is still the made-up one an earlier load gave is given their sample address, and one already there is left as it is, so loading the samples twice makes the
 * set once. The caller sets who is acting.
 */
final readonly class AccessBenchFixture
{
    /** The sample reader's integration key: a development value, and no secret. */
    public const string KEY = 'mhk_devBenchRead_sampleReaderKeyForDevelopmentUse';

    /** The short id of the sample reader's key, as its text carries it. */
    private const string KEY_SHORT_ID = 'devBenchRead';

    /** The name the sample reader's key is given. */
    public const string KEY_NAME = 'Sample reader';

    /** The sample member in good standing. */
    public const string GOOD_STANDING = 'goodStanding';

    /** The sample member whose payment is overdue, inside the grace period. */
    public const string IN_GRACE = 'inGrace';

    /** The sample suspended person, whose membership is in good standing. */
    public const string SUSPENDED = 'suspended';

    /** The sample person with no membership. */
    public const string NO_MEMBERSHIP = 'noMembership';

    /** The sample person whose joining is not finished. */
    public const string NOT_JOINED_YET = 'notJoinedYet';

    /** The sample member past the grace period. */
    public const string LAPSED = 'lapsed';

    /**
     * The sample member in good standing aged 15, whose guardian on record is the member in good standing,
     * and who has signed the waiver with them.
     */
    public const string UNDER_16 = 'under16';

    /** The age the member under 16 is made at. */
    public const int UNDER_16_AGE = 15;

    /**
     * The number of each sample person's access card, by the same person's key: development's own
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

    /** The shape of the made-up address an earlier load gave a sample person. */
    private const string MADE_UP_ADDRESS = '/^person-[0-9a-f]{8}@example\.org$/';

    /** The name every sample card is given. */
    public const string CARD_NAME = 'Sample card';

    /** Each sample person by their key, with their name and their standing in words, in the order they are made. */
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

    /** The sample area inside the electronics lab that holds the sample laser cutter. */
    public const string LASER_ROOM = 'Laser room';

    /** The sample tool a reader runs sessions at, on and off for four hours (ACC-9). */
    public const string LASER = 'Laser cutter';

    /** The sample tool that runs on only, for half an hour a session. */
    public const string ON_ONLY_TOOL = 'Soldering station';

    /** How long a session at the sample tool that runs on only lasts, in seconds. */
    public const int ON_ONLY_SECONDS = 1800;

    /** The note of each sample person's orientation. */
    private const string ORIENTED = 'Walked through the building at the bench.';

    /** How long a sample member is paid ahead, and how long a sample plan's grace lasts, in days: years. */
    private const int YEARS_IN_DAYS = 3650;

    /**
     * @param  ConnectionInterface  $database  The one transaction.
     * @param  IntegrationKeyService  $keys  Makes the reader's key, tied to it, with its type's preset.
     * @param  HardwareService  $hardware  Adds the reader, and gives it, when it is added, the words it
     *                                     shows while it waits.
     * @param  SampleAdminFixture  $sampleAdmin  The key's maker, who suspends.
     * @param  PersonFixture  $people  Makes the people.
     * @param  PersonRecords  $records  Reads a person's address, and gives one found by card their sample address.
     * @param  MembershipFixture  $plans  Makes the plans.
     * @param  Memberships  $memberships  Opens the memberships and records their spans.
     * @param  Suspensions  $suspensions  Suspends a person.
     * @param  MembershipDays  $days  Today.
     * @param  SettingsReader  $settings  Whether the building's network lists anything yet.
     * @param  SettingFixture  $setting  Sets the building's network.
     * @param  Areas  $areas  Makes the sample areas.
     * @param  SampleAreas  $sampleAreas  Finds the sample's own areas, wherever they now stand.
     * @param  Tools  $tools  Makes the sample tools.
     * @param  AccessCards  $cards  Assigns the sample cards.
     * @param  RuntimeEnvironment  $environment  Where this runs, since production assigns no sample card.
     * @param  Certifications  $certifications  Finds the sample orientation.
     * @param  CertificationHoldings  $holdings  Grants it.
     * @param  SampleRequirements  $sampleRequirements  Gives a person what a certification asks before it is granted.
     * @param  Guardianships  $guardianships  Ties the member under 16 to their guardian.
     * @param  RegistrationChecks  $waivers  Which agreement is the waiver.
     * @param  AgreementDocuments  $agreementBook  Its current version.
     * @param  AgreementSignatures  $signatures  Records their signatures.
     * @param  PlaceAgeLines  $ageLines  Gives the building its line, and reads its own.
     * @param  AreaRequirements  $areaRequirements  The agreements the bench reader's area and the areas above it list.
     */
    public function __construct(
        private ConnectionInterface $database,
        private IntegrationKeyService $keys,
        private HardwareService $hardware,
        private SampleAdminFixture $sampleAdmin,
        private PersonFixture $people,
        private PersonRecords $records,
        private MembershipFixture $plans,
        private Memberships $memberships,
        private Suspensions $suspensions,
        private MembershipDays $days,
        private SettingsReader $settings,
        private SettingFixture $setting,
        private Areas $areas,
        private SampleAreas $sampleAreas,
        private Tools $tools,
        private AccessCards $cards,
        private RuntimeEnvironment $environment,
        private Certifications $certifications,
        private CertificationHoldings $holdings,
        private SampleRequirements $sampleRequirements,
        private Guardianships $guardianships,
        private RegistrationChecks $waivers,
        private AgreementDocuments $agreementBook,
        private AgreementSignatures $signatures,
        private PlaceAgeLines $ageLines,
        private AreaRequirements $areaRequirements,
    ) {}

    /**
     * Make what is not there yet, and say what there is: the key, each sample person with their card, each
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
            if ($this->settings->structured(IntegrationKeySettings::BUILDING_NETWORK_RANGES) === []) {
                $this->setting->set(IntegrationKeySettings::BUILDING_NETWORK_RANGES, self::BUILDING_NETWORK);
            }
            $this->reader();
            $this->places();
            $this->sessionTools();
            $this->buildingLine();
            $this->placeReader();
            $this->wallDisplay($admin);
            $this->checkInTablet($admin);
            foreach (array_keys(self::PEOPLE) as $key) {
                $found = $this->personOf($key);
                if ($found !== null) {
                    $this->giveAddress($key, $found);
                }
            }
            $made = array_filter(array_keys(self::PEOPLE), fn (string $key): bool => $this->personOf($key) === null);
            $plan = null;
            foreach ($made as $key) {
                $plan ??= $this->plans->plan(graceDays: self::YEARS_IN_DAYS);
                $person = $this->people->person(age: $key === self::UNDER_16 ? self::UNDER_16_AGE : 34, name: self::PEOPLE[$key][0], email: self::addressOf($key));
                if ($key === self::UNDER_16) {
                    $this->tieGuardian($person);
                }
                $this->stand($key, $person, $admin, $plan);
            }
            $this->cards();
            foreach (array_keys(self::PEOPLE) as $key) {
                $person = $this->personOf($key);
                if ($person !== null) {
                    $this->orient($person, $admin);
                    $this->signAgreements($person);
                }
            }
        });

        return $this->lines();
    }

    /**
     * The sample person of a key: the person their bench card is assigned to now, else the first on record
     * with their sample address, else, for the member under 16, the first child of the member in good
     * standing; never one merged away, and null where none is.
     *
     * @param  string  $key  One of {@see PEOPLE}'s keys.
     */
    public function personOf(string $key): ?Person
    {
        $card = isset(self::CARDS[$key]) ? $this->cards->assignedOf(self::accepted(AccessCardNumber::parse(self::CARDS[$key]))) : null;
        if ($card !== null) {
            $holder = (new Person)->newQuery()->whereKey($card->person_id)->whereNull('merged_into_person_id')->first();
            if ($holder !== null) {
                return $holder;
            }
        }
        $holders = (new ContactPoint)->newQuery()->where('type', ContactPointType::Email->value)->where('value', self::addressOf($key))->select('person_id');
        $addressed = (new Person)->newQuery()->whereIn('id', $holders)->whereNull('merged_into_person_id')->orderBy('id')->first();
        if ($addressed !== null || $key !== self::UNDER_16) {
            return $addressed;
        }
        $guardian = $this->personOf(self::GOOD_STANDING);

        return $guardian === null ? null : ($this->guardianships->childrenOf($guardian)[0] ?? null);
    }

    /**
     * Give a sample person found their sample address where theirs is still the made-up one an earlier
     * load gave ({@see PersonFixture::person()}); an address someone set is kept.
     *
     * @param  string  $key  One of {@see PEOPLE}'s keys.
     * @param  Person  $person  The person found.
     */
    private function giveAddress(string $key, Person $person): void
    {
        $address = $this->records->email($person)?->value;
        if ($address === null || preg_match(self::MADE_UP_ADDRESS, $address) !== 1) {
            return;
        }
        self::accepted($this->records->changeDetails($person, new DetailsChange(changesEmail: true, email: self::addressOf($key), emailConfirmed: true)));
    }

    /**
     * The email address a sample person of a key is made with, which finds them again: development's own,
     * at the domain kept for examples.
     *
     * @param  string  $key  One of {@see PEOPLE}'s keys.
     */
    public static function addressOf(string $key): string
    {
        return 'bench-'.strtolower($key).'@example.org';
    }

    /**
     * Assign each sample person their card where it is not assigned yet, a person found by their address, so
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
        foreach (self::CARDS as $key => $text) {
            $number = self::accepted(AccessCardNumber::parse($text));
            if ($this->cards->assignedOf($number) !== null) {
                continue;
            }
            $person = self::accepted($this->personOf($key));
            self::accepted($this->cards->assign($person, $number, self::CARD_NAME, null, ActedBy::system()));
        }
    }

    /**
     * Make the sample site with its address, the building inside it, the areas inside that and their
     * tools where the sample wood shop is not there yet; a site or a building of the set
     * already there is built on, not made again. The sample set's certifications are managed from these
     * areas, so it makes them too where it loads first. An area of the same name that is not the
     * sample's is left as it is.
     */
    public function places(): void
    {
        if ($this->sampleAreas->named(array_keys(self::PLACES)[1]) !== null) {
            return;
        }
        $found = $this->sampleAreas->site();
        $site = $found === null
            ? self::accepted($this->areas->create(self::SITE, null, self::siteAddress()))
            : self::accepted($this->areas->inUseForUpdate($found->public_id));
        $found = $this->sampleAreas->named(self::READER_AREA);
        $building = $found === null
            ? self::accepted($this->areas->create(self::READER_AREA, $site, null))
            : self::accepted($this->areas->inUseForUpdate($found->public_id));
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
     * Add the sample reader with its key of a known text, and give it the words it shows while it waits,
     * where its key's short id was never given: a key revoked, or a reader retired, is left as it is. The
     * sample admin adds it and makes its key, tied to it and given the reader's preset, its permissions,
     * its pace and the building's network, as making a device's key through the API does (HW-4); the
     * building's network is set before. The caller holds a transaction and sets who is acting.
     */
    public function reader(): void
    {
        if ($this->keys->withShortId(self::KEY_SHORT_ID) !== null) {
            return;
        }
        $admin = $this->sampleAdmin->sampleAdmin();
        $reader = self::accepted($this->hardware->add(self::KEY_NAME, HardwareType::Reader, ActedBy::person($admin), null, AccessCredentialType::cases()));
        $preset = HardwareType::Reader->preset();
        $this->keys->makeKnown(self::text(self::KEY), self::KEY_NAME, $preset->permissions, $admin->publicId(), null, $reader, $preset->heartbeatIntervalSeconds, $preset->allowedNetworks);
        self::accepted($this->hardware->setScreen($reader, new Screen(self::SCREEN_LAYOUT, self::SCREEN_VALUES)));
    }

    /**
     * The sample tools' sessions as the bench tries them: the laser cutter made where it is not there yet,
     * and the soldering station set to run on only. The caller holds a transaction and sets who is acting.
     */
    public function sessionTools(): void
    {
        $this->laser();
        $this->onOnly();
    }

    /**
     * Make the sample laser room inside the electronics lab, with the sample laser cutter in it, on and off
     * for four hours with no certification of its own, where no laser cutter is there yet: at every load, so
     * a set loaded before the laser gains it. The bench reader is not moved there: whoever runs the bench
     * locates it at the laser to try sessions.
     */
    private function laser(): void
    {
        $lab = $this->sampleAreas->named(array_keys(self::PLACES)[3]);
        if ($lab === null || $this->tools->named(self::LASER) !== null) {
            return;
        }
        $room = $this->sampleAreas->named(self::LASER_ROOM)
            ?? self::accepted($this->areas->create(self::LASER_ROOM, self::accepted($this->areas->inUseForUpdate($lab->public_id)), null));
        $this->tools->create(self::LASER, self::accepted($this->areas->inUseForUpdate($room->public_id)), ToolSessionMode::OnAndOff, Tool::SESSION_SECONDS);
    }

    /**
     * Set the sample soldering station to run on only, for half an hour a session, where it still runs as a
     * new tool does, so a setting an admin chose is kept.
     */
    private function onOnly(): void
    {
        $tool = $this->tools->named(self::ON_ONLY_TOOL);
        if ($tool === null || $tool->sessionMode() !== ToolSessionMode::OnAndOff || $tool->sessionSeconds() !== Tool::SESSION_SECONDS) {
            return;
        }
        self::accepted($this->tools->change($tool, new ToolChange(null, false, null, ToolSessionMode::OnOnly, self::ON_ONLY_SECONDS)));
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
        if ($orientation === null || ($this->holdings->countingOf($person, [$orientation->id]) === [] && $this->sampleRequirements->before($person, [$orientation], $admin) === null)) {
            return;
        }
        $holding = $this->holdings->grant($person, $orientation, GrantMethod::Hand, ActedBy::person($admin), self::ORIENTED);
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
        $guardian = self::accepted($this->personOf(self::GOOD_STANDING));
        $tied = $this->guardianships->add($guardian, $child);
        if ($tied instanceof Refusal) {
            self::accepted($tied);
        }
    }

    /**
     * Sign, for a sample person, each of these agreements they are not current in: the waiver that is named,
     * which registration asks, and every agreement the bench reader's area and each area above it list (docs/design.md
     * ACC-30), which the door asks; with every guardian of theirs on record beside a person under 18. The
     * caller's transaction is open.
     *
     * @param  Person  $person  The person.
     */
    public function signAgreements(Person $person): void
    {
        $agreements = [];
        $waiver = $this->waivers->waiverAgreement();
        if ($waiver !== null) {
            $agreements[$waiver->id] = $waiver;
        }
        $area = $this->sampleAreas->named(self::READER_AREA);
        foreach ($this->areaRequirements->agreementsAt($area === null ? new AreaChain([]) : $area->chain()) as $agreement) {
            $agreements[$agreement->id] ??= $agreement;
        }
        if ($agreements === []) {
            return;
        }
        $current = $this->signatures->currentIn($person, array_values($agreements), $this->days->now());
        $versions = $this->agreementBook->currentVersions(array_values($agreements));
        foreach ($agreements as $agreement) {
            if ($current[$agreement->id]) {
                continue;
            }
            $version = $versions[$agreement->id];
            foreach ($this->guardianships->guardiansOf($person) as $guardian) {
                self::accepted($this->signatures->record(new SignatureToRecord($version, $person, $guardian->display_name, AgreementSigningPlace::Joining, $guardian)));
            }
            self::accepted($this->signatures->record(new SignatureToRecord($version, $person, $person->display_name, AgreementSigningPlace::Joining)));
        }
    }

    /**
     * Give the sample building the line with a guardian for the youngest band, where it has no line of its
     * own, so a member under 16 comes in at the bench reader only while their guardian is there.
     */
    private function buildingLine(): void
    {
        $building = $this->sampleAreas->named(self::READER_AREA);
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
        $building = $this->sampleAreas->named(self::READER_AREA);
        if ($reader !== null && $building !== null && $reader->tool_id === null && $reader->area_id === null) {
            self::accepted($this->hardware->setLocation($reader, self::accepted($this->areas->inUseForUpdate($building->public_id))));
        }
    }

    /**
     * Add the sample wall display, located at the sample site, the area at the top, showing who's here,
     * and not set up, where it is not there yet: a wall display is set up on its own device, with a key
     * an admin makes for it then (HW-14).
     *
     * @param  Person  $admin  The sample admin, who adds it.
     */
    private function wallDisplay(Person $admin): void
    {
        $site = $this->sampleAreas->site();
        if ($site === null || (new Hardware)->newQuery()->where('type', HardwareType::WallDisplay->value)->where('name', self::WALL_DISPLAY_NAME)->exists()) {
            return;
        }
        $added = self::accepted($this->hardware->add(self::WALL_DISPLAY_NAME, HardwareType::WallDisplay, ActedBy::person($admin), self::accepted($this->areas->inUseForUpdate($site->public_id))));
        self::accepted($this->hardware->setScreen($added, new Screen(HardwareLayout::WhosHere->value, [])));
    }

    /**
     * Add the sample check-in tablet, located at the bench's area, where the bench reader is, and not set
     * up, where it is not there yet: a tablet is set up from a browser on the bench, with a key an admin
     * makes for it then.
     *
     * @param  Person  $admin  The sample admin, who adds it.
     */
    private function checkInTablet(Person $admin): void
    {
        $area = $this->sampleAreas->named(self::READER_AREA);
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
     * Put a sample person in the standing their key is for.
     *
     * @param  string  $key  Their key, which says the standing.
     * @param  Person  $person  The person.
     * @param  Person  $admin  The sample admin, who suspends.
     * @param  Plan  $plan  The plan whose grace lasts years.
     */
    private function stand(string $key, Person $person, Person $admin, Plan $plan): void
    {
        match ($key) {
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
     * What the command prints: the key, or what became of it, each sample person with their standing and
     * their card's number, where the reader is placed, where the wall display is, and the warning.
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
        foreach (self::PEOPLE as $key => [$name, $standing]) {
            $lines[] = isset(self::CARDS[$key])
                ? self::CARD_NAME." for {$name}, {$standing}: ".self::CARDS[$key]
                : "{$name}, {$standing}, holds no sample card and is reached by a badge.";
        }
        $place = $reader === null ? null : $this->hardware->locationOf($reader);
        $lines[] = $place === null ? 'The sample reader is placed nowhere.' : 'The sample reader is placed at '.$place->name.($place instanceof Area && $place->parent_id === null ? ', the way into the building.' : '.');
        $lines[] = 'The '.lcfirst(self::WALL_DISPLAY_NAME).' is placed at '.self::SITE.' and is not set up: set it up with a key on the hardware page.';
        $lines[] = 'Anyone who can reach this server can use this key and these cards, since they are in the repository.';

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

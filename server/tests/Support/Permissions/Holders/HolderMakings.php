<?php

declare(strict_types=1);

namespace Tests\Support\Permissions\Holders;

use App\Contracts\ActorContext;
use App\Enums\Integrations\PluginState;
use App\Models\People\Person;
use App\Services\Files\StoredFiles;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\SecondFactor\PasskeyAddress;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Plugins\LocalDisk\LocalDiskStorage;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\FakeActorContext;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * The records the table of holders makes for itself where the sample set holds none of a type a path
 * names: each made once, before any call, as All permissions makes it through the API, or, where nothing
 * of the API makes it, through the service a test makes it with. A record of a person is made for each
 * person a relationship's caller is asked about ({@see HolderWorld::askedAbout()}), so every relationship
 * that reaches it is asked.
 *
 * What cannot be made is said in the run's report, with the reason, and the askers that need it stay
 * uncalled.
 */
final readonly class HolderMakings
{
    /** The host name a webhook subscription's address names, and the address it is pointed at. */
    public const array LISTENER = ['listener.example.org' => ['93.184.215.14']];

    /**
     * @param  Application  $app  The run's application.
     * @param  ConnectionInterface  $db  The run's database.
     * @param  HolderWorld  $world  The world, which says whom a relationship's caller is asked about.
     * @param  HolderCallers  $callers  The callers, for a person's own token.
     */
    public function __construct(
        private Application $app,
        private ConnectionInterface $db,
        private HolderWorld $world,
        private HolderCallers $callers,
    ) {}

    /**
     * Make every record the world lacks.
     *
     * @param  \Closure(string, array<string, string>, ?array<string, mixed>, ?string=): array<string, mixed>  $call  Calls an operation by its id as All permissions, or as the token given, and gives its answer; throws where it is refused.
     * @return list<string> What could not be made, with the reason.
     */
    public function make(\Closure $call): array
    {
        $people = $this->world->askedAbout();
        $makings = [
            'a store of files' => fn (): mixed => $this->storage($call),
            'a tax class' => fn (): array => [$call('changeTaxClass', ['taxClassKey' => 'holdersGoods'], ['name' => 'Holders goods', 'taxed' => false]), $call('addTaxRate', ['taxClassKey' => 'holdersGoods'], ['name' => 'Holders tax', 'rateMillionths' => 60000, 'startsOn' => '@date+0'])],
            'a profile field' => fn (): array => $call('createProfileField', [], ['key' => 'holdersField', 'name' => 'Holders field', 'type' => 'text', 'visibility' => 'profile']),
            'a client' => fn (): array => $call('registerClient', [], ['name' => 'Holders client', 'returnAddresses' => ['https://frontend.example.org/signedIn']]),
            'a closure' => fn (): array => $call('declareClosure', [], ['startsAt' => '@time+60:0', 'endsAt' => '@time+61:0', 'reason' => 'Holders closure', 'announcement' => ['title' => 'Closed for a day', 'body' => 'The space is closed for a day.', 'websiteVisibility' => 'everyone'], 'events' => []]),
            'a webhook subscription' => fn (): array => $call('addWebhookSubscription', [], ['address' => 'https://listener.example.org/hooks', 'hooks' => ['person.created']]),
            'a report schedule' => fn (): array => $call('createReportSchedule', [], ['reportKey' => '@reportKey', 'frequency' => 'daily', 'roleId' => '@roleId']),
            'a scheduled job' => fn (): array => $call('scheduleJob', [], ['job' => $this->first($call('listSchedulableJobs', [], null), ['key', 'job', 'name']), 'schedule' => 'daily']),
            'a blocked address' => fn (): array => $call('blockAddress', [], ['range' => '203.0.113.0/24', 'reason' => 'Holders block']),
            'a legacy subscription' => fn (): array => $call('createLegacySubscription', [], ['pluginId' => $this->pluginId('SamplePayments'), 'membershipId' => $this->membershipOf($this->world->subject), 'companyReference' => 'I-HOLDERS1', 'payerEmail' => 'payer@example.org', 'amount' => ['amount' => 2500, 'currency' => 'USD'], 'intervalMonths' => 1]),
            'a report run' => fn (): array => $this->reportRun($call),
            'access cards' => fn (): array => array_map(fn (int $person): array => $call('assignAccessCard', ['personId' => $this->world->personId($person)], ['number' => (string) random_int(1000000000, 9999999999), 'name' => 'Holders card']), $people),
            'badge enrollments' => fn (): array => array_map(fn (int $person): array => $call('enrollBadge', ['personId' => $this->world->personId($person)], ['publicKey' => PhoneKey::make()->publicKey(), 'name' => 'Holders phone'], $this->callers->personToken($person)), $people),
            'a passkey' => fn (): mixed => $this->passkey($this->world->subject),
            'a hardware release' => fn (): array => $call('uploadHardwareRelease', ['hardwareType' => 'reader', 'releaseVersion' => '0.4.0'], ['_binary' => 'releaseProgram']),
            'a course picture' => fn (): array => $call('setCoursePicture', ['courseId' => $this->firstOf('courses')], ['_binary' => 'picture']),
            'an event picture' => fn (): array => $call('setEventPicture', ['eventId' => (string) $this->db->table('events')->whereNull('course_id')->whereNull('canceled_at')->orderBy('title')->orderBy('id')->value('public_id')], ['_binary' => 'picture']),
            'an item picture' => fn (): array => $call('addItemPicture', ['itemId' => $this->firstOf('items')], ['_binary' => 'picture']),
            'a document file' => fn (): array => $call('addDocumentFile', ['documentId' => (string) $this->db->table('documents')->where('signing', false)->whereNull('retired_at')->orderBy('created_at')->orderBy('id')->value('public_id'), 'documentFileName' => 'holders.png'], ['_binary' => 'picture']),
            'photos' => fn (): array => array_map(fn (int $person): array => [
                $call('setPersonPhoto', ['personId' => $this->world->personId($person)], ['_binary' => 'picture', '_tagOf' => '/api/v1/people/{personId}']),
                $call('setPersonPrivatePhoto', ['personId' => $this->world->personId($person)], ['_binary' => 'picture', '_tagOf' => '/api/v1/people/{personId}']),
            ], $people),
            'a membership invitation' => fn (): array => $call('addMembershipPerson', ['membershipId' => $this->membershipWithRoom()], ['legalName' => 'Holders Invited', 'email' => 'invited@example.org', 'ageBand' => 18]),
            'a plan change' => fn (): array => $this->planChange($call),
            'a waitlist entry' => fn (): array => $this->waitlistEntry($call),
            'a refund order' => fn (): array => $call('orderRefund', ['paymentId' => $this->paymentThroughCharge()], ['amount' => ['amount' => 100, 'currency' => 'USD'], 'reason' => 'Holders refund']),
        ];
        $failed = [];
        foreach ($makings as $what => $making) {
            try {
                $making();
            } catch (\Throwable $thrown) {
                $failed[] = 'The world could not make '.$what.': '.$thrown->getMessage();
            }
        }

        return $failed;
    }

    /**
     * Make what the table of ids of none asks beyond the world: a plan not sold online and an item not offered,
     * which the public reads keep from a caller without a permission, and for each part of a record a record of its
     * type under another parent than the one the world chooses (a passkey of another person, a picture of another
     * course, event and item, a file and versions of another document, and a plan change of another membership).
     *
     * @param  \Closure(string, array<string, string>, ?array<string, mixed>, ?string=): array<string, mixed>  $call  Calls an operation as All permissions.
     * @return list<string> What could not be made, with the reason.
     */
    public function forMissing(\Closure $call): array
    {
        $other = array_values(array_filter($this->world->askedAbout(), fn (int $person): bool => $person !== $this->world->subject))[0] ?? throw new \LogicException('The world asks about nobody but its subject.');
        $documents = $this->db->table('documents')->where('signing', false)->whereNull('retired_at')->orderBy('created_at')->orderBy('id')->pluck('public_id')->all();
        $makings = [
            'a plan not sold online' => fn (): array => $call('createPlan', [], ['name' => 'Holders plan by approval', 'description' => 'Joined only with an admin.', 'price' => ['amount' => 2500, 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => 1, 'gracePeriodSeconds' => 1209600, 'needsApproval' => false, 'publicCanBuy' => false]),
            'an item not offered' => fn (): array => $call('createItem', [], ['name' => 'Holders item not offered', 'description' => 'Not offered now.', 'donation' => false, 'prices' => [['term' => 'yearly', 'price' => 6000]], 'numbered' => false, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 1209600, 'offered' => false]),
            'a passkey of another person' => fn (): mixed => $this->passkey($other),
            'a picture of another course' => fn (): array => $call('setCoursePicture', ['courseId' => $this->secondOf('courses')], ['_binary' => 'picture']),
            'a picture of another event' => fn (): array => $call('setEventPicture', ['eventId' => (string) $this->db->table('events')->whereNull('course_id')->whereNull('canceled_at')->orderBy('title')->orderBy('id')->skip(1)->value('public_id')], ['_binary' => 'picture']),
            'a picture of another item' => fn (): array => $call('addItemPicture', ['itemId' => $this->secondOf('items')], ['_binary' => 'picture']),
            'a file of another document' => fn (): array => $call('addDocumentFile', ['documentId' => (string) ($documents[1] ?? ''), 'documentFileName' => 'holders.png'], ['_binary' => 'picture']),
            'versions of another document' => fn (): array => array_map(static fn (int $version): array => $call('publishDocumentVersion', ['documentId' => (string) ($documents[1] ?? '')], ['title' => 'Holders rules '.$version, 'body' => 'Version '.$version.' of the rules.', '_tagOf' => '/api/v1/documents/{documentId}']), [1, 2, 3]),
            'a plan change of another membership' => fn (): array => $this->planChange($call, true),
        ];
        $failed = [];
        foreach ($makings as $what => $making) {
            try {
                $making();
            } catch (\Throwable $thrown) {
                $failed[] = 'The table of ids of none could not make '.$what.': '.$thrown->getMessage();
            }
        }

        return $failed;
    }

    /**
     * Turn on the local disk plugin with a folder of the run's own and name it the store of files, as an
     * admin would, so a picture or a document's file can be kept.
     *
     * @param  \Closure(string, array<string, string>, ?array<string, mixed>, ?string=): array<string, mixed>  $call  Calls an operation as All permissions.
     *
     * @throws \LogicException When the plugin is not on this machine or is refused.
     */
    private function storage(\Closure $call): InstalledPlugin
    {
        $disk = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            $disk = $plugin->name() === 'LocalDisk' ? $plugin : $disk;
        }
        if ($disk === null) {
            throw new \LogicException('The local disk plugin is not on this machine.');
        }
        $folder = sys_get_temp_dir().'/holdersFiles-'.bin2hex(random_bytes(6));
        mkdir($folder, 0o700, true);
        $administration = $this->app->make(PluginAdministration::class);
        $placed = $this->acting(fn (): InstalledPlugin|Refusal => $this->db->transaction(static function () use ($administration, $disk, $folder): InstalledPlugin|Refusal {
            $changed = $administration->changeSettings($disk, [LocalDiskStorage::FOLDER_SETTING => (string) realpath($folder)]);

            return $changed instanceof InstalledPlugin && $changed->state !== PluginState::InUse ? $administration->changeState($changed, PluginState::InUse) : $changed;
        }));
        if (! $placed instanceof InstalledPlugin) {
            throw new \LogicException('The local disk plugin was refused: '.$placed->devMessage);
        }
        $call('setSetting', ['settingKey' => FilesSettings::PLUGIN], ['value' => $placed->id->value]);
        $this->app->forgetInstance(StoredFiles::class);

        return $placed;
    }

    /**
     * Run the first report that runs with no more than a span of days.
     *
     * @param  \Closure(string, array<string, string>, ?array<string, mixed>, ?string=): array<string, mixed>  $call  Calls an operation as All permissions.
     * @return array<string, mixed>
     *
     * @throws \LogicException When none runs.
     */
    private function reportRun(\Closure $call): array
    {
        $refused = '';
        foreach ((array) ($call('listReports', [], null)['items'] ?? []) as $report) {
            try {
                return $call('runReport', ['reportKey' => (string) ((array) $report)['key']], ['from' => '@date-30', 'to' => '@date+0']);
            } catch (\LogicException $thrown) {
                $refused = $thrown->getMessage();
            }
        }

        throw new \LogicException('No report runs: '.$refused);
    }

    /**
     * Change a membership to another plan of its term at the end of its term, at the total its preview gives, so
     * a plan change waits: the subject's to the dearest plan for one person that costs less, or, for another, the
     * first membership another person pays that can change, to the plan nearest in price that covers as many
     * people, a cheaper one first.
     *
     * @param  \Closure(string, array<string, string>, ?array<string, mixed>, ?string=): array<string, mixed>  $call  Calls an operation as All permissions.
     * @param  bool  $another  Whether the membership is another's than the subject's.
     * @return array<string, mixed>
     */
    private function planChange(\Closure $call, bool $another = false): array
    {
        if (! $another) {
            return $this->planChangeOf($call, $this->membershipOf($this->world->subject), ' and p.people_covered = 1 and p.price_amount < now.price_amount order by p.price_amount desc, p.id limit 1');
        }
        $refused = 'no membership another person pays';
        foreach ($this->db->table('memberships')->where('person_id', '<>', $this->world->subject)->whereNull('canceled_at')->orderBy('id')->pluck('public_id')->all() as $membership) {
            try {
                return $this->planChangeOf($call, (string) $membership, ' and p.people_covered = now.people_covered order by (p.price_amount < now.price_amount) desc, abs(p.price_amount - now.price_amount), p.id limit 1');
            } catch (\LogicException $thrown) {
                $refused = $thrown->getMessage();
            }
        }

        throw new \LogicException($refused);
    }

    /**
     * Change one membership to the plan of its term the order chooses, as {@see self::planChange()} says.
     *
     * @param  \Closure(string, array<string, string>, ?array<string, mixed>, ?string=): array<string, mixed>  $call  Calls an operation as All permissions.
     * @param  string  $membership  The membership, by public id.
     * @param  string  $chosen  The rest of the query that chooses the plan, after the plans of its term.
     * @return array<string, mixed>
     */
    private function planChangeOf(\Closure $call, string $membership, string $chosen): array
    {
        $found = $this->db->selectOne('select p.public_id from plans p join plans now on now.id = (select plan_id from memberships where public_id = ?) where p.id <> now.id and p.term = now.term'.$chosen, [$membership]);
        $plan = is_object($found) ? (string) ((array) $found)['public_id'] : throw new \LogicException('No other plan of the membership\'s term to change to.');
        $preview = $call('previewMembershipPlanChange', ['membershipId' => $membership], ['planId' => $plan]);

        return $call('changeMembershipPlan', ['membershipId' => $membership], ['planId' => $plan, 'takesEffect' => 'termEnd', 'effectiveOn' => (string) ($preview['atTermEnd']['effectiveOn'] ?? $preview['renewalOn'] ?? $preview['effectiveOn']), 'expectedTotal' => $preview['atTermEnd']['amountDue'] ?? $preview['amountDue']]);
    }

    /**
     * The public id of the first payment a plugin took here through a charge that succeeded and is not
     * disputed, which a refund is ordered through.
     *
     * @throws \LogicException When there is none.
     */
    private function paymentThroughCharge(): string
    {
        $found = $this->db->selectOne("select p.public_id from payments p join charges c on c.public_id = p.reference where p.method = 'plugin' and not p.brought_by_import"
            ." and c.state = 'succeeded' and c.company_reference is not null and not exists (select 1 from disputes d where d.charge_id = c.id) order by p.created_at, p.id limit 1");

        return is_object($found) ? (string) ((array) $found)['public_id'] : throw new \LogicException('No payment was taken here through a charge.');
    }

    /**
     * Register a passkey for a person, at the server's own pages, through the service its operations call.
     *
     * @param  int  $person  The person, by key.
     *
     * @throws \LogicException When it is refused.
     */
    private function passkey(int $person): mixed
    {
        $origin = $this->app->make(PasskeyAddress::class)->serverOrigin();
        $this->app->instance('request', Request::create($origin.'/signIn/secondFactor'));
        $factors = $this->app->make(SecondFactorService::class);
        $holder = (new Person)->newQuery()->whereKey($person)->sole();

        return $this->acting(static function () use ($factors, $holder, $origin): mixed {
            $registration = $factors->beginPasskey($holder);
            $set = $factors->registerPasskey($holder, 'Holders key', $registration->kept, (new SoftwareAuthenticator($origin))->register($registration->forBrowser));
            if ($set instanceof Refusal) {
                throw new \LogicException('The passkey was refused: '.$set->devMessage);
            }

            return $set;
        });
    }

    /**
     * Fill the first event to come by title that takes registrations here and has someone on it, by
     * setting its seats to those taken, and put the subject on its waitlist.
     *
     * @param  \Closure(string, array<string, string>, ?array<string, mixed>, ?string=): array<string, mixed>  $call  Calls an operation as All permissions, or as the token given.
     * @return array<string, mixed>
     *
     * @throws \LogicException When there is no such event.
     */
    private function waitlistEntry(\Closure $call): array
    {
        $found = $this->db->selectOne("select e.public_id, (select count(*) from event_registrations r where r.event_id = e.id and r.canceled_at is null) as taken from events e where e.registration = 'here'"
            .' and e.canceled_at is null and e.published_at is not null and e.seat_limit is not null and exists (select 1 from event_meetings m where m.event_id = e.id and m.starts_at > '.HolderWorld::now().')'
            .' and exists (select 1 from event_registrations r where r.event_id = e.id and r.canceled_at is null)'
            .' and not exists (select 1 from event_registrations r where r.event_id = e.id and r.person_id = ?) order by e.title, e.id limit 1', [$this->world->subject]);
        if (! is_object($found)) {
            throw new \LogicException('No event to come has someone registered.');
        }
        $event = (string) ((array) $found)['public_id'];
        $call('changeEvent', ['eventId' => $event], ['seats' => (int) ((array) $found)['taken']]);

        return $call('joinEventWaitlist', ['eventId' => $event], ['quantity' => 1], $this->callers->personToken($this->world->subject));
    }

    /**
     * The public id of a membership not canceled whose plan covers more people than it holds.
     *
     * @throws \LogicException When there is none.
     */
    private function membershipWithRoom(): string
    {
        $found = $this->db->selectOne('select m.public_id from memberships m join plans p on p.id = m.plan_id where m.canceled_at is null and p.people_covered > 1'
            .' and (select count(*) from household_members x where x.household_id = m.household_id) < p.people_covered order by p.name, m.id limit 1');

        return is_object($found) ? (string) ((array) $found)['public_id'] : throw new \LogicException('No membership has room for another person.');
    }

    /**
     * The public id of a person's membership not canceled.
     *
     * @param  int  $person  The person, by key.
     */
    private function membershipOf(int $person): string
    {
        return (string) $this->db->table('memberships')->where('person_id', $person)->whereNull('canceled_at')->orderBy('id')->value('public_id');
    }

    /**
     * The id of a plugin on this machine by its manifest's name.
     *
     * @param  string  $name  The name.
     */
    private function pluginId(string $name): string
    {
        return (string) $this->db->table('plugins')->where('name', $name)->value('public_id');
    }

    /**
     * The public id of a table's second row by name.
     *
     * @param  string  $table  The table.
     */
    private function secondOf(string $table): string
    {
        return (string) $this->db->table($table)->orderBy('name')->orderBy('id')->skip(1)->value('public_id');
    }

    /**
     * The public id of a table's first row by name.
     *
     * @param  string  $table  The table.
     */
    private function firstOf(string $table): string
    {
        return (string) $this->db->table($table)->orderBy($table === 'documents' ? 'created_at' : 'name')->orderBy('id')->value('public_id');
    }

    /**
     * The first field of those named that a list's first row holds.
     *
     * @param  array<string, mixed>  $answer  The list's answer.
     * @param  list<string>  $fields  The fields, in the order asked.
     *
     * @throws \LogicException When the list is empty.
     */
    private function first(array $answer, array $fields): string
    {
        $row = (array) (((array) ($answer['items'] ?? $answer))[0] ?? []);
        foreach ($fields as $field) {
            if (is_string($row[$field] ?? null)) {
                return $row[$field];
            }
        }

        throw new \LogicException('The list is empty.');
    }

    /**
     * Run setup as a person acting, outside any request.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The setup.
     * @return TResult
     */
    private function acting(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), $work);
    }
}

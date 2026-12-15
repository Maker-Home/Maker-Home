<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\WorkingTable;
use App\Models\Memberships\FreeMonthGrant;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Services\Memberships\FreeMonthService;
use App\Support\ActedBy;
use App\Support\Audit\Actor;
use App\Support\People\NewPerson;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Psr\Clock\ClockInterface;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\Support\Permissions\Holders\HolderAsker;
use Tests\Support\Permissions\Holders\HolderWorldTestCase;

/**
 * A merge moves every row of every table that refers to a person to the person kept (docs/design.md MEM-14),
 * proven once over the whole schema and never again on each part. A person column is read from the schema, not
 * from a list: a foreign key to `people`, or a column named `person_id` or ending `_person_id`. Every one is
 * moved, or is one of the few the merger leaves on purpose ({@see self::LEFT}), and the list is held whole: it
 * names only columns that are there, and a column added that a merge does not move fails here.
 *
 * On the permission tests' world, the whole sample set with the records it lacks made as an admin makes them,
 * and one person of the census's own given the smallest row in each column the world leaves empty, the people
 * who between them hold a row in every person column are each merged into a new person. After each merge no
 * row of any moved column names the person merged, and every row of a column left on purpose still does. A
 * person column the world holds no row in fails, naming it, so the census is given a row in it.
 *
 * It loads the whole sample set, so it is in the group slow. It holds a rule over the whole schema, so it is in
 * the group rules, which `mh test rules` runs before every change is landed.
 */
#[Group('rules')]
#[Group('slow')]
final class PersonMergeCensusTest extends HolderWorldTestCase
{
    /** The person columns a merge leaves on purpose, each with why. */
    private const array LEFT = [
        'audit_entries.actor_person_id' => 'The audit trail is append-only: an entry names who acted as they stood, and a merged id is read as the kept person\'s.',
        'audit_entries.for_person_id' => 'The audit trail is append-only: an entry names whom an act was for as they stood, and a merged id is read as the kept person\'s.',
        'backup_runs.for_person_id' => 'A backup run is the host\'s record of who asked for it, kept as it was.',
        'log_entries.person_id' => 'The system log is append-only and is read as it was written.',
    ];

    /** The person columns whose rows of the person merged a merge removes, each with why. */
    private const array REMOVED = [
        'authenticators.person_id' => 'A second factor belongs to a sign-in, and the merged person\'s is removed where their sign-in is not the one kept.',
        'calendar_feeds.person_id' => 'A calendar feed\'s address is a secret of the person merged, and the feed is removed so the address stops.',
        'passkeys.person_id' => 'A passkey belongs to a sign-in, and the merged person\'s is removed where their sign-in is not the one kept.',
        'person_gravatars.person_id' => 'A Gravatar is looked up by the person\'s own address, so the merged person\'s is removed and the kept person\'s is looked up by theirs.',
        'phone_confirmation_codes.person_id' => 'A code was texted to the merged record\'s number, and nobody can answer it for the record kept.',
        'recovery_codes.person_id' => 'Recovery codes belong to a sign-in, and the merged person\'s are removed where their sign-in is not the one kept.',
    ];

    public function test_a_merge_moves_every_row_of_every_person_column_to_the_person_kept(): void
    {
        $this->fill($this->world());
        $this->giveEveryColumnARow();
        $columns = $this->personColumns();
        $this->assertSame([], array_values(array_diff(array_keys(self::LEFT), $columns)), 'Every column left on purpose is there.');
        $moved = array_values(array_diff($columns, array_keys(self::LEFT)));
        $holders = $this->holdersOf($columns);
        $empty = array_values(array_filter($columns, static fn (string $column): bool => $holders[$column] === []));
        $this->assertSame([], $empty, 'Every person column holds a row in the world.');

        $people = $this->app->make(PersonRepository::class);
        $signIns = $this->app->make(SignInAddressRepository::class);
        $merger = $this->app->make(PersonMerger::class);
        $left = [];
        $gone = [];
        $stayed = [];
        foreach ($this->covering($columns, $holders) as $id) {
            $from = (new Person)->newQuery()->whereKey($id)->sole();
            $held = array_values(array_filter($columns, static fn (string $column): bool => in_array($id, $holders[$column], true)));
            $named = [];
            foreach (array_intersect($held, array_keys(self::LEFT)) as $column) {
                $named[$column] = $this->rowsNaming($column, $from);
            }
            $kept = $this->asSystem(static fn (): Person => $people->create(new NewPerson($from->legal_name, $from->date_of_birth === null ? null : new \DateTimeImmutable($from->date_of_birth))));

            // The person kept is new, with the merged one's legal name and date of birth, so no part refuses the two.
            $result = $this->asSystem(static fn (): Person|Refusal => $merger->merge($kept, $from, $signIns->findForPerson($from) === null ? null : $from));

            $this->assertInstanceOf(Person::class, $result, 'Person '.$id.' is merged: '.($result instanceof Refusal ? $result->code->value.' '.$result->devMessage : ''));
            foreach ($moved as $column) {
                if ($this->rowsNaming($column, $from) > 0) {
                    $left[] = $column.' still names person '.$id;
                }
            }
            foreach (array_diff($held, array_keys(self::LEFT), array_keys(self::REMOVED)) as $column) {
                if ($this->rowsNaming($column, $kept) === 0) {
                    $gone[] = $column.' of person '.$id;
                }
            }
            foreach ($named as $column => $count) {
                if ($this->rowsNaming($column, $from) !== $count) {
                    $stayed[] = $column.' of person '.$id;
                }
            }
        }

        $this->assertSame([], $left, 'No row of a moved column names a person merged.');
        $this->assertSame([], $gone, 'Every moved column names the person kept where it named the person merged.');
        $this->assertSame([], $stayed, 'Every column left on purpose still names the person merged where it did.');
    }

    /**
     * Give the world a row in the columns its sample set and its makings leave empty: every write of the contract
     * asked once as the system admin on the records the world chooses, so a column that keeps who acted names the
     * admin; a free month given and taken back by a person; and a person merged into another.
     *
     * @param  list<HolderAsker>  $askers  The world's askers.
     */
    private function fill(array $askers): void
    {
        foreach ($askers as $asker) {
            if ($asker->type !== HolderAsker::OPERATION || in_array($asker->method, ['GET', 'DELETE'], true)) {
                continue;
            }
            $values = $this->chosen($asker);
            if ($values === null) {
                continue;
            }
            try {
                $this->asAdmin($asker->operationId, $values, $asker->body);
            } catch (\LogicException) {
                // A write the world refuses, as one whose record is in another state, fills nothing.
            }
        }
        $people = $this->app->make(PersonRepository::class);
        $this->asSystem(function () use ($people): void {
            $giver = $people->create(new NewPerson('Free Month Giver'));
            $membership = (new Membership)->newQuery()->whereNull('canceled_at')->orderBy('id')->firstOrFail();
            $grants = $this->app->make(FreeMonthService::class);
            $grant = $grants->grant($membership, 1, 'Ran the open house.', ActedBy::person($giver), null);
            $this->assertInstanceOf(FreeMonthGrant::class, $grant);
            $this->assertInstanceOf(FreeMonthGrant::class, $grants->takeBack($grant, ActedBy::person($giver)));
            $into = $people->create(new NewPerson('Merged Into'));
            $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($into, $people->create(new NewPerson('Merged Away'))));
        });
    }

    /**
     * Give a person of the census's own a row in every person column the sample set and the writes leave empty:
     * the smallest row that names them, written in place. A record the world holds gains the person in the column
     * that keeps who acted (with the moment its checks pair with it, and no key beside); a record the world holds
     * none of is added with only the columns it requires, naming the world's first parent record.
     */
    private function giveEveryColumnARow(): void
    {
        $person = $this->asSystem(fn (): Person => $this->app->make(PersonRepository::class)->create(new NewPerson('Census Holder')));
        // Written for the person, as a job a person scheduled is, so the audit trail names them as the one it was for.
        $this->asSystem(function () use ($person): void {
            $this->writeRowsFor($person);
        }, $person->public_id);
    }

    /**
     * Write the rows of {@see self::giveEveryColumnARow()}, each naming the person.
     *
     * @param  Person  $person  The person the rows name.
     */
    private function writeRowsFor(Person $person): void
    {
        $id = $person->id;
        $now = $this->app->make(ClockInterface::class)->now();
        $at = $now->format(DATE_ATOM);
        $day = $now->format('Y-m-d');
        $later = $now->modify('+1 day')->format(DATE_ATOM);
        $ids = $this->app->make(PublicIdGenerator::class);
        $public = static fn (): string => $ids->next()->value;
        $first = static fn (string $table): int => (int) (DB::table($table)->orderBy('id')->value('id') ?? throw new \LogicException('The world holds no row of '.$table.'.'));
        $fingerprint = static fn (string $of): string => hash('sha256', 'personMergeCensus '.$of);
        $plugin = $first('plugins');

        // A record the world holds gains the person who acted.
        $changes = [
            ['broadcasts', ['ordered_by_person_id' => $id, 'ordered_by_integration_key_id' => null]],
            ['charges', ['ordered_by_person_id' => $id, 'ordered_by_integration_key_id' => null]],
            ['session_requests', ['ended_by_person_id' => $id, 'ended_by_integration_key_id' => null]],
            ['closures', ['lifted_by_person_id' => $id, 'lifted_by_integration_key_id' => null, 'lifted_at' => $at, 'reopening_announcement_id' => $first('announcements')]],
            ['discount_codes', ['for_person_id' => $id]],
            ['time_entries', ['corrected_by_person_id' => $id, 'corrected_by_integration_key_id' => null, 'corrected_at' => $at, 'correction_reason' => 'Left early.']],
            ['hardware', ['pointed_by_person_id' => $id, 'pointed_by_integration_key_id' => null, 'pointed_session_id' => $first('sessions'), 'pointed_at' => $at]],
            ['hardware', ['release_ordered_by_person_id' => $id, 'release_ordered_by_integration_key_id' => null]],
            ['hardware', ['unlock_started_by_person_id' => $id, 'unlock_started_by_integration_key_id' => null, 'unlock_started_at' => $at, 'unlock_ends_at' => $later]],
            ['household_members', ['added_by_person_id' => $id, 'added_by_integration_key_id' => null]],
            ['membership_invitations', ['person_id' => $id, 'accepted_at' => $at]],
            ['recovery_holds', ['released_by_person_id' => $id, 'released_by_integration_key_id' => null, 'released_at' => $at]],
            ['suspensions', ['lifted_by_person_id' => $id, 'lifted_by_integration_key_id' => null]],
        ];
        foreach ($changes as [$table, $values]) {
            $this->write($table, $values, $first($table));
        }

        // A record the world holds none of is added, naming the world's first parent.
        $directorySync = $this->write('directory_syncs', ['public_id' => $public(), 'plugin_id' => $plugin, 'channel_reference' => 'C0CENSUS', 'channel_name' => 'census', 'channel_private' => false, 'people_set' => 'goodStanding']);
        $importRun = $this->write('import_runs', ['public_id' => $public(), 'plugin_id' => $plugin, 'person_id' => $id, 'dry_run' => false, 'state' => 'finished', 'type' => 'full', 'made_count' => 0, 'changed_count' => 0, 'unchanged_count' => 0, 'unplaced_count' => 0, 'refused_count' => 0, 'possible_duplicate_count' => 0]);
        $purchase = $this->write('purchases', ['public_id' => $public(), 'type' => 'item', 'secret_fingerprint' => $fingerprint('purchase'), 'subject_type' => 'item', 'subject_reference' => 'census', 'subject_name' => 'Census item', 'quantity' => 1, 'address_digest' => $fingerprint('address'), 'saves_method' => false, 'currency' => 'USD', 'total_amount' => 0, 'credit_applied' => 0, 'expires_at' => $later, 'canceled_at' => $at, 'buyer_person_id' => $id, 'started_by_person_id' => $id]);
        $document = $first('documents');
        $rows = [
            'accounting_payees' => ['plugin_id' => $plugin, 'person_id' => $id, 'company' => '9130', 'type' => 'vendor', 'reference' => '58', 'name' => 'Census Holder', 'created_at' => $at, 'updated_at' => $at],
            'accounting_postings' => ['public_id' => $public(), 'plugin_id' => $plugin, 'record_type' => 'payment', 'record_id' => $public(), 'day' => $day, 'currency' => 'USD', 'amount' => 100, 'person_id' => $id, 'state' => 'posted', 'tries' => 1, 'request_id' => 'census', 'created_at' => $at, 'updated_at' => $at],
            'access_records' => ['public_id' => $public(), 'action' => 'unlock', 'allowed' => true, 'agreements_not_asked' => false, 'checked_at' => $at, 'unlocked_until' => $later, 'unlocked_by_person_id' => $id],
            'agreement_signatures' => ['public_id' => $public(), 'person_id' => $id, 'document_version_id' => $first('document_versions'), 'place' => 'onboarding', 'name_as_signed' => 'Census Holder', 'signed_at' => $at, 'signed_by_guardian_not_on_record' => false, 'pointed_by_person_id' => $id],
            'agreement_announcements' => ['person_id' => $id, 'document_id' => $document, 'sign_again_by' => $day, 'moment' => 'census', 'announced_at' => $at],
            'app_data' => ['public_id' => $public(), 'person_id' => $id, 'client_id' => DB::table('oauth_clients')->orderBy('public_id')->value('public_id'), 'data' => '{}'],
            'backup_runs' => ['batch' => 'census', 'type' => 'backup', 'contents' => 'database', 'outcome' => 'succeeded', 'for_person_id' => $person->public_id, 'started_at' => $at, 'finished_at' => $at],
            'billing_run_rows' => ['public_id' => $public(), 'on_day' => $day, 'payer_person_id' => $id, 'outcome' => 'charged', 'words' => 'Charged.', 'written_at' => $at],
            'broadcast_recipients' => ['public_id' => $public(), 'broadcast_id' => $first('broadcasts'), 'person_id' => $id, 'channel' => 'email', 'destination' => 'census.holder@example.org', 'created_at' => $at],
            'calendar_feeds' => ['public_id' => $public(), 'person_id' => $id, 'fingerprint' => $fingerprint('calendar')],
            'chat_accounts' => ['public_id' => $public(), 'person_id' => $id, 'plugin_id' => $plugin, 'account' => 'UCENSUS1', 'linked_by' => 'hand'],
            'checkouts' => ['public_id' => $public(), 'person_id' => $id, 'started_by_person_id' => $id, 'plugin_id' => $plugin, 'purpose' => 'savedMethod', 'charge_reference' => 'census', 'amount' => 0, 'currency' => 'USD', 'description' => 'Save a card', 'method_saving' => 'save', 'secret_fingerprint' => $fingerprint('checkout'), 'attempt_address' => '192.0.2.1', 'attempt_signed_in' => true],
            'session_request_messages' => ['public_id' => $public(), 'session_request_id' => $first('session_requests'), 'written_by_person_id' => $id, 'written_as' => 'admin', 'text' => 'Which shop?'],
            'credit_payouts' => ['public_id' => $public(), 'credit_payout_order_id' => $first('credit_payout_orders'), 'confirmed_by_person_id' => $id],
            'credit_releases' => ['public_id' => $public(), 'credit_id' => $first('credits'), 'reason' => 'Released.', 'released_by_person_id' => $id],
            'credit_voids' => ['public_id' => $public(), 'credit_id' => $first('credits'), 'reason' => 'Voided.', 'voided_by_person_id' => $id],
            'directory_sync_additions' => ['public_id' => $public(), 'directory_sync_id' => $directorySync, 'person_id' => $id, 'account' => 'UCENSUS1', 'added_at' => $at],
            'directory_sync_refusals' => ['public_id' => $public(), 'directory_sync_id' => $directorySync, 'person_id' => $id, 'change' => 'add', 'created_at' => $at],
            'discount_redemptions' => ['public_id' => $public(), 'discount_code_id' => $first('discount_codes'), 'person_id' => $id, 'order_type' => 'purchase', 'order_reference' => 'census'],
            'session_listings' => ['public_id' => $public(), 'session_id' => $first('sessions'), 'plugin_id' => $plugin, 'by_hand' => true, 'round' => 1, 'posted_by_person_id' => $id],
            'session_pay_shares' => ['public_id' => $public(), 'session_id' => $first('sessions'), 'person_id' => $id, 'percent' => 100],
            'exports' => ['public_id' => $public(), 'person_id' => $id, 'report_key' => 'census', 'report_run' => 'census', 'path' => 'download', 'sent_to' => 'census', 'row_count' => 0, 'people_count' => 0],
            'feedback_reports' => ['public_id' => $public(), 'person_id' => $id, 'report_uuid' => (string) Str::uuid(), 'type' => 'bug', 'message' => 'The page is blank.', 'url' => 'https://frontend.localhost/', 'widget_version' => '1', 'opened_at' => $at, 'sent_at' => $at, 'errors' => [], 'requests' => [], 'pages' => [], 'attachments' => [], 'closed_at' => $at, 'closed_as' => 'done', 'closed_by_person_id' => $id],
            'import_links' => ['public_id' => $public(), 'plugin_id' => $plugin, 'type' => 'person', 'source_reference' => 'census', 'person_id' => $id],
            'import_unplaced_records' => ['import_run_id' => $importRun, 'person_id' => $id, 'type' => 'person', 'source_reference' => 'census', 'reason' => 'No match.', 'not_placed' => true],
            'imported_member_notices' => ['person_id' => $id, 'notification_key' => 'census', 'number' => 1, 'sent_at' => $at],
            'log_entries' => ['public_id' => $public(), 'at' => $at, 'level' => 'info', 'message' => 'census', 'person_id' => $person->public_id, 'context' => '{}'],
            'messages' => ['public_id' => $public(), 'person_id' => $id, 'channel' => 'email', 'address' => 'census.holder@example.org', 'state' => 'sent', 'state_changed_at' => $at, 'parameters' => '{}', 'dedupe_key' => 'census', 'test' => false],
            'external_sales' => ['public_id' => $public(), 'plugin_id' => $plugin, 'person_id' => $id, 'provider_reference' => 'census', 'sold_at' => $at, 'sold_on' => $day, 'currency' => 'USD', 'amount' => 100, 'channel' => 'register'],
            'passkeys' => ['public_id' => $public(), 'person_id' => $id, 'name' => 'Phone', 'credential_id' => 'census', 'credential' => ['type' => 'public-key'], 'origin' => 'https://server.localhost'],
            'person_gravatars' => ['public_id' => $public(), 'person_id' => $id, 'address_hash' => $fingerprint('gravatar'), 'checked_at' => $at],
            'person_notes' => ['public_id' => $public(), 'person_id' => $id, 'text' => 'Census.'],
            'phone_confirmation_codes' => ['public_id' => $public(), 'person_id' => $id, 'number_fingerprint' => $fingerprint('phone'), 'asked_at' => $at, 'expires_at' => $later, 'wrong_answers' => 0],
            'purchase_lines' => ['public_id' => $public(), 'purchase_id' => $purchase, 'person_id' => $id, 'position' => 1, 'type' => 'fee', 'for_reference' => 'census', 'words' => 'Fee', 'list_amount' => 0, 'adjustments' => [], 'taxes' => [], 'discountable' => false],
            'task_notes' => ['public_id' => $public(), 'task_list_key' => 'goneQuiet', 'record_type' => 'person', 'record_reference' => $person->public_id, 'person_id' => $id, 'text' => 'Called.'],
            'task_assignments' => ['public_id' => $public(), 'task_list_key' => 'goneQuiet', 'record_type' => 'person', 'record_reference' => $person->public_id, 'person_id' => $id, 'assigned_at' => $at],
            'task_resolutions' => ['public_id' => $public(), 'task_list_key' => 'systemFaults', 'record_type' => 'logEntry', 'record_reference' => 'census', 'resolved_by_person_id' => $id, 'resolved_at' => $at],
            'reimbursement_requests' => ['public_id' => $public(), 'person_id' => $id, 'session_id' => $first('sessions'), 'amount' => 100, 'currency' => 'USD', 'description' => 'Glue.', 'method' => 'paidOut', 'ended_at' => $at, 'ended_as' => 'declined', 'ended_by_person_id' => $id, 'end_reason' => 'Not for the class.'],
            'refund_orders' => ['public_id' => $public(), 'payment_id' => $first('payments'), 'charge_id' => $first('charges'), 'plugin_id' => $plugin, 'person_id' => $id, 'amount' => 100, 'currency' => 'USD', 'reason' => 'Asked.', 'ordered_at' => $at, 'ordered_by_person_id' => $id, 'state' => 'ordered', 'confirmed_at' => $at, 'confirmed_by_person_id' => $id, 'moves_paid_through_back' => false, 'credit_amount' => 0, 'credit_on_failure' => false],
            'registration_messages' => ['public_id' => $public(), 'registration_id' => $first('registrations'), 'written_by_person_id' => $id, 'written_as' => 'admin', 'arrived_by' => 'portal', 'text' => 'See you there.', 'attachments_dropped' => 0],
            'renewal_resumptions' => ['public_id' => $public(), 'membership_id' => $first('memberships'), 'resumed_by_person_id' => $id],
            'sign_in_links' => ['public_id' => $public(), 'person_id' => $id, 'type' => 'signIn', 'fingerprint' => $fingerprint('signInLink'), 'expires_at' => $later],
            'signature_requests' => ['public_id' => $public(), 'check_in_id' => $first('check_ins'), 'person_id' => $id, 'document_id' => $document, 'delivery' => 'email', 'address_typed' => false, 'sent_to_address' => 'census.holder@example.org', 'sent_to_person_id' => $id, 'made_by_person_id' => $id, 'expires_at' => $later],
            'single_purpose_links' => ['public_id' => $public(), 'person_id' => $id, 'type' => 'manageSubscriptions', 'subject' => 'census', 'fingerprint' => $fingerprint('singlePurposeLink'), 'expires_at' => $later],
            'source_roll_writes' => ['plugin_id' => $plugin, 'person_id' => $id, 'membership_id' => $first('memberships'), 'wanted' => 'active', 'outcome' => 'written', 'recorded_at' => $at],
            'text_consents' => ['public_id' => $public(), 'person_id' => $id, 'phone' => '+18135550100', 'wording' => 'Texts from the space.', 'wording_version' => '1', 'place' => 'portal', 'given_at' => $at],
            'unit_releases' => ['public_id' => $public(), 'item_unit_id' => $first('item_units'), 'recurring_item_id' => $first('recurring_items'), 'confirmed_at' => $at, 'confirmed_by_person_id' => $id],
            'unlinked_chat_accounts' => ['public_id' => $public(), 'person_id' => $id, 'plugin_id' => $plugin, 'account' => 'UCENSUS2'],
        ];
        foreach ($rows as $table => $values) {
            $this->write($table, $values);
        }
    }

    /**
     * Write one row as the part that keeps the table writes it: a record through its audited model, and a row of a working table through the working store.
     *
     * @param  string  $table  The table.
     * @param  array<string, mixed>  $values  The row's values, or the values changed.
     * @param  ?int  $id  The row changed; a new row where null.
     * @return int The row's key.
     */
    private function write(string $table, array $values, ?int $id = null): int
    {
        $working = WorkingTable::tryFrom($table);
        if ($working !== null) {
            return $this->app->make(WorkingStore::class)->write($working, static function (Builder $query) use ($values, $id): int {
                if ($id === null) {
                    return $query->insertGetId($values);
                }
                $query->where('id', $id)->update($values);

                return $id;
            });
        }
        $models = array_filter(AuditedModelCensus::applicationModels(), static fn (string $model): bool => (new $model)->getTable() === $table);
        $model = array_values($models)[0] ?? throw new \LogicException('No record model keeps '.$table.'.');

        // A record is saved inside a transaction, so its audit entry commits with it.
        return DB::transaction(static function () use ($model, $values, $id): int {
            $row = $id === null ? new $model : (new $model)->newQuery()->whereKey($id)->sole();
            $row->forceFill($values)->save();

            return (int) $row->getKey();
        });
    }

    /**
     * People who between them hold a row in every column, chosen greedily: each the one who holds a row in the
     * most of the columns left, the lowest row key of a tie.
     *
     * @param  list<string>  $columns  The columns, as `table.column`.
     * @param  array<string, list<int>>  $holders  Who holds a row in each.
     * @return list<int>
     */
    private function covering(array $columns, array $holders): array
    {
        $chosen = [];
        while ($columns !== []) {
            $counts = [];
            foreach ($columns as $column) {
                foreach ($holders[$column] as $person) {
                    $counts[$person] = ($counts[$person] ?? 0) + 1;
                }
            }
            if ($counts === []) {
                throw new \LogicException('A column to cover holds a row of nobody.');
            }
            $most = max($counts);
            $people = array_keys(array_filter($counts, static fn (int $count): bool => $count === $most));
            sort($people);
            $chosen[] = $people[0];
            $columns = array_values(array_filter($columns, static fn (string $column): bool => ! in_array($people[0], $holders[$column], true)));
        }

        return $chosen;
    }

    /**
     * Run some work as the system, as a job does.
     *
     * @template TAnswer
     *
     * @param  \Closure(): TAnswer  $work  The work.
     * @param  ?string  $forPersonId  The public id of the person the work is for, as one who scheduled a job; none where null.
     * @return TAnswer
     */
    private function asSystem(\Closure $work, ?string $forPersonId = null): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'personMergeCensus', forPersonId: $forPersonId), $work);
    }

    /**
     * Every column of the schema that refers to a person, as `table.column`: a foreign key to `people`, or a
     * column named `person_id` or ending `_person_id`.
     *
     * @return list<string>
     */
    private function personColumns(): array
    {
        /** @var list<object{name: string}> $rows */
        $rows = DB::select(<<<'SQL'
            SELECT referring.relname || '.' || attribute.attname AS name
            FROM pg_constraint foreign_key
            JOIN pg_class referring ON referring.oid = foreign_key.conrelid
            JOIN pg_class referred ON referred.oid = foreign_key.confrelid
            JOIN pg_namespace space ON space.oid = referring.relnamespace
            JOIN pg_attribute attribute ON attribute.attrelid = foreign_key.conrelid AND attribute.attnum = ANY (foreign_key.conkey)
            WHERE foreign_key.contype = 'f' AND referred.relname = 'people' AND space.nspname = current_schema()
            UNION
            SELECT table_name || '.' || column_name
            FROM information_schema.columns
            WHERE table_schema = current_schema() AND (column_name = 'person_id' OR column_name LIKE '%\_person\_id')
            ORDER BY 1
            SQL);

        return array_map(static fn (object $row): string => $row->name, $rows);
    }

    /**
     * The people, standing and not merged, who hold a row in each column.
     *
     * @param  list<string>  $columns  The columns, as `table.column`.
     * @return array<string, list<int>>
     */
    private function holdersOf(array $columns): array
    {
        $holders = [];
        foreach ($columns as $column) {
            [$table, $name] = explode('.', $column);
            $holders[$column] = array_values(array_map('intval', DB::table($table)->join('people as holder', 'holder.'.$this->namingKey($column), '=', $table.'.'.$name)
                ->whereNull('holder.merged_into_person_id')->distinct()->pluck('holder.id')->all()));
        }

        return $holders;
    }

    /**
     * How many rows of a column name a person.
     *
     * @param  string  $column  The column, as `table.column`.
     * @param  Person  $person  The person.
     */
    private function rowsNaming(string $column, Person $person): int
    {
        [$table, $name] = explode('.', $column);

        return DB::table($table)->where($name, $this->namingKey($column) === 'id' ? $person->id : $person->public_id)->count();
    }

    /**
     * The column of `people` that a person column holds: `public_id` for one of text, as the system log and a
     * backup run keep the person they name, and `id` for every other.
     *
     * @param  string  $column  The column, as `table.column`.
     */
    private function namingKey(string $column): string
    {
        [$table, $name] = explode('.', $column);
        $type = DB::table('information_schema.columns')->whereRaw('table_schema = current_schema()')->where('table_name', $table)->where('column_name', $name)->value('data_type');

        return $type === 'text' ? 'public_id' : 'id';
    }
}

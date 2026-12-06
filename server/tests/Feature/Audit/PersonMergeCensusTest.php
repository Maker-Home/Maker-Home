<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Memberships\FreeMonthGrant;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\FreeMonthService;
use App\Support\ActedBy;
use App\Support\Audit\Actor;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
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
 * the people who between them hold a row in every moved column are each merged into a new person, and after
 * each merge no row of any moved column names the person merged. A moved column the world holds no row in
 * fails, naming it, so the world is given one by the fixture that makes it.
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

    /** The person columns whose rows a merge removes where they would say nothing or twice what another says, each with why. */
    private const array REMOVED = [
        'authenticators.person_id' => 'A second factor belongs to a sign-in, and the merged person\'s is removed where their sign-in is not the one kept.',
        'recovery_codes.person_id' => 'Recovery codes belong to a sign-in, and the merged person\'s are removed where their sign-in is not the one kept.',
    ];

    /**
     * The moved columns the world holds no row in yet, so the part's own test of its merge still proves each. A
     * column leaves the list when the world is given a row in it, and the part's test of its merge goes with it.
     */
    private const array NOT_IN_THE_WORLD = [
        'access_records.unlocked_by_person_id',
        'agreement_announcements.person_id',
        'agreement_signatures.pointed_by_person_id',
        'app_data.person_id',
        'billing_run_rows.payer_person_id',
        'broadcast_recipients.person_id',
        'broadcasts.ordered_by_person_id',
        'calendar_feeds.person_id',
        'charges.ordered_by_person_id',
        'chat_accounts.person_id',
        'checkouts.person_id',
        'checkouts.started_by_person_id',
        'class_requests.ended_by_person_id',
        'closures.lifted_by_person_id',
        'credit_payouts.confirmed_by_person_id',
        'credit_releases.released_by_person_id',
        'directory_sync_additions.person_id',
        'directory_sync_refusals.person_id',
        'discount_codes.for_person_id',
        'discount_redemptions.person_id',
        'event_listings.posted_by_person_id',
        'event_pay_shares.person_id',
        'event_time_entries.corrected_by_person_id',
        'exports.person_id',
        'feedback_reports.closed_by_person_id',
        'feedback_reports.person_id',
        'hardware.pointed_by_person_id',
        'hardware.release_ordered_by_person_id',
        'hardware.unlock_started_by_person_id',
        'household_members.added_by_person_id',
        'import_links.person_id',
        'import_runs.person_id',
        'import_unplaced_records.person_id',
        'imported_member_notices.person_id',
        'membership_invitations.person_id',
        'messages.person_id',
        'outside_sales.person_id',
        'passkeys.person_id',
        'person_gravatars.person_id',
        'phone_confirmation_codes.person_id',
        'purchase_lines.person_id',
        'purchases.buyer_person_id',
        'purchases.started_by_person_id',
        'queue_item_notes.person_id',
        'queue_item_takes.person_id',
        'recovery_holds.released_by_person_id',
        'refund_orders.confirmed_by_person_id',
        'refund_orders.ordered_by_person_id',
        'refund_orders.person_id',
        'registration_messages.written_by_person_id',
        'renewal_resumptions.resumed_by_person_id',
        'sign_in_links.person_id',
        'signature_requests.made_by_person_id',
        'signature_requests.person_id',
        'signature_requests.sent_to_person_id',
        'single_purpose_links.person_id',
        'source_roll_writes.person_id',
        'suspensions.lifted_by_person_id',
        'text_consents.person_id',
        'unit_releases.confirmed_by_person_id',
        'untied_chat_accounts.person_id',
    ];

    public function test_a_merge_moves_every_row_of_every_person_column_to_the_person_kept(): void
    {
        $this->fill($this->world());
        $columns = $this->personColumns();
        $this->assertSame([], array_values(array_diff(array_keys(self::LEFT), $columns)), 'Every column left on purpose is there.');
        $moved = array_values(array_diff($columns, array_keys(self::LEFT)));
        $holders = $this->holdersOf($moved);
        $empty = array_values(array_filter($moved, static fn (string $column): bool => $holders[$column] === []));

        $people = $this->app->make(PersonRecords::class);
        $signIns = $this->app->make(SignInAddresses::class);
        $merger = $this->app->make(PersonMerger::class);
        $left = [];
        $gone = [];
        foreach ($this->covering(array_values(array_diff($moved, $empty)), $holders) as $id) {
            $from = (new Person)->newQuery()->whereKey($id)->sole();
            $held = array_values(array_filter($moved, static fn (string $column): bool => in_array($id, $holders[$column], true)));
            $kept = $this->asSystem(static fn (): Person => $people->create(new NewPerson($from->legal_name, $from->date_of_birth === null ? null : new \DateTimeImmutable($from->date_of_birth))));

            // The person kept is new, with the merged one's legal name and date of birth, so no part refuses the two.
            $answer = $this->asSystem(static fn (): Person|Refusal => $merger->merge($kept, $from, $signIns->of($from) === null ? null : $from));

            $this->assertInstanceOf(Person::class, $answer, 'Person '.$id.' is merged: '.($answer instanceof Refusal ? $answer->code->value.' '.$answer->devMessage : ''));
            foreach ($moved as $column) {
                [$table, $name] = explode('.', $column);
                if (DB::table($table)->where($name, $id)->exists()) {
                    $left[] = $column.' still names person '.$id;
                }
            }
            foreach ($held as $column) {
                [$table, $name] = explode('.', $column);
                if (! isset(self::REMOVED[$column]) && ! DB::table($table)->where($name, $kept->id)->exists()) {
                    $gone[] = $column.' of person '.$id;
                }
            }
        }

        $this->assertSame([], $left, 'No row of a moved column names a person merged.');
        $this->assertSame([], $gone, 'Every moved column names the person kept where it named the person merged.');
        $this->assertSame(self::NOT_IN_THE_WORLD, $empty, 'Every moved column but those listed holds a row in the world, and every one listed holds none.');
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
        $people = $this->app->make(PersonRecords::class);
        $this->asSystem(function () use ($people): void {
            $giver = $people->create(new NewPerson('Free Month Giver'));
            $membership = (new Membership)->newQuery()->whereNull('canceled_at')->orderBy('id')->firstOrFail();
            $grants = $this->app->make(FreeMonthService::class);
            $grant = $grants->give($membership, 1, 'Ran the open house.', ActedBy::person($giver), null);
            $this->assertInstanceOf(FreeMonthGrant::class, $grant);
            $this->assertInstanceOf(FreeMonthGrant::class, $grants->takeBack($grant, ActedBy::person($giver)));
            $into = $people->create(new NewPerson('Merged Into'));
            $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($into, $people->create(new NewPerson('Merged Away'))));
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
     * @return TAnswer
     */
    private function asSystem(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'personMergeCensus'), $work);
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
            $holders[$column] = array_values(array_map('intval', DB::table($table)->join('people as holder', 'holder.id', '=', $table.'.'.$name)
                ->whereNull('holder.merged_into_person_id')->distinct()->pluck('holder.id')->all()));
        }

        return $holders;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Enums\Notifications\Channel;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryClosure;
use App\Services\Notifications\MessageDelivery;
use App\Services\Notifications\MessageRecords;
use App\Services\Recovery\RecoveryClosures;
use App\Services\Recovery\RecoveryHolds;
use App\Services\Recovery\RecoveryNotices;
use App\Support\ActedBy;
use App\Support\Notifications\Destination;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\TransportDestination;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeActorContext;

/**
 * The lists of cases and of a case's messages are kept before their pages are cut (docs/design.md API-5,
 * PAY-35, PAY-22, PAY-26): the board and a person's list kept to standings give full pages, every case
 * that stands so and none that does not; a case's messages leave out one that went to no person by their
 * query; a page kept to standings costs the same statements however many cases a person has; a case in
 * every standing stays on the pages of its own standing alone; and a case an admin closed is no candidate
 * of a list that does not ask for ended cases, so where it stands is not asked.
 */
final class RecoveryListPagesTest extends RecoveryTestCase
{
    /** What an admin of the board holds. */
    private const array ADMIN = [Permission::MoneyRecoveryCaseView, Permission::MoneyRecoveryCaseHold, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyAccountView, Permission::MessagesMessageView];

    public function test_the_board_and_a_person_s_list_kept_to_standings_give_full_pages_of_every_case_that_stands_so(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $payer = $this->people->person();
        $waiting = [];
        $held = [];
        foreach (range(1, 4) as $made) {
            $waiting[] = $this->donationCase($payer, 100 + $made);
            $case = $this->donationCase($payer, 200 + $made);
            DB::transaction(fn (): mixed => $this->app->make(RecoveryHolds::class)->hold($case, ActedBy::person($admin), 'A hardship.', $this->ledgerRows->day(5)));
            $held[] = $case;
        }
        $ids = static fn (array $cases): array => array_map(static fn (RecoveryCase $case): string => $case->public_id, $cases);

        $board = $this->pages('/api/v1/recoveryCases?status=waitingOnMember&type=donation&limit=3', $as);
        $theirs = $this->pages('/api/v1/people/'.$payer->public_id.'/recoveryCases?status=waitingOnMember&limit=3', $as);
        $theirsHeld = $this->pages('/api/v1/people/'.$payer->public_id.'/recoveryCases?status=withAdmins&limit=1', $as);

        $this->assertFullPages($board, 3);
        $this->assertFullPages($theirs, 3);
        $this->assertFullPages($theirsHeld, 1);
        $onBoard = array_merge(...$board);
        $this->assertSame($ids($waiting), array_values(array_intersect($onBoard, [...$ids($waiting), ...$ids($held)])), 'Every waiting case, the oldest first, and no held one.');
        $this->assertSame(array_reverse($ids($waiting)), array_merge(...$theirs), 'A person\'s list holds their waiting cases alone, the newest first.');
        $this->assertSame([[$held[3]->public_id], [$held[2]->public_id], [$held[1]->public_id], [$held[0]->public_id]], $theirsHeld, 'One case a page, the waiting ones between skipped.');
    }

    public function test_a_page_kept_to_standings_costs_the_same_statements_however_many_cases_a_person_has(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $payer = $this->people->person();
        foreach (range(1, 2) as $made) {
            $this->donationCase($payer, 100 + $made);
        }
        $path = '/api/v1/people/'.$payer->public_id.'/recoveryCases?status=waitingOnMember&limit=2';
        $page = fn (): TestResponse => $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonCount(2, 'items');
        $page();
        $few = $this->statementsOf($page);
        foreach (range(1, 5) as $made) {
            $this->donationCase($payer, 300 + $made);
        }

        $this->assertSame($few, $this->statementsOf($page), 'Seven cases cost a page what two do: their standings are asked in one batch.');
    }

    public function test_a_case_in_every_standing_is_on_the_pages_of_its_own_standing_alone(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $payer = $this->people->person();
        ['invoice' => $chargedInvoice, 'charge' => $charge] = $this->chargedInvoice($this->people->person(), 'tryAgainLater');
        $made = ['retrying' => [$this->openCase($chargedInvoice, $charge)], 'waitingOnMember' => [], 'withAdmins' => [], 'recovered' => [], 'ended' => []];
        foreach (range(1, 2) as $round) {
            $made['waitingOnMember'][] = $this->donationCase($payer, 100 + $round);
            $held = $this->donationCase($payer, 200 + $round);
            DB::transaction(fn (): mixed => $this->app->make(RecoveryHolds::class)->hold($held, ActedBy::person($admin), 'A hardship.', $this->ledgerRows->day(5)));
            $made['withAdmins'][] = $held;
            $paidInvoice = $this->ledgerRows->invoice($payer, [300 + $round], InvoiceLineType::Donation, forId: $this->unknownId()->value);
            $paid = $this->openCase($paidInvoice, null);
            $this->paidExternally($paidInvoice, 300 + $round);
            $made['recovered'][] = $paid;
            $made['ended'][] = $this->closed($this->donationCase($payer, 400 + $round), $admin);
        }
        $paidAfter = $this->ledgerRows->invoice($payer, [500], InvoiceLineType::Donation, forId: $this->unknownId()->value);
        $made['ended'][] = $this->closed($this->openCase($paidAfter, null), $admin);
        $this->paidExternally($paidAfter, 500);
        $mine = array_merge(...array_values(array_map(static fn (array $cases): array => array_map(static fn (RecoveryCase $case): string => $case->public_id, $cases), $made)));

        foreach ($made as $standing => $cases) {
            $ids = array_map(static fn (RecoveryCase $case): string => $case->public_id, $cases);
            $board = $this->pages('/api/v1/recoveryCases?status='.$standing.'&limit=1', $as);
            $this->assertFullPages($board, 1);
            $this->assertSame($ids, array_values(array_intersect(array_merge(...$board), $mine)), 'The board kept to '.$standing.' holds each case that stands so, the oldest first, and no other of these.');
            if ($standing !== 'retrying') {
                $theirs = $this->pages('/api/v1/people/'.$payer->public_id.'/recoveryCases?status='.$standing.'&limit=1', $as);
                $this->assertSame(array_map(static fn (string $id): array => [$id], array_reverse($ids)), $theirs, 'The payer\'s list kept to '.$standing.': one case a page, the newest first.');
            }
        }
        $open = $this->pages('/api/v1/recoveryCases?status=retrying,waitingOnMember,withAdmins,recovered&limit=2', $as);
        $this->assertFullPages($open, 2);
        $this->assertEqualsCanonicalizing(array_map(static fn (RecoveryCase $case): string => $case->public_id, [...$made['retrying'], ...$made['waitingOnMember'], ...$made['withAdmins'], ...$made['recovered']]), array_values(array_intersect(array_merge(...$open), $mine)), 'Every standing but ended keeps no closed case, one paid after it was closed included.');
    }

    public function test_a_closed_case_adds_nothing_to_a_list_of_open_standings(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $payer = $this->people->person();
        foreach (range(1, 2) as $made) {
            $this->donationCase($payer, 100 + $made);
        }
        $path = '/api/v1/recoveryCases?status=waitingOnMember,withAdmins&type=donation&limit=2';
        $page = fn (): TestResponse => $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
        $page();
        $few = $this->statementsOf($page);
        $closed = [];
        foreach (range(1, 3) as $made) {
            $closed[] = $this->closed($this->donationCase($payer, 200 + $made), $admin)->id;
        }
        $asked = [];
        DB::listen(static function (QueryExecuted $statement) use (&$asked): void {
            if (str_contains($statement->sql, 'from "recovery_case_lines"') && str_contains($statement->sql, '"recovery_case_id" in')) {
                array_push($asked, ...$statement->bindings);
            }
        });

        $this->assertSame($few, $this->statementsOf($page), 'Three closed cases cost the page nothing.');
        $this->assertSame([], array_values(array_intersect($closed, array_map(intval(...), $asked))), 'Where a closed case stands is not asked.');
    }

    public function test_a_case_s_messages_leave_out_one_that_went_to_no_person_by_their_query_and_give_full_pages(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $payer = $this->people->person();
        $other = $this->people->person();
        $case = $this->donationCase($payer, 900);
        $first = $this->recordMessage($case, Recipient::person($payer), Channel::Email, new Destination('payer@example.org', null, null), 'one');
        $second = $this->recordMessage($case, Recipient::person($other), Channel::Email, new Destination('other@example.org', null, null), 'two');
        $destination = new TransportDestination($this->unknownId(), 'placeholderChannel');
        $this->recordMessage($case, Recipient::destination($destination), Channel::ChatChannel, new Destination(null, $destination->destination, null), 'three');
        $fourth = $this->recordMessage($case, Recipient::person($payer), Channel::Email, new Destination('payer@example.org', null, null), 'four');

        $pages = $this->pages('/api/v1/recoveryCases/'.$case->public_id.'/messages?limit=1', $as);

        $this->assertSame([[$fourth->public_id], [$second->public_id], [$first->public_id]], $pages, 'One message a page, the newest first, the one to a destination left out by the query and another person on the plan kept, as before.');
    }

    /**
     * A case of a donation a payer never paid, with no saved method, so it waits on them.
     *
     * @param  Person  $payer  The payer.
     * @param  int  $amount  The donation, in minor units.
     */
    private function donationCase(Person $payer, int $amount): RecoveryCase
    {
        return $this->openCase($this->ledgerRows->invoice($payer, [$amount], InvoiceLineType::Donation, forId: $this->unknownId()->value), null);
    }

    /**
     * A case closed by an admin.
     *
     * @param  RecoveryCase  $case  The case, open.
     * @param  Person  $admin  The admin who closes it.
     */
    private function closed(RecoveryCase $case, Person $admin): RecoveryCase
    {
        $closure = DB::transaction(fn (): mixed => $this->app->make(RecoveryClosures::class)->close($case, ActedBy::person($admin), 'Settled in person.'));
        $this->assertInstanceOf(RecoveryClosure::class, $closure);

        return $case;
    }

    /**
     * An invoice paid in full by a check recorded by hand.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  int  $amount  What it owes, in minor units.
     */
    private function paidExternally(Invoice $invoice, int $amount): void
    {
        $this->assertInstanceOf(Payment::class, $this->ledger()->recordExternalPayment($invoice, $this->ledgerRows->money($amount), LedgerExternalMethod::Check, $this->ledgerRows->day(0), null, ActedBy::system()));
    }

    /**
     * Record a message about a case, as the notifier records one it hands over.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  Recipient  $recipient  Whom it went to.
     * @param  Channel  $channel  The channel.
     * @param  Destination  $destination  Where it went.
     * @param  string  $origin  What tells it from the case's other messages.
     * @return Message The message recorded.
     */
    private function recordMessage(RecoveryCase $case, Recipient $recipient, Channel $channel, Destination $destination, string $origin): Message
    {
        $message = $this->actors->actingAs(FakeActorContext::job('queuedJob:test'), fn (): mixed => $this->app->make(MessageRecords::class)->record(
            RecoveryNotices::PAYMENT_PROBLEM,
            $recipient,
            $channel,
            $destination,
            ['name' => 'Sample Person', 'caseId' => $case->public_id],
            MessageDelivery::dedupeKey($case->public_id.'.'.$origin, RecoveryNotices::PAYMENT_PROBLEM, $recipient, $channel),
        ));
        $this->assertInstanceOf(Message::class, $message);

        return $message;
    }

    /**
     * Every page of a list, each as the ids of its items, read by following its cursor.
     *
     * @param  string  $path  The list's path, with its query.
     * @param  array<string, string>  $headers  The caller.
     * @return list<list<string>>
     */
    private function pages(string $path, array $headers): array
    {
        $pages = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $path.($cursor === null ? '' : '&cursor='.rawurlencode($cursor)), headers: $headers)->assertStatus(200);
            $pages[] = array_values(array_map(static fn (mixed $item): string => is_array($item) ? (string) $item['id'] : '', (array) $page->json('items')));
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);

        return $pages;
    }

    /**
     * That every page but the last holds as many items as the limit, and the last holds at least one
     * where there are any.
     *
     * @param  list<list<string>>  $pages  The pages.
     * @param  int  $size  The limit asked.
     */
    private function assertFullPages(array $pages, int $size): void
    {
        foreach (array_slice($pages, 0, -1) as $page) {
            $this->assertCount($size, $page, 'Every page but the last is full.');
        }
        if (count($pages) > 1) {
            $this->assertNotSame([], $pages[count($pages) - 1], 'No empty page follows the last item.');
        }
    }

    /**
     * How many statements a call runs.
     *
     * @param  \Closure(): mixed  $call  The call.
     */
    private function statementsOf(\Closure $call): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $call();

        return $count;
    }
}

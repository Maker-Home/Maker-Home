<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\People\SignInAddressResult;
use App\Enums\People\SuppressionReason;
use App\Models\Memberships\Membership;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Services\Billing\BillingNotices;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\LedgerNotices;
use App\Services\Notifications\CatalogueNotifier;
use App\Services\Notifications\SuppressionListService;
use App\Services\Recovery\RecoveryNotices;
use App\Services\Recovery\RecoveryReminders;
use App\Support\Billing\CardExpiringReason;
use App\Support\Billing\NoSavedMethodReason;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\People\UpdateDetailsRequest;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\ScriptedReason;
use Tests\Support\Notifications\TransportOutbox;

/**
 * The notices about a person's own payments that go to both of their addresses (docs/design.md NTF-9,
 * MEM-21, MSG-6), sent through the real notifier to an email transport that keeps what it carries: where a
 * payer has a confirmed address for messages beside the address they sign in with, a payment that failed
 * (the first notice of its case, an admin's reminder and the final notice before access ends) and a saved
 * card about to expire or expired reach both; a second address not yet confirmed is sent none of them, and
 * the sign-in address is; a payer with one address is sent each once; an address on the do-not-send list
 * is passed over and the other still hears; a receipt, and a notice about money that is not one of these,
 * go to the address for messages alone; and a payer with no sign-in address is told as before.
 */
final class PaymentNoticesToBothAddressesTest extends RecoveryTestCase
{
    private TransportOutbox $outbox;

    /** @var ?array{membership: Membership, payer: Person, adult: Person} The family of the final notice. */
    private ?array $family = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->outbox = new TransportOutbox;
        $this->swap(TransportOutbox::class, $this->outbox);
        $this->swap(Notifier::class, $this->app->make(CatalogueNotifier::class));
        $reason = new ScriptedReason;
        $this->swap(CardExpiringReason::class, $reason);
        $this->swap(NoSavedMethodReason::class, $reason);
        $abilities = ['carriesEmail'];
        $name = $this->folders->place([...RecordingTransport::placedWith($abilities), 'abilities' => $abilities, 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->enable($name);
    }

    /**
     * The ways a payer is told of a payment that failed, and of a saved card.
     *
     * @return array<string, array{0: string}>
     */
    public static function paymentNotices(): array
    {
        return [
            'the first notice of a case' => ['firstNotice'],
            'an admin\'s reminder' => ['reminder'],
            'the final notice before access ends' => ['finalNotice'],
            'a card about to expire' => [BillingNotices::CARD_EXPIRING],
            'a card that has expired' => [BillingNotices::CARD_EXPIRED],
        ];
    }

    #[DataProvider('paymentNotices')]
    public function test_each_reaches_both_addresses_where_the_second_is_confirmed(string $notice): void
    {
        $payer = $this->payerFor($notice);
        $signIn = $this->signIn($payer);
        $second = $this->second($payer, true);

        $key = $this->tell($notice, $payer);

        $this->assertSame([$key], $this->keysSentTo($signIn));
        $this->assertSame([$key], $this->keysSentTo($second));
    }

    #[DataProvider('paymentNotices')]
    public function test_each_reaches_the_sign_in_address_alone_where_the_second_is_not_confirmed(string $notice): void
    {
        $payer = $this->payerFor($notice);
        $signIn = $this->signIn($payer);
        $second = $this->second($payer, false);

        $key = $this->tell($notice, $payer);

        $this->assertSame([$key], $this->keysSentTo($signIn));
        $this->assertSame([], $this->keysSentTo($second), 'An address nobody confirmed is sent its own link and nothing else.');
    }

    #[DataProvider('paymentNotices')]
    public function test_each_reaches_the_one_address_a_payer_has_once(string $notice): void
    {
        $payer = $this->payerFor($notice);
        $signIn = $this->signIn($payer);

        $key = $this->tell($notice, $payer);

        $this->assertSame([$key], $this->keysSentTo($signIn));
        $this->assertSame(1, (new Message)->newQuery()->where('person_id', $payer->id)->where('notification_key', $key)->count());
    }

    public function test_an_address_on_the_do_not_send_list_is_passed_over_and_the_other_still_hears(): void
    {
        $payer = $this->people->person();
        $signIn = $this->signIn($payer);
        $second = $this->second($payer, true);
        $this->assertTrue(DB::transaction(fn (): bool => $this->app->make(SuppressionListService::class)->add($signIn, SuppressionReason::Complained, null)));

        $key = $this->tell('firstNotice', $payer);

        $this->assertSame([], $this->keysSentTo($signIn), 'A notice about payments does not go to an address listed for a complaint.');
        $this->assertSame([$key], $this->keysSentTo($second));
    }

    public function test_a_receipt_and_a_notice_about_money_that_is_not_one_of_the_four_go_to_the_address_for_messages_alone(): void
    {
        $payer = $this->people->person();
        $signIn = $this->signIn($payer);
        $second = $this->second($payer, true);

        $this->asJob(function () use ($payer): void {
            $entry = $this->app->make(NotificationCatalogue::class)->find(LedgerNotices::PAYMENT_RECEIVED);
            $this->assertNotNull($entry);
            $this->app->make(Notifier::class)->send($entry->key, new NotificationTarget(Recipient::person($payer), [...$entry->samples, 'name' => $payer->display_name]), $this->ids->next()->value);
            $this->assertTrue($this->app->make(BillingNotices::class)->send(BillingNotices::NO_SAVED_METHOD, $payer->public_id, CarbonImmutable::now()->addDays(10)->format('Y-m-d')));
        });

        $this->assertSame([LedgerNotices::PAYMENT_RECEIVED, BillingNotices::NO_SAVED_METHOD], $this->keysSentTo($second));
        $this->assertSame([], $this->keysSentTo($signIn));
    }

    public function test_a_payer_with_no_sign_in_address_is_told_as_before(): void
    {
        $payer = $this->people->person();
        $address = $this->messageAddress($payer);

        $key = $this->tell('firstNotice', $payer);

        $this->assertSame([$key], $this->keysSentTo($address));
        $this->assertSame(1, (new Message)->newQuery()->where('person_id', $payer->id)->where('notification_key', $key)->count());
    }

    /**
     * The payer a way of telling needs: one on a family's plan for the final notice, anyone otherwise.
     *
     * @param  string  $notice  The way of telling.
     */
    private function payerFor(string $notice): Person
    {
        if ($notice !== 'finalNotice') {
            return $this->people->person();
        }
        $this->family = $this->fixture->family();

        return $this->family['payer'];
    }

    /**
     * Tell a payer one way, as the part that sends it does, and answer the key of the notice they are sent.
     *
     * @param  string  $notice  The way of telling.
     * @param  Person  $payer  The payer.
     */
    private function tell(string $notice, Person $payer): string
    {
        if ($notice === BillingNotices::CARD_EXPIRING || $notice === BillingNotices::CARD_EXPIRED) {
            $method = $this->savedFake($payer, $this->plugin);
            $this->asJob(function () use ($notice, $method): void {
                $this->assertTrue($this->app->make(BillingNotices::class)->send($notice, $method->public_id, CarbonImmutable::now()->addDays(10)->format('Y-m-d')));
            });

            return $notice;
        }
        if ($notice === 'finalNotice') {
            $this->assertNotNull($this->family);
            $this->travel(20)->days();
            ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'neverWorks', InvoiceLineType::MembershipTerm, $this->family['membership']->public_id);
            $this->openCase($invoice, $charge);
            $this->travel(MembershipFixture::GRACE_DAYS - 1)->days();
            $this->runMoments();

            return RecoveryNotices::FINAL_NOTICE;
        }
        $case = $this->failed($payer);
        if ($notice === 'reminder') {
            $this->asJob(function () use ($case): void {
                $this->assertTrue($this->app->make(RecoveryReminders::class)->send($case->public_id, $this->ids->next()->value));
            });

            return RecoveryNotices::PAYMENT_PROBLEM;
        }
        $this->runSteps();

        return RecoveryNotices::PAYMENT_FAILED;
    }

    /**
     * A payment of the payer's that failed, its case open.
     *
     * @param  Person  $payer  The payer.
     */
    private function failed(Person $payer): RecoveryCase
    {
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'neverWorks');

        return $this->openCase($invoice, $charge);
    }

    /**
     * Give a person the address their messages go to as the address they sign in with.
     *
     * @param  Person  $person  The person.
     * @return string The address.
     */
    private function signIn(Person $person): string
    {
        $address = $this->messageAddress($person);
        $this->assertSame(SignInAddressResult::Changed, $this->app->make(SignInAddressRepository::class)->changeOwnAddress($person, $address));

        return $address;
    }

    /**
     * Give a person a separate address for messages, as they type it, and confirm it where asked.
     *
     * @param  Person  $person  The person.
     * @param  bool  $confirmed  Whether its link is pressed.
     * @return string The address.
     */
    private function second(Person $person, bool $confirmed): string
    {
        $second = 'second-'.bin2hex(random_bytes(4)).'@example.org';
        $records = $this->app->make(PersonRepository::class);
        DB::transaction(static fn (): Person|Refusal => $records->updateDetails($person, new UpdateDetailsRequest(changesEmail: true, email: $second)));
        if ($confirmed) {
            $this->assertTrue($records->confirmEmail($person, $second));
        }

        return $second;
    }

    /**
     * The address a person's messages go to now.
     *
     * @param  Person  $person  The person.
     */
    private function messageAddress(Person $person): string
    {
        return (string) $this->app->make(PersonRepository::class)->getEmail($person)?->value;
    }

    /**
     * The notifications sent to an address, oldest first.
     *
     * @param  string  $address  The address.
     * @return list<string>
     */
    private function keysSentTo(string $address): array
    {
        $this->assertCount((new Message)->newQuery()->whereRaw('lower(address) = lower(?)', [$address])->where('state', 'sent')->count(), $this->outbox->to($address));

        return array_values(array_map(static fn (mixed $key): string => (string) $key, (new Message)->newQuery()->whereRaw('lower(address) = lower(?)', [$address])->where('state', 'sent')->orderBy('id')->pluck('notification_key')->all()));
    }

    /**
     * Do some work in a worker, as the system.
     *
     * @param  \Closure(): void  $work  The work.
     */
    private function asJob(\Closure $work): void
    {
        $this->actors->actingAs(FakeActorContext::job('queuedJob:sendNotice'), static function () use ($work): bool {
            $work();

            return true;
        });
    }
}

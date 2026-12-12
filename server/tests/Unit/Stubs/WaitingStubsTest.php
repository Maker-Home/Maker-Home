<?php

declare(strict_types=1);

namespace Tests\Unit\Stubs;

use App\Contracts\Billing\RenewalHold;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Contracts\Memberships\TermPlans;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Stubs\StubBinding;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\RenewalHoldReason;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\TextNotice;
use App\Enums\Notifications\Timing;
use App\Enums\Pricing\ClaimingOrderType;
use App\Enums\Purchases\PurchaseType;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Services\Stubs\PlanOnRecordTermPlans;
use App\Support\Integrations\RefusingPaymentReports;
use App\Support\Integrations\RefusingSubscriptionReports;
use App\Support\Items\NoUnitsHeld;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;
use App\Support\Permissions\GrantLimitRecords;
use App\Support\Permissions\NoScopeSubjectResolver;
use App\Support\Pricing\ClaimingOrders;
use App\Support\Purchases\PurchaseTypes;
use App\Support\Search\SearchSources;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use App\Support\Stubs\DueItemSources;
use App\Support\Stubs\NoGraceExtensions;
use App\Support\Stubs\PausedCheckoutGuard;
use App\Support\Stubs\RefusingDonationOffers;
use App\Support\Stubs\RefusingPriceQuotes;
use App\Support\Stubs\RefusingRecoveryCaseRepository;
use App\Support\Stubs\RefusingSinglePurposeLinkRepository;
use App\Support\Stubs\RenewalHolds;
use App\Support\Stubs\SinglePurposeLinkTypes;
use App\Support\Stubs\StubBindingsMade;
use App\Support\Stubs\WaitingStubs;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Tests\Support\Integrations\RecordingPaymentReports;
use Tests\Support\Integrations\RecordingSubscriptionReports;
use Tests\Support\Items\FakeUnitOccupancy;
use Tests\Support\Permissions\FixedScopeSubjectResolver;
use Tests\Support\Purchases\TestPurchaseType;
use Tests\Support\Search\SampleSearchSource;
use Tests\Support\Stubs\FakeCheckoutGuard;
use Tests\Support\Stubs\FakeDonationOffers;
use Tests\Support\Stubs\FakeGraceExtensions;
use Tests\Support\Stubs\FakePriceQuotes;
use Tests\Support\Stubs\FakeRecoveryCaseRepository;
use Tests\Support\Stubs\FakeSinglePurposeLinkRepository;
use Tests\Support\Stubs\FakeTermPlans;
use Tests\Support\Stubs\SampleDueItemSource;
use Tests\TestCase;

/**
 * What still waits for the part that fulfils it, since a contract is bound before it is fulfilled: each contract
 * still at its default, each default a wrapper still holds, and each type of line, reason for a hold, type
 * of link and task list that no part has registered is named, and `mh stubs waiting` fails while any is. Once
 * the tree declares its phase whole, nothing may wait.
 *
 * Every reader here but the last test's is built from values of its own, so a part that fulfils a contract or
 * registers an entry edits none of this.
 */
final class WaitingStubsTest extends TestCase
{
    public function test_every_seam_at_its_default_and_everything_not_registered_is_named(): void
    {
        $waiting = $this->atDefaults()->waiting();

        $this->assertCount(11 + 3 + count(RenewalHoldReason::cases()) + count(SinglePurposeLinkType::cases()) + count(ClaimingOrderType::cases()) + count(TaskListKey::cases()) + count(HoldingLimitType::cases())
            + count(SinglePurposeLinkType::cases()) + count(PurchaseType::cases()) + count(SearchGroup::cases()) + 1, $waiting);
        $this->assertSame('The contract App\Contracts\Payments\CheckoutGuard is still answered by its stub, App\Support\Stubs\PausedCheckoutGuard.', $waiting[0]);
        $this->assertContains('The contract App\Contracts\Capabilities\PaymentReports is still answered by its stub, App\Support\Integrations\RefusingPaymentReports.', $waiting);
        $this->assertContains('The contract App\Contracts\Capabilities\SubscriptionReports is still answered by its stub, App\Support\Integrations\RefusingSubscriptionReports.', $waiting);
        $this->assertContains('The contract App\Contracts\Items\UnitOccupancy is still answered by its stub, App\Support\Items\NoUnitsHeld.', $waiting);
        $this->assertContains('No source of things to bill answers the type of line membershipTerm, so the schedule never bills it.', $waiting);
        $this->assertContains('No hold is registered for the reason legacySubscription, so the schedule renews a membership it should hold.', $waiting);
        $this->assertContains('No part owns the type of link waitlistEntry, so a link of it works for no record.', $waiting);
        $this->assertContains('No part declares the task list disputes, so what belongs on it reaches nobody.', $waiting);
        $this->assertContains('No part answers whether an order of the type eventRegistration is live, so a claim of a discount code it holds counts until it is released.', $waiting);
        $this->assertContains('The contract App\Contracts\Permissions\ScopeSubjectResolver is still answered by its stub, App\Support\Permissions\NoScopeSubjectResolver.', $waiting);
        $this->assertContains('No part answers for the records of the type mailingList, so no holding can be limited to one.', $waiting);
        $this->assertContains('No part finds the records of the type of link payOverdue, so no link of it is sent.', $waiting);
        $this->assertContains('No notification declares recovery.paymentProblem with the text channel, so it is never sent a text.', $waiting);
        $this->assertContains('No part offers a source of the search group people, so nothing of it is found.', $waiting);
    }

    public function test_the_application_as_booted_names_neither_the_subscription_reports_seam_nor_the_legacy_subscription_hold(): void
    {
        $waiting = $this->app->make(WaitingStubs::class)->waiting();

        $this->assertNotContains('The contract App\Contracts\Capabilities\SubscriptionReports is still answered by its stub, App\Support\Integrations\RefusingSubscriptionReports.', $waiting);
        $this->assertNotContains('No hold is registered for the reason legacySubscription, so the schedule renews a membership it should hold.', $waiting);
        $this->assertContains('No hold is registered for the reason legacySubscription, so the schedule renews a membership it should hold.', $this->atDefaults()->waiting(), 'The line looked for is the one the reader writes.');
    }

    public function test_a_group_of_search_no_part_offers_a_source_for_is_named(): void
    {
        $sources = $this->searchSources(except: SearchGroup::Plugins);

        $this->assertSame(['No part offers a source of the search group plugins, so nothing of it is found.'], $this->whole(searchSources: $sources)->waiting());
    }

    public function test_a_type_of_purchase_no_part_answers_is_named(): void
    {
        $types = $this->purchaseTypes(except: PurchaseType::Membership);

        $this->assertSame(['No part answers the purchase type membership, so nothing of it can be bought before an invoice exists.'], $this->whole(purchaseTypes: $types)->waiting());
    }

    public function test_a_type_of_link_owned_and_whose_records_no_part_finds_is_named(): void
    {
        $subjects = $this->linkSubjects(except: SinglePurposeLinkSubject::EventWaitlistEntry);

        $this->assertSame(['No part finds the records of the type of link waitlistEntry, so no link of it is sent.'], $this->whole(linkSubjects: $subjects)->waiting());
    }

    public function test_a_text_notice_of_the_phase_declared_without_the_text_channel_is_named(): void
    {
        $this->assertSame(
            ['No notification declares recovery.paymentProblem with the text channel, so it is never sent a text.'],
            $this->whole(notifications: $this->notifications([Channel::Email, Channel::ChatDirectMessage]))->waiting(),
        );
        $this->assertSame(
            ['No notification declares recovery.paymentProblem with the text channel, so it is never sent a text.'],
            $this->whole(notifications: new NotificationCatalogue)->waiting(),
            'A notice nobody declares waits too.',
        );
    }

    public function test_nothing_waits_once_every_seam_is_bound_and_everything_is_registered(): void
    {
        $this->assertSame([], $this->whole()->waiting());
    }

    public function test_a_seam_left_at_its_default_is_named_alone(): void
    {
        $waiting = $this->whole(prices: new RefusingPriceQuotes)->waiting();

        $this->assertSame(['The contract App\Contracts\Pricing\PriceQuotes is still answered by its stub, App\Support\Stubs\RefusingPriceQuotes.'], $waiting);
    }

    public function test_a_taker_of_reports_left_at_its_default_is_named(): void
    {
        $this->assertSame(
            ['The contract App\Contracts\Capabilities\PaymentReports is still answered by its stub, App\Support\Integrations\RefusingPaymentReports.'],
            $this->whole(paymentReports: new RefusingPaymentReports)->waiting(),
        );
        $this->assertSame(
            ['The contract App\Contracts\Capabilities\SubscriptionReports is still answered by its stub, App\Support\Integrations\RefusingSubscriptionReports.'],
            $this->whole(subscriptionReports: new RefusingSubscriptionReports)->waiting(),
        );
    }

    public function test_a_registry_with_one_entry_still_names_each_type_it_lacks(): void
    {
        $sources = new DueItemSources;
        $sources->add('sampleSource', [InvoiceLineType::MembershipTerm, InvoiceLineType::Fee], static fn (): SampleDueItemSource => new SampleDueItemSource);

        $this->assertSame([
            'No source of things to bill answers the type of line itemTerm, so the schedule never bills it.',
            'No source of things to bill answers the type of line donation, so the schedule never bills it.',
        ], $this->whole(dueItems: $sources)->waiting());
        $holds = new RenewalHolds;
        $holds->add(RenewalHoldReason::TermRefunded, static fn (): RenewalHold => new class implements RenewalHold
        {
            /**
             * Holds nothing.
             *
             * @param  list<array{membership: Membership, onDay: string}>  $asked  Each membership and its day.
             * @return array<int, string>
             */
            #[\Override]
            public function getReasons(array $asked): array
            {
                return [];
            }
        });
        $this->assertSame(
            [
                'No hold is registered for the reason legacySubscription, so the schedule renews a membership it should hold.',
                'No hold is registered for the reason termVoided, so the schedule renews a membership it should hold.',
            ],
            $this->whole(holds: $holds)->waiting(),
        );
    }

    public function test_a_task_list_of_the_catalogue_no_part_declares_is_named(): void
    {
        $taskLists = $this->taskLists(except: TaskListKey::PaymentsWithNoMember);

        $this->assertSame(['No part declares the task list paymentsWithNoMember, so what belongs on it reaches nobody.'], $this->whole(taskLists: $taskLists)->waiting());
    }

    public function test_a_default_the_container_makes_for_a_class_that_wraps_it_is_named(): void
    {
        $this->app->singleton(TermPlans::class, fn (): FakeTermPlans => new FakeTermPlans($this->app->make(PlanOnRecordTermPlans::class)));
        $bound = $this->app->make(TermPlans::class);
        $made = $this->app->make(StubBindingsMade::class);

        $this->assertInstanceOf(FakeTermPlans::class, $bound, 'The contract is answered by a class with no mark.');
        $this->assertContains(PlanOnRecordTermPlans::class, $made->classes(), 'The default inside it was noted as it was made.');
        $this->assertSame(
            ['The default App\Services\Stubs\PlanOnRecordTermPlans was made and answers behind a class that wraps it.'],
            $this->whole(termPlans: $bound, made: $made)->waiting(),
        );
    }

    public function test_every_class_that_carries_the_mark_of_a_default_answers_a_seam_the_reader_reads(): void
    {
        $read = array_map(
            static fn (\ReflectionParameter $parameter): string => (string) $parameter->getType(),
            (new \ReflectionMethod(WaitingStubs::class, '__construct'))->getParameters(),
        );
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), strlen(app_path()) + 1));
            if (! class_exists($class) || ! is_subclass_of($class, StubBinding::class)) {
                continue;
            }
            $found[] = $class;
            $contracts = array_values(array_diff((new \ReflectionClass($class))->getInterfaceNames(), [StubBinding::class]));
            $this->assertNotSame([], $contracts, "{$class} answers a contract.");
            foreach ($contracts as $contract) {
                $this->assertContains($contract, $read, "{$class} is a default of {$contract}, which the reader of waiting stubs does not read.");
            }
        }

        $this->assertContains(RefusingPaymentReports::class, $found);
        $this->assertContains(RefusingSubscriptionReports::class, $found);
        $this->assertContains(PausedCheckoutGuard::class, $found);
    }

    public function test_the_command_names_what_waits_and_fails_while_anything_does(): void
    {
        $this->swap(WaitingStubs::class, $this->atDefaults());
        [$exit, $output] = $this->runCommand('mh:stubs:waiting');
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('still answered by its stub', $output);

        $this->swap(WaitingStubs::class, $this->whole());
        [$exit, $output] = $this->runCommand('mh:stubs:waiting');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('No contract is at its stub and nothing is missing.', $output);
    }

    public function test_the_check_mh_update_runs_waits_for_the_phase_to_be_declared_whole(): void
    {
        $this->swap(WaitingStubs::class, $this->atDefaults());
        [$exit, $output] = $this->runCommand('mh:stubs:waiting', ['--once-whole' => true]);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('The phase is not declared whole yet, so no stub is checked.', $output);
        $this->assertStringNotContainsString('still answered by its stub', $output);

        $this->swap(WaitingStubs::class, $this->atDefaults(whole: true));
        [$exit, $output] = $this->runCommand('mh:stubs:waiting', ['--once-whole' => true]);
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('still answered by its stub', $output);
    }

    public function test_a_seam_a_part_of_this_tree_fulfils_waits_no_longer(): void
    {
        $waiting = $this->app->make(WaitingStubs::class)->waiting();

        $this->assertNotContains('The contract App\Contracts\Pricing\PriceQuotes is still answered by its stub, App\Support\Stubs\RefusingPriceQuotes.', $waiting, 'The pricing part fulfils the price quote.');
        $this->assertNotContains('The contract App\Contracts\Payments\CheckoutGuard is still answered by its stub, App\Support\Stubs\PausedCheckoutGuard.', $waiting, 'The checkout guard part fulfils the checkout guard.');
        $this->assertNotContains('The contract App\Contracts\SignIn\SinglePurposeLinkRepository is still answered by its stub, App\Support\Stubs\RefusingSinglePurposeLinkRepository.', $waiting, 'The links part fulfils the single-purpose links.');
        $this->assertNotContains('The contract App\Contracts\Permissions\ScopeSubjectResolver is still answered by its stub, App\Support\Permissions\NoScopeSubjectResolver.', $waiting, 'The links part fulfils the subjects of a scope.');
        $this->assertNotContains('The contract App\Contracts\Recovery\RecoveryCaseRepository is still answered by its stub, App\Support\Stubs\RefusingRecoveryCaseRepository.', $waiting, 'The recovery part fulfils the cases of failed payments.');
        $this->assertNotContains('The contract App\Contracts\Memberships\GraceExtensions is still answered by its stub, App\Support\Stubs\NoGraceExtensions.', $waiting, 'The memberships part fulfils the extensions of grace.');
        $this->assertContains('The contract App\Contracts\Memberships\GraceExtensions is still answered by its stub, App\Support\Stubs\NoGraceExtensions.', $this->atDefaults()->waiting(), 'The line looked for is the one the reader writes.');
        $this->assertNotContains('The contract App\Contracts\Capabilities\PaymentReports is still answered by its stub, App\Support\Integrations\RefusingPaymentReports.', $waiting, 'The payment reports part takes what payment plugins report.');
        $this->assertNotContains('The contract App\Contracts\Items\UnitOccupancy is still answered by its stub, App\Support\Items\NoUnitsHeld.', $waiting, 'The holdings part answers which units are held.');
        foreach (['membershipTerm' => 'The billing part', 'itemTerm' => 'The holdings part'] as $type => $part) {
            $this->assertNotContains("No source of things to bill answers the type of line {$type}, so the schedule never bills it.", $waiting, "{$part} is the source of {$type}.");
        }
        foreach (['payOverdue' => 'The recovery part', 'confirmSubscription' => 'The mailing lists part', 'manageSubscriptions' => 'The mailing lists part'] as $type => $part) {
            $this->assertNotContains("No part owns the type of link {$type}, so a link of it works for no record.", $waiting, "{$part} owns the links of {$type}.");
            $this->assertNotContains("No part finds the records of the type of link {$type}, so no link of it is sent.", $waiting, "{$part} finds the records of the links of {$type}.");
        }
        $this->assertNotContains('No notification declares recovery.paymentProblem with the text channel, so it is never sent a text.', $waiting, 'The recovery part declares its payment problem with the text channel.');
        $this->assertNotContains('No part declares the task list disputes, so what belongs on it reaches nobody.', $waiting, 'The payment reports part declares the list of disputes.');
        $this->assertNotContains('No part answers for the records of the type mailingList, so no holding can be limited to one.', $waiting, 'The mailing lists part answers for its lists.');
    }

    public function test_a_tree_that_declares_its_phase_whole_has_nothing_waiting(): void
    {
        $stubs = $this->app->make(WaitingStubs::class);
        $waiting = $stubs->waiting();
        $whole = (new \ReflectionClassConstant(WaitingStubs::class, 'PHASE_WHOLE'))->getValue() === true;

        $this->assertSame($whole, $stubs->phaseWhole(), 'The application reads the tree\'s own declaration.');
        if ($whole) {
            $this->assertSame([], $waiting, implode("\n", $waiting));
        } else {
            $this->assertNotSame([], $waiting, 'While the phase is built some stub waits; when none does, the phase can be declared whole.');
        }
    }

    /**
     * A reader of contracts each at its stub, with nothing registered.
     *
     * @param  bool  $whole  Whether the phase is declared whole.
     */
    private function atDefaults(bool $whole = false): WaitingStubs
    {
        return new WaitingStubs(
            new PausedCheckoutGuard, new RefusingSinglePurposeLinkRepository, new RefusingPriceQuotes, new RefusingRecoveryCaseRepository, new NoGraceExtensions, new PlanOnRecordTermPlans, new RefusingDonationOffers,
            new RefusingPaymentReports, new RefusingSubscriptionReports, new NoScopeSubjectResolver, new NoUnitsHeld,
            new DueItemSources, new RenewalHolds, new SinglePurposeLinkTypes, new TaskListDeclarations, new ClaimingOrders, new GrantLimitRecords,
            new LinkSubjects, new NotificationCatalogue, new SearchSources, new PurchaseTypes, new StubBindingsMade, $whole,
        );
    }

    /**
     * A reader of contracts every one of which is fulfilled, but for what a test gives in its place.
     *
     * @param  ?PriceQuotes  $prices  The price quote, else a fake.
     * @param  ?TermPlans  $termPlans  The plan of a term, else one that is no default.
     * @param  ?PaymentReports  $paymentReports  The taker of payment reports, else one that records.
     * @param  ?SubscriptionReports  $subscriptionReports  The taker of subscription reports, else one that records.
     * @param  ?DueItemSources  $dueItems  The sources, else one answering every type the schedule bills.
     * @param  ?RenewalHolds  $holds  The holds, else one for every reason.
     * @param  ?TaskListDeclarations  $taskLists  The task lists, else every one declared.
     * @param  ?StubBindingsMade  $made  The defaults made, else none.
     * @param  ?LinkSubjects  $linkSubjects  The finders of links' records, else one for every type.
     * @param  ?NotificationCatalogue  $notifications  The notifications, else each text notice of the phase by text.
     * @param  ?SearchSources  $searchSources  The sources of search, else one for every group.
     * @param  ?PurchaseTypes  $purchaseTypes  The types of purchase, else one class for every type.
     */
    private function whole(
        ?PriceQuotes $prices = null,
        ?TermPlans $termPlans = null,
        ?PaymentReports $paymentReports = null,
        ?SubscriptionReports $subscriptionReports = null,
        ?DueItemSources $dueItems = null,
        ?RenewalHolds $holds = null,
        ?TaskListDeclarations $taskLists = null,
        ?StubBindingsMade $made = null,
        ?LinkSubjects $linkSubjects = null,
        ?NotificationCatalogue $notifications = null,
        ?SearchSources $searchSources = null,
        ?PurchaseTypes $purchaseTypes = null,
    ): WaitingStubs {
        if ($dueItems === null) {
            $dueItems = new DueItemSources;
            $dueItems->add('sampleSource', [InvoiceLineType::MembershipTerm, InvoiceLineType::ItemTerm, InvoiceLineType::Donation], static fn (): SampleDueItemSource => new SampleDueItemSource);
        }

        return new WaitingStubs(
            new FakeCheckoutGuard, new FakeSinglePurposeLinkRepository, $prices ?? new FakePriceQuotes, new FakeRecoveryCaseRepository, new FakeGraceExtensions, $termPlans ?? $this->termPlans(), new FakeDonationOffers,
            $paymentReports ?? new RecordingPaymentReports, $subscriptionReports ?? new RecordingSubscriptionReports, new FixedScopeSubjectResolver, new FakeUnitOccupancy,
            $dueItems, $holds ?? $this->holds(), $this->linkTypes(), $taskLists ?? $this->taskLists(), $this->claimingOrders(), $this->limitRecords(),
            $linkSubjects ?? $this->linkSubjects(), $notifications ?? $this->notifications([Channel::Email, Channel::Text]), $searchSources ?? $this->searchSources(), $purchaseTypes ?? $this->purchaseTypes(), $made ?? new StubBindingsMade,
        );
    }

    /**
     * A class added for every type of purchase, but for one a test leaves out.
     *
     * @param  ?PurchaseType  $except  The one left out, if any.
     */
    private function purchaseTypes(?PurchaseType $except = null): PurchaseTypes
    {
        $types = new PurchaseTypes;
        foreach (PurchaseType::cases() as $type) {
            if ($type !== $except) {
                $types->add($type, static fn (): TestPurchaseType => new TestPurchaseType);
            }
        }

        return $types;
    }

    /**
     * A source added for every group of search, but for one a test leaves out.
     *
     * @param  ?SearchGroup  $except  The one left out, if any.
     */
    private function searchSources(?SearchGroup $except = null): SearchSources
    {
        $sources = new SearchSources;
        foreach (SearchGroup::cases() as $group) {
            if ($group !== $except) {
                $sources->add($group, static fn (): SampleSearchSource => new SampleSearchSource($group));
            }
        }

        return $sources;
    }

    /**
     * The records of every type a holding can be limited to, each answered for.
     */
    private function limitRecords(): GrantLimitRecords
    {
        $records = new GrantLimitRecords;
        foreach (HoldingLimitType::cases() as $type) {
            $records->add($type, static fn (string $recordId): bool => false);
        }

        return $records;
    }

    /**
     * Term plans that are no default.
     */
    private function termPlans(): TermPlans
    {
        return new FakeTermPlans(new readonly class implements TermPlans
        {
            /**
             * Never asked here.
             *
             * @param  Membership  $membership  The membership.
             * @param  string  $termStartsOn  The day.
             */
            #[\Override]
            public function getPlan(Membership $membership, string $termStartsOn): Plan
            {
                return new Plan;
            }

            /**
             * Never asked here.
             *
             * @param  list<Membership>  $memberships  The memberships.
             * @return \Closure(Membership, string): Plan
             */
            #[\Override]
            public function getPlanResolver(array $memberships): \Closure
            {
                return static fn (Membership $membership, string $termStartsOn): Plan => new Plan;
            }
        });
    }

    /**
     * Renewal holds with one for every reason.
     */
    private function holds(): RenewalHolds
    {
        $holds = new RenewalHolds;
        foreach (RenewalHoldReason::cases() as $reason) {
            $holds->add($reason, static fn (): RenewalHold => throw new \LogicException('Never made here.'));
        }

        return $holds;
    }

    /**
     * Link types each of which has an owner.
     */
    private function linkTypes(): SinglePurposeLinkTypes
    {
        $types = new SinglePurposeLinkTypes;
        foreach (SinglePurposeLinkType::cases() as $type) {
            $types->own($type, static fn (string $recordId): bool => false);
        }

        return $types;
    }

    /**
     * The records of every type of link found, but for one type a test leaves out.
     *
     * @param  ?SinglePurposeLinkSubject  $except  The one left out, if any.
     */
    private function linkSubjects(?SinglePurposeLinkSubject $except = null): LinkSubjects
    {
        $subjects = new LinkSubjects;
        foreach (SinglePurposeLinkSubject::cases() as $subject) {
            if ($subject !== $except) {
                $subjects->add($subject, static fn (string $recordId): ?LinkSubject => null);
            }
        }

        return $subjects;
    }

    /**
     * A catalogue that declares each notice of the phase that goes by text, on the channels given.
     *
     * @param  list<Channel>  $channels  Its channels.
     */
    private function notifications(array $channels): NotificationCatalogue
    {
        $catalogue = new NotificationCatalogue;
        $catalogue->declare(new NotificationEntry(
            key: TextNotice::PaymentProblem->value,
            hook: null,
            receivers: null,
            audience: Audience::Payer,
            group: NotificationGroup::BillingAndAccount,
            channels: $channels,
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long('About {name}', 'Hello {name}.'), Wording::short('Hello {name}.')],
            samples: ['name' => 'Sample Person'],
        ));

        return $catalogue;
    }

    /**
     * Each type of claiming order answered for.
     */
    private function claimingOrders(): ClaimingOrders
    {
        $orders = new ClaimingOrders;
        foreach (ClaimingOrderType::cases() as $type) {
            $orders->register($type, static fn (array $references): array => $references);
        }

        return $orders;
    }

    /**
     * Every task list of the catalogue declared, but one a test leaves out.
     *
     * @param  ?TaskListKey  $except  The one left out, if any.
     */
    private function taskLists(?TaskListKey $except = null): TaskListDeclarations
    {
        $taskLists = new TaskListDeclarations;
        foreach (TaskListKey::cases() as $key) {
            if ($key !== $except) {
                $taskLists->declare(new TaskListDeclaration($key, 'Sample list', [$key->startingRole()], static fn (): TaskListReader => throw new \LogicException('Never read here.')));
            }
        }

        return $taskLists;
    }
}

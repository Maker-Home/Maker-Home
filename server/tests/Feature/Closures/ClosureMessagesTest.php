<?php

declare(strict_types=1);

namespace Tests\Feature\Closures;

use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Closures\Closure;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Closures\ClosureBook;
use App\Services\Closures\ClosureNotices;
use App\Services\Closures\MembersOfClosure;
use App\Services\PeopleSets\MembersInGoodStandingOrGrace;
use App\Support\ActedBy;
use App\Support\Closures\NewClosure;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Integrations\InstalledPlugin;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\MembershipFixture;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Notifications\NotificationChoicesTestCase;
use Tests\Support\Closures\QueuedNotificationPages;
use Tests\Support\Closures\ScriptedNotifier;
use Tests\Support\FakeActorContext;

/**
 * What a member is really sent of a closure (docs/design.md EVT-27, NTF-1, NTF-3, NTF-4, MSG-9), through
 * the notifier itself and the tests' transports: by the channel the member's choice gives, the email with
 * the board's announcement whole, a direct message and a text with the period and the reason alone; a
 * lapsed member nothing. The members are told in pages of a hundred, each member once, though a page is
 * run twice or dies partway and runs again. Nobody is told "closed" once the closure is lifted, even
 * partway through a page.
 *
 * Telling three pages of members takes seconds, so that test is in the group `slow`.
 */
final class ClosureMessagesTest extends NotificationChoicesTestCase
{
    use QueuedNotificationPages;

    private MembershipFixture $memberships;

    private Plan $plan;

    private InstalledPlugin $transport;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SystemSettings::ORGANIZATION_NAME, 'Sample Space');
        $this->transport = $this->transport(['carriesEmail', 'carriesChat', 'carriesText']);
        $this->memberships = $this->app->make(MembershipFixture::class);
        $this->plan = $this->memberships->plan();
    }

    public function test_each_member_is_sent_by_their_choice_the_email_whole_and_a_text_or_direct_message_short(): void
    {
        $default = $this->member();
        $byChat = $this->member();
        $account = $this->tieChat($byChat, $this->transport);
        $this->choose($byChat, ['chatDirectMessage']);
        $byText = $this->member();
        $number = $this->phone($byText, '+1 (555) 010-4477');
        $this->consent($byText, $number);
        $this->choose($byText, ['text']);
        $lapsed = (new Person)->newQuery()->whereKey($this->memberships->lapsed($this->plan)->person_id)->sole();
        $announcement = str_repeat('The space is closed while the storm passes. ', 60);
        $closure = $this->declared($announcement);

        $this->listen($this->hookOf(HookName::ClosureDeclared, $closure));
        $this->sendPages();

        $email = $this->outbox->to($this->emailOf($default));
        $this->assertCount(1, $email, 'The default choice: one email.');
        $this->assertStringContainsString(trim($announcement), (string) $email[0]->text, 'The email carries the announcement whole.');
        $short = 'Sample Space is closed from '.$this->period($closure).': A storm is coming.';
        $this->assertSame([$short], array_map(static fn (OutgoingMessage $message): string => (string) $message->text, $this->outbox->to($account)), 'A direct message carries the period and the reason.');
        $this->assertSame([], $this->outbox->to($this->emailOf($byChat)));
        $texts = $this->outbox->to('+15550104477');
        $this->assertSame([$short], array_map(static fn (OutgoingMessage $message): string => (string) $message->text, $texts), 'A text carries the period and the reason, whatever the announcement\'s length.');
        $this->assertSame([], $this->outbox->to($this->emailOf($lapsed)), 'A lapsed member is told nothing.');
    }

    #[Group('slow')]
    public function test_every_member_is_told_once_in_pages_of_a_hundred_though_a_page_runs_twice_or_dies_partway(): void
    {
        $mine = [];
        $members = $this->app->make(MembersInGoodStandingOrGrace::class);
        $already = count($members->people(null));
        for ($made = 0; $made < max(5, 2 * MembersOfClosure::PAGE + 1 - $already); $made++) {
            $mine[] = $this->member();
        }
        $everyone = array_map(static fn (Person $person): int => $person->id, $members->people(null));
        $this->assertGreaterThan(2 * MembersOfClosure::PAGE, count($everyone));
        $closure = $this->declared('The space is closed while the storm passes.');

        $this->listen($this->hookOf(HookName::ClosureDeclared, $closure));
        $pages = $this->pagesQueued();

        $this->assertCount((int) ceil(count($everyone) / MembersOfClosure::PAGE), $pages, 'One job for each page of a hundred.');
        $after = 0;
        foreach ($pages as $page) {
            $this->assertSame($after, $page->page->afterKey, 'Each page starts where the one before it ended.');
            $after = $page->page->throughKey;
        }
        $this->assertSame(end($everyone), $after, 'The last page ends at the last member.');
        $real = $this->app->make(Notifier::class);
        $dying = new ScriptedNotifier($real, static function (int $before): void {
            if ($before >= MembersOfClosure::PAGE / 2) {
                throw new \RuntimeException('The worker was stopped.');
            }
        });
        $this->app->instance(Notifier::class, $dying);
        try {
            $this->sendPage($pages[0]);
            $this->fail('A page cut short is tried again.');
        } catch (\RuntimeException $stopped) {
            $this->assertSame('The worker was stopped.', $stopped->getMessage());
        }
        $this->app->instance(Notifier::class, $real);
        foreach ([...$pages, $pages[0], $pages[1]] as $page) {
            $this->sendPage($page);
        }

        foreach ($mine as $person) {
            $this->assertCount(1, $this->outbox->to($this->emailOf($person)), 'Each member is told once.');
        }
        $where = array_map(static fn (array $carried): string => (string) ($carried['message']->to->address ?? $carried['message']->to->place), $this->outbox->carried);
        $this->assertSame(count($where), count(array_unique($where)), 'Nobody is told twice.');
    }

    public function test_nobody_is_told_closed_once_the_closure_is_lifted_even_partway_through_a_page(): void
    {
        $first = $this->member();
        $second = $this->member();
        $closure = $this->declared('The space is closed while the storm passes.');
        $this->listen($this->hookOf(HookName::ClosureDeclared, $closure));
        [$admin] = $this->signedIn([Permission::EventsClosureDeclare]);
        $book = $this->app->make(ClosureBook::class);
        $lifting = new ScriptedNotifier($this->app->make(Notifier::class), function (int $before) use ($book, $closure, $admin): void {
            if ($before === 0) {
                $this->actors->actingAs(FakeActorContext::person(), static fn (): Closure => $book->lift($closure, ActedBy::person($admin), 'The space is open again.'));
            }
        });
        $this->app->instance(Notifier::class, $lifting);

        $this->sendPages();

        $this->assertGreaterThan(0, $lifting->asked, 'The page was read before the closure was lifted.');
        foreach ([$first, $second] as $person) {
            $this->assertSame([], $this->outbox->to($this->emailOf($person)), 'Checked as each message is sent, so nothing says "closed" after it was lifted.');
        }
    }

    /**
     * A member in good standing whose address for messages is known to be theirs.
     */
    private function member(): Person
    {
        $person = $this->knownPerson();
        $this->memberships->inGoodStanding($this->plan, $person);

        return $person;
    }

    /**
     * Choose the channels of the closure's notice, as the person does.
     *
     * @param  Person  $person  The person.
     * @param  list<string>  $channels  The channels.
     */
    private function choose(Person $person, array $channels): void
    {
        [, $own] = $this->signedIn([Permission::MessagesPreferenceChange], person: $person);
        $this->callOperation('PUT', "/api/v1/people/{$person->public_id}/notificationPreferences/".ClosureNotices::CLOSED, ['channels' => $channels], $own)->assertStatus(200);
    }

    /**
     * A closure over the next days, declared by an admin, with the board's announcement.
     *
     * @param  string  $announcement  The announcement.
     */
    private function declared(string $announcement): Closure
    {
        [$admin] = $this->signedIn([Permission::EventsClosureDeclare]);
        $now = CarbonImmutable::now()->utc();
        $closure = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(ClosureBook::class)->declare(new NewClosure($now->toDateTimeImmutable(), $now->addDays(2)->toDateTimeImmutable(), 'A storm is coming.', $announcement, []), ActedBy::person($admin)));
        $this->assertInstanceOf(Closure::class, $closure);

        return $closure;
    }

    /**
     * The hook of a closure, as the fan-out hands it to a listener.
     *
     * @param  HookName  $name  The hook.
     * @param  Closure  $closure  The closure.
     */
    private function hookOf(HookName $name, Closure $closure): HookAnnouncement
    {
        return $this->hook($name, ['closureId' => $closure->public_id]);
    }

    /**
     * The closure's period, as a notice writes it.
     *
     * @param  Closure  $closure  The closure.
     */
    private function period(Closure $closure): string
    {
        $period = $this->app->make(ClosureNotices::class)->period($closure);

        return $period[ClosureNotices::FROM].' until '.$period[ClosureNotices::UNTIL];
    }
}

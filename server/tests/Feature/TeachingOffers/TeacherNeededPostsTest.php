<?php

declare(strict_types=1);

namespace Tests\Feature\TeachingOffers;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\HookName;
use App\Listeners\Notifications\SendHookNotifications;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Hooks\HookOutbox;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\CatalogueNotifier;
use App\Services\Notifications\NotificationWordings;
use App\Services\Sessions\SessionInstructors;
use App\Services\TeachingOffers\TeacherNeededAnnouncements;
use App\Services\TeachingOffers\TeachingOfferNotices;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\TransportDestination;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;

/**
 * A program or a class that needs a teacher, posted to the channels an admin chose (docs/design.md EVT-18,
 * SLK-5, SLK-8, SLK-9): the scheduled announcement raises the hook, and each destination set for the post
 * receives it once, naming the program, the class, its day and how many people want the program, with the
 * link to the Teaching page, and no person. Nothing is posted where no destination is set, or once the program
 * needs no teacher; the link is left out while the frontend's address is not set. The program's instructors
 * are told as they were, with the link.
 */
final class TeacherNeededPostsTest extends TeachingOffersTestCase
{
    private TransportOutbox $outbox;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->outbox = new TransportOutbox;
        $this->swap(TransportOutbox::class, $this->outbox);
        // The ledger's base records what is sent; here it goes through the real sender to the scripted transport.
        $this->swap(Notifier::class, $this->app->make(CatalogueNotifier::class));
    }

    public function test_a_place_set_for_each_post_receives_it_once_with_its_words_filled_and_no_person(): void
    {
        $transport = $this->transport();
        $program = $this->neededProgram();
        [$teacher] = $this->teacherOf($program);
        $programDestination = $this->destinationFor(TeachingOfferNotices::PROGRAM_NEEDS_TEACHER_TO_CHANNEL, $transport);

        $this->announceAndTell(HookName::ProgramTeacherNeeded, 'programId', $program);
        $posts = $this->outbox->to($programDestination);
        $this->assertCount(1, $posts);
        $this->assertSame("{$program->name} needs a teacher: 3 people want it and no class of it is scheduled. Instructors of {$program->name} can offer to teach: ".self::FRONTEND.'/portal/teaching', $posts[0]->text);
        $this->assertStringNotContainsString($teacher->display_name, $posts[0]->text);

        $classDestination = $this->destinationFor(TeachingOfferNotices::CLASS_NEEDS_TEACHER_TO_CHANNEL, $transport);
        $session = $this->classIn($program, 48);
        $this->announceAndTell(HookName::SessionTeacherNeeded, 'sessionId', $session);
        $classPosts = $this->outbox->to($classDestination);
        $this->assertCount(1, $classPosts);
        $this->assertMatchesRegularExpression('/^.+ on [A-Z][a-z]+day, [A-Z][a-z]+ \d{1,2}, \d{4} has no instructor yet\. Instructors of '.preg_quote($program->name, '/').' can offer to teach it: '.preg_quote(self::FRONTEND.'/portal/teaching', '/').'$/', $classPosts[0]->text);
        $this->assertCount(1, $this->outbox->to($programDestination), 'The program is not posted again.');
    }

    public function test_nothing_is_posted_where_no_place_is_set(): void
    {
        $this->transport();
        $program = $this->neededProgram();
        $this->assertTrue($this->app->make(NotificationWordings::class)->change($this->notice(TeachingOfferNotices::PROGRAM_NEEDS_TEACHER_TO_CHANNEL), [], []));

        $this->announceAndTell(HookName::ProgramTeacherNeeded, 'programId', $program);
        $this->assertSame([], array_filter($this->outbox->carried, static fn (array $carried): bool => $carried['message']->to->isDestination()));
    }

    public function test_a_program_that_no_longer_needs_a_teacher_is_not_posted(): void
    {
        $transport = $this->transport();
        $program = $this->neededProgram();
        [$teacher] = $this->teacherOf($program);
        $destination = $this->destinationFor(TeachingOfferNotices::PROGRAM_NEEDS_TEACHER_TO_CHANNEL, $transport);
        $this->app->make(TeacherNeededAnnouncements::class)->announce();
        $this->app->make(SessionInstructors::class)->set($this->classIn($program, 48), [$teacher]);

        $this->tell(HookName::ProgramTeacherNeeded, 'programId', $program->public_id);
        $this->assertSame([], $this->outbox->to($destination));
    }

    public function test_the_post_carries_no_link_while_the_frontend_s_address_is_not_set(): void
    {
        $this->app->make(MarkedFrontends::class)->noneOnFile();
        $transport = $this->transport();
        $program = $this->neededProgram();
        $destination = $this->destinationFor(TeachingOfferNotices::PROGRAM_NEEDS_TEACHER_TO_CHANNEL, $transport);

        $this->announceAndTell(HookName::ProgramTeacherNeeded, 'programId', $program);
        $posts = $this->outbox->to($destination);
        $this->assertCount(1, $posts);
        $this->assertStringEndsWith('can offer to teach:', $posts[0]->text);
        $this->assertStringNotContainsString('/portal/teaching', $posts[0]->text);
    }

    public function test_the_instructors_are_told_as_they_were_with_the_link(): void
    {
        $this->transport(['carriesEmail', 'carriesChat', 'postsToDestinations']);
        $program = $this->neededProgram();
        [$teacher] = $this->teacherOf($program);

        $this->announceAndTell(HookName::ProgramTeacherNeeded, 'programId', $program);
        $told = $this->outbox->to($this->emailOf($teacher));
        $this->assertCount(1, $told);
        $this->assertSame("{$program->name} needs a teacher", $told[0]->subject);
        $this->assertSame("3 people want {$program->name}, and no class of it is scheduled. You are one of its instructors. Offer to teach it, with the dates you can: ".self::FRONTEND.'/portal/teaching', $told[0]->text);
    }

    /**
     * Run the scheduled announcement, then the notifications of the hook it raised for a program or a class.
     *
     * @param  HookName  $name  The hook.
     * @param  string  $field  The id the hook names it by.
     * @param  Program|Session  $about  The program or the class.
     */
    private function announceAndTell(HookName $name, string $field, Program|Session $about): void
    {
        $this->app->make(TeacherNeededAnnouncements::class)->announce();
        $this->tell($name, $field, $about->public_id);
    }

    /**
     * Run the notifications part's listener on the one hook of a name about a program or a class, read from
     * the outbox, as a worker does.
     *
     * @param  HookName  $name  The hook.
     * @param  string  $field  The id the hook names it by.
     * @param  string  $value  Its public id.
     */
    private function tell(HookName $name, string $field, string $value): void
    {
        $row = DB::table('hook_outbox')->where('name', $name->value)->whereRaw('ids->>? = ?', [$field, $value])->sole();
        $outbox = $this->app->make(HookOutbox::class);
        $found = DB::transaction(static fn (): ?array => $outbox->lockForFanOut((string) $row->public_id));
        $this->assertIsArray($found);
        $hook = $found['hook'];
        $this->actors->actingAs(FakeActorContext::job('queuedJob:hookListener'), function () use ($hook): bool {
            $this->app->make(SendHookNotifications::class)->handle($hook);

            return true;
        });
    }

    /**
     * Set one place of the test's own as the only destination a post goes to, as an admin would.
     *
     * @param  string  $key  The post's key.
     * @param  InstalledPlugin  $transport  The transport that posts there.
     * @return string The destination.
     */
    private function destinationFor(string $key, InstalledPlugin $transport): string
    {
        $destination = 'placeholderChannel'.bin2hex(random_bytes(3));
        $this->assertTrue($this->app->make(NotificationWordings::class)->change($this->notice($key), [], [new TransportDestination($transport->id, $destination)]));

        return $destination;
    }

    /**
     * Destination a message transport of the test's own and put it in use.
     *
     * @param  list<string>  $abilities  What it declares it carries.
     */
    private function transport(array $abilities = ['carriesChat', 'postsToDestinations']): InstalledPlugin
    {
        $name = $this->folders->place([
            ...RecordingTransport::placedWith($abilities),
            'abilities' => $abilities,
            'settings' => [],
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);

        return $this->enable($name);
    }

    /**
     * The address a person is sent messages at.
     *
     * @param  Person  $person  The person.
     */
    private function emailOf(Person $person): string
    {
        return (string) $this->app->make(PersonRepository::class)->getEmail($person)?->value;
    }
}

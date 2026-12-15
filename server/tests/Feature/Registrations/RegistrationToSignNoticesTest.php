<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\GuardianshipRepository;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Documents\AttachedDocuments;
use App\Services\Registrations\RegistrationNotices;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Wording;
use App\Support\Registrations\RegistrationSettings;
use Illuminate\Support\Facades\DB;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Registrations\ProgramAgreementsAsked;

/**
 * What a registration's confirmation says is still to sign (docs/design.md AGR-5, AGR-8, NTF-3, NTF-4): each
 * document left, in the order a check-in asks them, with a link for a recipient who can sign it, the person
 * registered their own page and a guardian of a child the child's, and nothing to anyone else who registered
 * them. An adult registered by someone else is sent the confirmation too, with their own links (EVT-3), and a
 * child registered by someone who is not their guardian has `events.stillToSign` sent to each guardian with
 * the child's, once for a confirmation sent twice, while the setting is on; while it is off
 * that notice is not sent and the confirmation's lines are drawn all the same. Nothing is said where nothing
 * is left, and where nothing is said the wording keeps no paragraph for it.
 */
final class RegistrationToSignNoticesTest extends SignatureRequestsTestCase
{
    use ProgramAgreementsAsked;

    /** The first document the class's program asks, made by {@see classAsking()}. */
    private Document $quill;

    /** The second document the class's program asks. */
    private Document $loft;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(RegistrationSettings::SIGN_REMINDERS_ENABLED, true);
    }

    public function test_the_confirmation_to_the_person_registered_names_each_document_left_with_their_own_link_in_order(): void
    {
        $session = $this->classAsking();
        $person = $this->people->person();
        $registration = $this->registered($session, $person);

        $this->confirm($registration);

        $this->assertSame("\n\n".$this->lines([$this->placeAgreement, $this->quill, $this->loft], fn (Document $document): string => $this->ownLink($document, $session)), $this->confirmationOf($registration, $person)[RegistrationNotices::TO_SIGN], 'A paragraph of its own.');
        $this->assertSame([], $this->stillToSignTo($person), 'The person was told in their own confirmation.');
    }

    public function test_nothing_left_to_sign_says_nothing(): void
    {
        $session = $this->classAsking();
        $person = $this->people->person();
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(14);
        $other = $this->people->person();
        foreach ([$this->placeAgreement, $this->quill, $this->loft] as $document) {
            $this->signDocument($document, $person);
            $this->signDocument($document, $other);
            $this->signDocument($document, $child, $guardian);
            $this->signDocument($document, $child);
        }
        $own = $this->registered($session, $person);
        $forChild = $this->registrations->registered($session, $child, [], $guardian)->registrations[0];
        $byAnother = $this->registrations->registered($session, $other, [], $person)->registrations[0];

        foreach ([$own, $forChild, $byAnother] as $registration) {
            $this->confirm($registration);
        }

        $this->assertSame('', $this->confirmationOf($own, $person)[RegistrationNotices::TO_SIGN], 'No heading and no line for the person themself.');
        $this->assertSame('', $this->confirmationOf($forChild, $guardian)[RegistrationNotices::TO_SIGN], 'None for a guardian of a child with every part signed.');
        $this->assertSame([], array_values(array_filter($this->notifier->sent, static fn (array $one): bool => $one['key'] === RegistrationNotices::STILL_TO_SIGN)), 'Nothing is left, so nobody is told.');
    }

    public function test_a_guardian_s_confirmation_for_a_child_gives_the_child_s_page(): void
    {
        $session = $this->classAsking();
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(14);
        $this->signDocument($this->quill, $child, $guardian);
        $this->signDocument($this->quill, $child);
        $registration = $this->registrations->registered($session, $child, [], $guardian)->registrations[0];

        $this->confirm($registration);

        $this->assertSame("\n\n".$this->lines([$this->placeAgreement, $this->loft], fn (Document $document): string => $this->childLink($document, $child)), $this->confirmationOf($registration, $guardian)[RegistrationNotices::TO_SIGN], 'What both parts of signed is not named.');
        $this->assertSame([], [...$this->stillToSignTo($guardian), ...$this->stillToSignTo($child)], 'The guardian was told in the confirmation.');
    }

    public function test_an_adult_registered_by_another_adult_is_sent_the_confirmation_with_their_own_links_and_the_registrar_is_told_nothing_of_it(): void
    {
        $session = $this->classAsking();
        $attendee = $this->people->person();
        $registrant = $this->people->person();
        $this->signDocument($this->placeAgreement, $attendee);
        $registration = $this->registrations->registered($session, $attendee, [], $registrant)->registrations[0];

        $this->confirm($registration);
        $this->confirm($registration);

        $theirs = $this->confirmationOf($registration, $attendee);
        $this->assertSame("\n\n".$this->lines([$this->quill, $this->loft], fn (Document $document): string => $this->ownLink($document, $session)), $theirs[RegistrationNotices::TO_SIGN]);
        $this->assertSame([$attendee->display_name, 'you', $registrant->display_name.' registered you. '], [$theirs['name'], $theirs['person'], $theirs[RegistrationNotices::REGISTERED_BY]]);
        $registrars = $this->confirmationOf($registration, $registrant);
        $this->assertSame(['', ''], [$registrars[RegistrationNotices::TO_SIGN], $registrars[RegistrationNotices::REGISTERED_BY]], 'The registrant is told nothing of what the attendee has signed.');
        $this->assertSame($attendee->display_name, $registrars['person']);
        $this->assertSame([], $this->stillToSignTo($attendee), 'The confirmation carries their links, so no second notice goes.');
        $this->assertSame([], $this->stillToSignTo($registrant));
    }

    public function test_while_the_setting_is_off_the_new_notice_is_not_sent_and_the_confirmation_still_names_what_is_left(): void
    {
        $this->settings->set(RegistrationSettings::SIGN_REMINDERS_ENABLED, false);
        $session = $this->classAsking();
        $attendee = $this->people->person();
        $registrant = $this->people->person();
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $own = $this->registered($session, $registrant);
        $theirs = $this->registrations->registered($session, $attendee, [], $registrant)->registrations[0];
        $forChild = $this->registrations->registered($session, $child, [], $guardian)->registrations[0];

        foreach ([$own, $theirs, $forChild] as $registration) {
            $this->confirm($registration);
        }

        $all = [$this->placeAgreement, $this->quill, $this->loft];
        $this->assertSame("\n\n".$this->lines($all, fn (Document $document): string => $this->ownLink($document, $session)), $this->confirmationOf($own, $registrant)[RegistrationNotices::TO_SIGN], 'The person themself.');
        $this->assertSame("\n\n".$this->lines($all, fn (Document $document): string => $this->childLink($document, $child)), $this->confirmationOf($forChild, $guardian)[RegistrationNotices::TO_SIGN], 'A guardian for the child.');
        $this->assertSame('', $this->confirmationOf($theirs, $registrant)[RegistrationNotices::TO_SIGN], 'Nothing of another adult.');
        $this->assertSame([], array_values(array_filter($this->notifier->sent, static fn (array $one): bool => $one['key'] === RegistrationNotices::STILL_TO_SIGN)));
    }

    public function test_a_child_registered_by_an_adult_who_is_not_their_guardian_tells_each_guardian_with_the_child_s_page(): void
    {
        $session = $this->classAsking();
        ['guardian' => $first, 'minor' => $child] = $this->people->guardianAndMinor(13);
        $second = $this->people->person(39);
        $this->assertTrue($this->app->make(GuardianshipRepository::class)->add($second, $child));
        $registrant = $this->people->person();
        $registration = $this->registrations->registered($session, $child, [], $registrant)->registrations[0];

        $this->confirm($registration);

        $this->assertSame('', $this->confirmationOf($registration, $registrant)[RegistrationNotices::TO_SIGN]);
        $expected = $this->lines([$this->placeAgreement, $this->quill, $this->loft], fn (Document $document): string => $this->childLink($document, $child));
        foreach ([$first, $second] as $guardian) {
            $sent = $this->stillToSignTo($guardian);
            $this->assertCount(1, $sent);
            $this->assertSame($expected, $sent[0]['target']->parameters[RegistrationNotices::TO_SIGN]);
            $this->assertSame($child->display_name, $sent[0]['target']->parameters['person']);
        }
        $this->assertSame([], [...$this->stillToSignTo($child), ...$this->stillToSignTo($registrant)]);
    }

    public function test_a_wording_without_the_lines_still_carries_them_at_its_end(): void
    {
        $entry = $this->app->make(NotificationCatalogue::class)->find(RegistrationNotices::REGISTERED);
        $this->assertNotNull($entry);

        $carried = $entry->carrying(Wording::long('Registered', 'Hello {name}. See you at {event}.'));

        $this->assertStringEndsWith('{'.RegistrationNotices::TO_SIGN.'}', $carried->body);
        $this->assertStringContainsString('{'.RegistrationNotices::CONFIRM.'}{'.RegistrationNotices::TO_SIGN."}\n\n{".RegistrationNotices::DOCUMENTS.'}', $entry->defaults[0]->body, 'Empty, the lines leave no paragraph before the documents.');
    }

    /**
     * A free class of a program for everyone, ten days from now, that asks the agreement and carries two
     * agreements nobody has signed, made here as {@see quill} and {@see loft}, in that order.
     */
    private function classAsking(): Session
    {
        $session = $this->twoPriceClass(0, 0, 0);
        $program = $this->programOf($session);
        $this->quill = $this->agreement('Quill rack handling');
        $this->loft = $this->agreement('Orchard loft rules');
        DB::transaction(function () use ($program): void {
            $this->assertNull($this->app->make(AttachedDocuments::class)->setOnProgram($program, [$this->quill, $this->loft]));
        });

        return $session;
    }

    /**
     * A new agreement that must be signed, its title made unique.
     *
     * @param  string  $title  The start of its title.
     */
    private function agreement(string $title): Document
    {
        return $this->app->make(TestAgreements::class)->create($title.' '.bin2hex(random_bytes(3)), 'Read this before the class.', [], null);
    }

    /**
     * Send a registration's confirmation, as its job does.
     *
     * @param  Registration  $registration  The registration.
     */
    private function confirm(Registration $registration): void
    {
        $this->assertTrue($this->app->make(RegistrationNotices::class)->send(RegistrationNotices::REGISTERED, $registration->public_id));
    }

    /**
     * What is still to sign as the notices draw it: the line before, then one line each, "{title}: {link}".
     *
     * @param  list<Document>  $documents  The documents, in order.
     * @param  \Closure(Document): string  $link  The link to sign each.
     */
    private function lines(array $documents, \Closure $link): string
    {
        $book = $this->app->make(TestAgreements::class);
        $versions = $book->currentVersions($documents);

        return implode("\n", [RegistrationNotices::TO_SIGN_WORDS, ...array_map(static fn (Document $document): string => $versions[$document->id]->title.': '.$link($document), $documents)]);
    }

    /**
     * The person registered's own page to sign a document's current version, which comes back to the session.
     *
     * @param  Document  $document  The document.
     * @param  Session  $session  The session.
     */
    private function ownLink(Document $document, Session $session): string
    {
        return self::FRONTEND.'/portal/agreements/'.$document->public_id.'/versions/1?event='.$session->public_id;
    }

    /**
     * A guardian's page to sign a document's current version for a child.
     *
     * @param  Document  $document  The document.
     * @param  Person  $child  The child.
     */
    private function childLink(Document $document, Person $child): string
    {
        return self::FRONTEND.'/portal/profile/children/'.$child->public_id.'/agreements/'.$document->public_id.'/versions/1';
    }

    /**
     * The values the one confirmation of a registration was sent with, to whom it went.
     *
     * @param  Registration  $registration  The registration.
     * @param  Person  $to  Who it went to.
     * @return array<string, string>
     */
    private function confirmationOf(Registration $registration, Person $to): array
    {
        $sent = array_values(array_filter($this->notifier->sent, static fn (array $one): bool => $one['key'] === RegistrationNotices::REGISTERED && $one['origin'] === RegistrationNotices::REGISTERED.'.'.$registration->public_id && $one['target']->recipient->person?->id === $to->id));
        $this->assertNotSame([], $sent, 'The confirmation went to them.');

        return $sent[0]['target']->parameters;
    }

    /**
     * Each `events.stillToSign` handed over to a person, in order.
     *
     * @param  Person  $person  The person.
     * @return list<array{key: string, target: NotificationTarget, origin: string}>
     */
    private function stillToSignTo(Person $person): array
    {
        return array_values(array_filter($this->notifier->sent, static fn (array $one): bool => $one['key'] === RegistrationNotices::STILL_TO_SIGN && $one['target']->recipient->person?->id === $person->id));
    }
}

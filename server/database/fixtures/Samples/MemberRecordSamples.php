<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Enums\Notifications\AdminMessageSentAs;
use App\Enums\Registrations\RegistrationMessageWrittenAs;
use App\Models\Badges\BadgeEnrollment;
use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\Notifications\AdminMessage;
use App\Models\People\Person;
use App\Models\Registrations\EventWalkInCode;
use App\Models\Registrations\Registration;
use App\Models\Registrations\RegistrationMessage;
use App\Services\Badges\BadgeEnrollments;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\Notifications\AdminMessages;
use App\Services\Registrations\EventWalkInCodes;
use App\Services\Registrations\RegistrationMessages;
use App\Support\ActedBy;
use App\Support\Registrations\MadeEventWalkInCode;

/**
 * A chapter of the sample set, made at the real now through each part as a person would: the records of a
 * person's own that a member gathers over time, three of each, so the pages that list them show more than
 * one. The first sample member who signs in has set up the badge on three phones (docs/design.md ACC-5),
 * and has had their ID checked three times at the front desk by the sample admin, once with each type of
 * document a person shows (MEM-18), and has been written two messages by the sample admin from their page,
 * one sent as the organization's general sender and one under the admin's own name, which the Messages
 * section lists once the task list is worked (ADM-2, MSG-8); and the sample member who teaches the class after next
 * ({@see InstructorSamples}) has made three walk-in codes for the first class they teach that takes them,
 * one after another, as an instructor does at the door when a code runs out (EVT-40), and has been asked a
 * question by a student of a class of theirs, in its registration's thread (EVT-46). A person who has three
 * already is given no more, one written to already is written no more, and a class's thread written in already
 * is written in no more, so a second load adds nothing.
 */
final readonly class MemberRecordSamples implements SampleChapter
{
    /** The roster number of the sample member whose phones and ID checks these are, the first who signs in. */
    private const int MEMBER = 0;

    /** The roster number of the sample member who makes the walk-in codes, the one who teaches the class after next. */
    private const int TEACHER = 2;

    /** How many of each record the chapter gives. */
    private const int EACH = 3;

    /** What the sample admin wrote to the member as the organization. */
    private const string ADMIN_MESSAGE = 'Your locker is ready. Come by the front desk for the key, and bring a padlock of your own.';

    /** What the sample admin wrote to the member under their own name. */
    private const string ADMIN_OWN_MESSAGE = 'Thanks for helping at the open house on Saturday. The pizza is on me next time.';

    /** What a student asked the teacher in a class's thread. */
    private const string STUDENT_QUESTION = 'Do I need to bring my own safety glasses, or are there some to borrow?';

    /** The names the member gave the phones they set the badge up on. */
    private const array PHONES = ['My phone', 'Work phone', 'Old phone in the shop'];

    /** The documents the member showed at the front desk, in order. */
    private const array DOCUMENTS = [IdentityDocumentType::DrivingLicense, IdentityDocumentType::Passport, IdentityDocumentType::IdCard];

    /**
     * @param  BadgeEnrollments  $badges  Enrolls each phone.
     * @param  IdentityChecks  $checks  Records each ID check.
     * @param  EventWalkInCodes  $walkInCodes  Makes each walk-in code.
     * @param  AdminMessages  $adminMessages  Writes the sample admin's messages.
     * @param  RegistrationMessages  $registrationMessages  Writes the student's question.
     */
    public function __construct(
        private BadgeEnrollments $badges,
        private IdentityChecks $checks,
        private EventWalkInCodes $walkInCodes,
        private AdminMessages $adminMessages,
        private RegistrationMessages $registrationMessages,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'memberRecords';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'a member\'s phones for the badge, ID checks and messages from an admin, and an instructor\'s walk-in codes and a question from a student';
    }

    /**
     * Nothing is made at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing is done through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Give the member their phones, ID checks and message, and the teacher their walk-in codes, where they lack them.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $made = 0;
        $member = $context->people[self::MEMBER] ?? null;
        if ($member !== null) {
            $made += $this->phones($member) + $this->checked($member, $context->admin()) + $this->written($member, $context->admin());
        }
        $teacher = $context->people[self::TEACHER] ?? null;

        return $made + ($teacher === null ? 0 : $this->walkInCodes($teacher) + $this->asked($teacher));
    }

    /**
     * Set the badge up on the member's phones they lack, each with a key of its own that is the same at
     * every load.
     *
     * @param  Person  $member  The member.
     * @return int How many were enrolled.
     */
    private function phones(Person $member): int
    {
        $made = 0;
        $has = (new BadgeEnrollment)->newQuery()->where('person_id', $member->id)->count();
        foreach (array_slice(self::PHONES, $has) as $place => $name) {
            $seed = hash('sha256', 'sampleBadge:'.$member->public_id.':'.($has + $place), true);
            $key = rtrim(strtr(base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed))), '+/', '-_'), '=');
            $made += $this->badges->enroll($member, $key, $name) instanceof BadgeEnrollment ? 1 : 0;
        }

        return $made;
    }

    /**
     * Record the ID checks the member lacks, each made by the sample admin.
     *
     * @param  Person  $member  The member.
     * @param  Person  $admin  The sample admin.
     * @return int How many were recorded.
     */
    private function checked(Person $member, Person $admin): int
    {
        $has = (new IdentityCheck)->newQuery()->where('person_id', $member->id)->count();
        foreach (array_slice(self::DOCUMENTS, $has) as $document) {
            $this->checks->record($member, $document, ActedBy::person($admin));
        }

        return max(0, self::EACH - $has);
    }

    /**
     * Write the sample admin's message to the member, where none was written to them yet.
     *
     * @param  Person  $member  The member.
     * @param  Person  $admin  The sample admin.
     * @return int How many were written.
     */
    private function written(Person $member, Person $admin): int
    {
        if ((new AdminMessage)->newQuery()->where('person_id', $member->id)->exists()) {
            return 0;
        }
        $made = $this->adminMessages->write($member, ActedBy::person($admin), self::ADMIN_MESSAGE, AdminMessageSentAs::Organization) instanceof AdminMessage ? 1 : 0;

        return $made + ($this->adminMessages->write($member, ActedBy::person($admin), self::ADMIN_OWN_MESSAGE, AdminMessageSentAs::Admin) instanceof AdminMessage ? 1 : 0);
    }

    /**
     * Have a student of the first class of the teacher's that takes a message ask the teacher a question in its
     * registration's thread, where no student of the teacher's has written yet.
     *
     * @param  Person  $teacher  The instructor.
     * @return int How many were written.
     */
    private function asked(Person $teacher): int
    {
        $taught = (new EventInstructor)->newQuery()->where('person_id', $teacher->id)->select('event_id');
        $registrations = (new Registration)->newQuery()->whereIn('event_id', $taught)->where('person_id', '<>', $teacher->id)->orderBy('id');
        if ((new RegistrationMessage)->newQuery()->whereIn('registration_id', (clone $registrations)->select('id'))->exists()) {
            return 0;
        }
        foreach ($registrations->limit(20)->get() as $registration) {
            $student = (new Person)->newQuery()->whereKey($registration->person_id)->first();
            if ($student !== null && $this->registrationMessages->write($registration, ActedBy::person($student), RegistrationMessageWrittenAs::Student, self::STUDENT_QUESTION) instanceof RegistrationMessage) {
                return 1;
            }
        }

        return 0;
    }

    /**
     * Make the teacher's walk-in codes for the first class of theirs, by when it was made, that takes one,
     * where they have made none yet.
     *
     * @param  Person  $teacher  The instructor.
     * @return int How many were made.
     */
    private function walkInCodes(Person $teacher): int
    {
        if ((new EventWalkInCode)->newQuery()->where('made_by_person_id', $teacher->id)->exists()) {
            return 0;
        }
        $taught = (new EventInstructor)->newQuery()->where('person_id', $teacher->id)->select('event_id');
        foreach ((new Event)->newQuery()->whereIn('id', $taught)->whereNull('canceled_at')->whereNull('attendance_submitted_at')->orderBy('id')->get() as $event) {
            $made = 0;
            for ($code = 0; $code < self::EACH; $code++) {
                $made += $this->walkInCodes->make($event, $teacher) instanceof MadeEventWalkInCode ? 1 : 0;
            }
            if ($made > 0) {
                return $made;
            }
        }

        return 0;
    }
}

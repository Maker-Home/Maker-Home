<?php

declare(strict_types=1);

namespace App\Services\InstructorApplications;

use App\Contracts\Notifications\NotificationReceivers;
use App\Enums\Catalogue\HookName;
use App\Enums\InstructorApplications\InstructorApplicationEnd;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Notifications\NoticeValues;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * Who is told that their instructor application was accepted or declined (docs/design.md EVT-41, NTF-1):
 * the person of the application the hook `instructorApplication.accepted` or
 * `instructorApplication.declined` names, by the channels they chose, with the program's name and, for an
 * acceptance, the link to the Teaching page, where they teach, or, for a refusal, the admin's reason. Nobody is told where
 * the application no longer ended as the hook says.
 */
final readonly class PersonOfInstructorApplication implements NotificationReceivers
{
    /** The parameter that names the program. */
    public const string PROGRAM = 'program';

    /** The parameter that gives the link to the Teaching page, where the person teaches. */
    public const string LINK = 'link';

    /** The parameter that gives the admin's reason. */
    public const string REASON = 'reason';

    /** The path of the Teaching page on the frontend, which holds what a person teaches. */
    public const string TEACHING_PATH = FrontendPaths::PORTAL_TEACHING;

    /**
     * @param  InstructorApplicationReader  $reader  The application.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     */
    public function __construct(
        private InstructorApplicationReader $reader,
        private FrontendHome $frontendHome,
        private NoticeValues $values,
    ) {}

    /**
     * The application's person, where it still ended as the hook says.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names no application.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $applicationId = $hook->ids['instructorApplicationId'] ?? throw new \LogicException("The hook {$hook->name->value} names no instructor application, so the notification {$entry->key} has nobody to tell.");
        $application = $this->reader->find((string) $applicationId);
        $end = $hook->name === HookName::InstructorApplicationAccepted ? InstructorApplicationEnd::Accepted : InstructorApplicationEnd::Declined;
        if ($application === null || $application->ended_as !== $end) {
            return [];
        }
        $person = Person::query()->whereKey($application->person_id)->first();
        $program = Program::query()->whereKey($application->program_id)->first();
        if ($person === null || $program === null) {
            return [];
        }
        $values = [self::PROGRAM => $program->name];
        if ($end === InstructorApplicationEnd::Accepted) {
            $values[self::LINK] = FrontendLinks::of($this->frontendHome)->to(self::TEACHING_PATH);
        } else {
            $values[self::REASON] = (string) $application->end_reason;
        }

        return [new NotificationTarget(Recipient::person($person), [...$this->values->of($person, $hook), ...$values])];
    }
}

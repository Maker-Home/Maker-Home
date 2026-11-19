<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\HookName;
use App\Enums\Reports\ExportPath;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Permissions\StartingRoles;
use Tests\Feature\Notifications\NotificationsTestCase;

/**
 * What the board is told of the reports part (docs/design.md D127, NTF-5, NTF-7, SEC-59): a person's
 * download of personal data, and a schedule made that sends a report holding personal data to the
 * holders of a role, each told to every holder of the board's role but the person who did it, naming that
 * person and the report. Every other export, a key's pull and each send of a schedule among them, and a
 * schedule that sends nothing personal, tell the board nothing: it was told when the key and the
 * schedule were made, and a notice for each would bury the rest.
 */
final class ReportBoardNoticesTest extends NotificationsTestCase
{
    public function test_the_board_is_told_of_a_persons_download_of_personal_data_and_of_no_other_export(): void
    {
        $this->transport();
        [$first, $second] = [$this->boardMember(), $this->boardMember()];
        $exporter = $this->people->person(name: 'Sample Exporter');

        foreach ([ExportPath::KeyPull, ExportPath::Schedule, ExportPath::Shown, ExportPath::Download] as $path) {
            $this->listen($this->hook(HookName::ReportExported, ['exportId' => $this->ids->next()->value, 'personId' => $exporter->public_id, 'path' => $path->value, 'rowCount' => 3, 'peopleCount' => 3, 'personalDownload' => false]));
        }
        $this->assertSame([[], []], [$this->boardMessages($first), $this->boardMessages($second)]);
        $this->listen($this->hook(HookName::ReportExported, ['exportId' => $this->ids->next()->value, 'personId' => $exporter->public_id, 'path' => ExportPath::PersonalDownload->value, 'rowCount' => 3, 'peopleCount' => 3, 'personalDownload' => true], causedBy: $exporter));

        foreach ([$first, $second] as $holder) {
            $this->assertSame(['board.personalDataExported'], array_map(static fn (Message $message): ?string => $message->notification_key, $this->boardMessages($holder)), 'Each holder of the board is told.');
        }
        $this->assertStringContainsString('Sample Exporter downloaded the personal data', $this->outbox->to($this->emailOf($first))[0]->text);
    }

    public function test_the_board_is_told_of_a_schedule_made_that_sends_personal_data_to_a_role_and_of_no_other(): void
    {
        $this->transport();
        $holder = $this->boardMember();
        $maker = $this->people->person(name: 'Sample Scheduler');

        $this->listen($this->hook(HookName::ReportScheduleCreated, ['reportScheduleId' => $this->ids->next()->value, 'madeByPersonId' => $maker->public_id, 'reportKey' => 'peopleList', 'sendsPersonalData' => false]));
        $this->assertSame([], $this->boardMessages($holder));
        $this->listen($this->hook(HookName::ReportScheduleCreated, ['reportScheduleId' => $this->ids->next()->value, 'madeByPersonId' => $maker->public_id, 'reportKey' => 'peopleList', 'sendsPersonalData' => true]));

        $this->assertSame(['board.personalReportScheduled'], array_map(static fn (Message $message): ?string => $message->notification_key, $this->boardMessages($holder)));
        $this->assertStringContainsString('Sample Scheduler scheduled the report', $this->outbox->to($this->emailOf($holder))[0]->text);
    }

    /**
     * A person who holds the board's starting role.
     */
    private function boardMember(): Person
    {
        $person = $this->knownPerson();
        $board = (new Role)->newQuery()->where('starting_key', StartingRoles::keyOf(StartingRoles::BOARD))->whereNull('retired_at')->firstOrFail();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $board, null, ActedBy::system()));

        return $person;
    }

    /**
     * The messages of the board's notices a person was sent.
     *
     * @param  Person  $person  The person.
     * @return list<Message>
     */
    private function boardMessages(Person $person): array
    {
        return array_values(array_filter($this->messagesOf($person), static fn (Message $message): bool => str_starts_with((string) $message->notification_key, 'board.')));
    }
}

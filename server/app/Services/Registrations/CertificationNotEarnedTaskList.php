<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Sessions\ProgramType;
use App\Enums\Tasks\TaskRecordType;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;
use Illuminate\Database\Eloquent\Builder;

/**
 * The tasks of the list of certifications not earned (QUE-2, QUE-3, CERT-5): each
 * confirmed registration, in a class not canceled, that was taken without a certification its program
 * requires, whose person now neither holds that certification nor has it on its way, or stops counting
 * it on its way because the session has started. A class that has started is judged by the
 * certification as it stood when it started, so one held then, or granted since, makes no
 * item when it expires or is revoked afterwards. It is about the person registered, since the first of
 * the moment what gave the certification stopped giving it and the class starting, and
 * never before it was confirmed. A registration whose prerequisite class was not passed, whose class has
 * not started, is the system's to cancel ({@see PrerequisiteCancels}): it is no item while its window to
 * register for another class stands, and is one from the moment it is due to be canceled, so it stays only
 * where the system's cancel is refused, as by a dispute or a payment company that cannot be reached. It
 * leaves when the certification is granted or the registration is canceled. A registration an admin made
 * past the requirement is never an item. Nothing is canceled, and nothing given back, by the task list: an
 * admin cancels the registration as an admin's cancel does, or lets it stand. Its items and its count are
 * read in a fixed number of statements.
 *
 * Whether it was taken without a certification its program requires is the one fact stored, on the
 * registration as it is confirmed, since the records cannot tell it afterwards from an admin's
 * registration past the requirement; the rest is worked out each time (P6).
 */
final readonly class CertificationNotEarnedTaskList implements TaskListReader
{
    /**
     * @param  CertificationsOnTheWay  $onItsWay  Whether each still has what its program requires on its way.
     * @param  PrerequisiteWindows  $windows  Whether one whose prerequisite class was not passed is still the
     *                                        system's to cancel.
     */
    public function __construct(private CertificationsOnTheWay $onItsWay, private PrerequisiteWindows $windows) {}

    /**
     * Every registration whose certification on its way was not earned in time.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return $this->getDetails(array_values($this->taken()->get()->all()));
    }

    /**
     * How many registrations are items.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->list());
    }

    /**
     * One registration, while it is an item.
     *
     * @param  PublicId  $recordId  The registration's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        return $this->getDetails(array_values($this->taken()->where('public_id', $recordId->value)->get()->all()))[0] ?? null;
    }

    /**
     * The confirmed registrations, not canceled, in classes not canceled, taken without a certification
     * their program requires, oldest first.
     *
     * @return Builder<Registration>
     */
    private function taken(): Builder
    {
        return Registration::query()
            ->where('certification_on_its_way', true)
            ->whereNotNull('confirmed_at')
            ->whereNull('canceled_at')
            ->whereIn('session_id', Session::query()->select('id')->whereIn('program_id', Program::query()->select('id')->where('type', ProgramType::ClassProgram->value))->whereNull('canceled_at'))
            ->orderBy('id');
    }

    /**
     * The items of those of some registrations whose certification was not earned in time.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return list<TaskDetails>
     */
    private function getDetails(array $registrations): array
    {
        $since = $this->onItsWay->notEarned($registrations);
        // One whose prerequisite class was not passed is the system's to settle: none while its window
        // stands, and one from the moment it is due to be canceled, which stays only where the cancel is refused.
        foreach ($this->windows->of(array_values(array_filter($registrations, static fn (Registration $registration): bool => isset($since[$registration->id])))) as $key => $window) {
            if ($window->due === null) {
                unset($since[$key]);
            } else {
                $since[$key] = $window->dueSince;
            }
        }
        $kept = array_values(array_filter($registrations, static fn (Registration $registration): bool => isset($since[$registration->id])));
        $people = $kept === [] ? [] : Person::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $kept))))->get()->keyBy('id')->all();
        $items = [];
        foreach ($kept as $registration) {
            $person = $people[$registration->person_id] ?? null;
            if ($person instanceof Person) {
                $items[] = new TaskDetails(TaskRecordType::Registration, $registration->publicId(), $person, $since[$registration->id]);
            }
        }

        return $items;
    }
}

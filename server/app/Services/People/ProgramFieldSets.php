<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Services\Audit\AuditPath;
use App\Support\People\EmergencyContact;
use App\Support\People\ProfileFieldValueToSet;
use App\Support\People\UpdateDetailsRequest;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * A student's fields set by their instructor through a program (docs/design.md EVT-1, MEM-13, AGE-1): the
 * date of birth, the emergency contact and values of the organization's fields, each through the one
 * service its own set uses, so there is no second way to write any of them, in one transaction. Who may
 * set which is decided before this is asked. A set whose value equals the one stored is taken and written
 * to the trail as a set with no difference ({@see AuditPath::recordUnchanged()}), since an instructor
 * confirming a value on record is itself the fact the person's history keeps; a value of an
 * organization's field the person never had, sent as none, leaves no row to name and writes nothing.
 */
final readonly class ProgramFieldSets
{
    /** The columns of the emergency contact. */
    private const array EMERGENCY_CONTACT_COLUMNS = ['emergency_contact_name', 'emergency_contact_phone', 'emergency_contact_relationship'];

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction the sets run in. Its default connection is asked at each call.
     * @param  PersonRepository  $people  Corrects the date of birth and changes the emergency contact.
     * @param  ProfileFields  $fields  Sets the values of the organization's fields.
     * @param  AuditPath  $audit  Writes a set with no difference.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private PersonRepository $people,
        private ProfileFields $fields,
        private AuditPath $audit,
    ) {}

    /**
     * Set what is sent, all of it or none.
     *
     * @param  Person  $person  The person.
     * @param  bool  $setsDateOfBirth  Whether the date of birth is sent.
     * @param  ?\DateTimeImmutable  $dateOfBirth  The day; null removes it.
     * @param  bool  $setsEmergencyContact  Whether the emergency contact is sent.
     * @param  ?EmergencyContact  $emergencyContact  The contact; null removes it.
     * @param  list<ProfileFieldValueToSet>  $values  The values of the organization's fields, each a field the caller may set.
     * @param  list<VisibilityClass>  $seen  The classes of the person's fields the caller sees.
     * @param  list<string>  $listed  The keys of the organization's fields the caller may set beyond those classes.
     * @return Person|Refusal The person as stored after; what {@see PersonRepository::updateDetails()} or {@see ProfileFields::set()} refuses, each value named by its place in `profileFields`, for which the operation's transaction keeps nothing.
     */
    public function set(Person $person, bool $setsDateOfBirth, ?\DateTimeImmutable $dateOfBirth, bool $setsEmergencyContact, ?EmergencyContact $emergencyContact, array $values, array $seen, array $listed): Person|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($person, $setsDateOfBirth, $dateOfBirth, $setsEmergencyContact, $emergencyContact, $values, $seen, $listed): Person|Refusal {
            $person->refresh();
            $unchanged = [];
            if ($setsDateOfBirth) {
                $before = $person->date_of_birth;
                $person = $this->people->correctDateOfBirth($person, $dateOfBirth);
                if ($person->date_of_birth === $before) {
                    $unchanged[] = 'date_of_birth';
                }
            }
            if ($setsEmergencyContact) {
                $before = $this->emergencyColumns($person);
                $changed = $this->people->updateDetails($person, new UpdateDetailsRequest(changesEmergencyContact: true, emergencyContact: $emergencyContact));
                if ($changed instanceof Refusal) {
                    return $changed;
                }
                $person = $changed;
                if ($this->emergencyColumns($person) === $before) {
                    array_push($unchanged, ...self::EMERGENCY_CONTACT_COLUMNS);
                }
            }
            if ($unchanged !== []) {
                $this->audit->recordUnchanged($person, $unchanged);
            }
            if ($values !== []) {
                $before = [];
                foreach ($values as $value) {
                    $field = $this->fields->find($value->fieldKey);
                    $before[$value->fieldKey] = $field === null ? null : $this->fields->valueOf($person, $field)?->value;
                }
                $set = $this->fields->set($person, $values, $seen, $listed, 'profileFields');
                if ($set instanceof Refusal) {
                    return $set;
                }
                foreach ($values as $value) {
                    $field = $this->fields->find($value->fieldKey);
                    $stored = $field === null ? null : $this->fields->valueOf($person, $field);
                    if ($stored !== null && $stored->value === $before[$value->fieldKey]) {
                        $this->audit->recordUnchanged($stored, ['value']);
                    }
                }
            }

            return $person;
        });
    }

    /**
     * The person's emergency contact as stored, for comparing.
     *
     * @param  Person  $person  The person.
     * @return array<string, mixed>
     */
    private function emergencyColumns(Person $person): array
    {
        $columns = [];
        foreach (self::EMERGENCY_CONTACT_COLUMNS as $column) {
            $columns[$column] = $person->getAttribute($column);
        }

        return $columns;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonPhotoFiles;
use App\Contracts\Permissions\BatchVisibility;
use App\Contracts\Permissions\PeopleAuthorization;
use App\Contracts\Permissions\StudentAuthorization;
use App\Enums\CallerType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\ResponseWriter;
use App\Support\Api\SeenClasses;
use App\Support\Api\TokenChoice;
use App\Support\Contract\References;
use App\Support\Files\PictureAddresses;
use App\Support\PublicId;
use Illuminate\Database\Eloquent\Model;

/**
 * The picture beside each person an answer mentions (docs/design.md MEM-13, SEC-10, API-5): the address of
 * `readPersonPhoto` for that person, `photoUrl` of the contract's `personReference`, given to exactly the
 * callers that read gives the picture to ({@see self::picturesGiven()}). It is null where the person has no picture, and left out for any other caller, who
 * is still given the name. The answer writer reads it for the whole answer before writing it
 * ({@see ResponseWriter}): what the caller sees of every person mentioned, the students among them and their
 * pictures, each in a fixed number of statements however many people the answer mentions, so a list stays
 * level as its rows grow. A mention stamps no role as used and counts no person answered.
 *
 * What is read is kept for the caller until it is forgotten. What the caller sees of a person the request worked
 * out already is taken from {@see SeenClasses}, and what is read here is not kept there, so the answer's own
 * questions are asked as they were.
 */
final class MentionPhotos
{
    /** @var \WeakMap<Caller, array<string, ?string>> By the caller, then the person's public id: the address, or null for none; a person missing is left out. */
    private \WeakMap $kept;

    /** @var \WeakMap<Caller, array<int, true>> By the caller, the mentions read, by the object: a mention outside a field that declares a person carries no address. */
    private \WeakMap $read;

    /**
     * @param  Authorizer  $permissions  Which classes the caller sees of one person.
     * @param  SeenClasses  $seen  What the caller sees of each person, where the request worked it out already.
     * @param  PersonPhotoFiles  $photos  Who has a picture, and when it was kept.
     * @param  PictureAddresses  $addresses  The address of each picture.
     * @param  PeopleAuthorization  $authorization  Whom the caller holds the photo's read for.
     * @param  ?StudentAuthorization  $students  Which people are the caller's students; null where nobody is.
     * @param  ?BatchVisibility  $many  Which classes the caller sees of many people at once; null to ask once a person.
     */
    public function __construct(
        private readonly Authorizer $permissions,
        private readonly SeenClasses $seen,
        private readonly PersonPhotoFiles $photos,
        private readonly PictureAddresses $addresses,
        private readonly PeopleAuthorization $authorization,
        private readonly ?StudentAuthorization $students = null,
        private readonly ?BatchVisibility $many = null,
    ) {
        $this->kept = new \WeakMap;
        $this->read = new \WeakMap;
    }

    /**
     * Read the pictures of every person an answer mentions, for the caller.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  object  $answer  What the operation returned.
     */
    public function read(Caller $caller, object $answer): void
    {
        $mentions = [];
        $visited = [];
        self::collect($answer, $mentions, $visited);
        $this->read[$caller] = array_fill_keys(array_keys($mentions), true);
        $kept = [];
        if ($mentions === []) {
            $this->kept[$caller] = $kept;

            return;
        }
        $people = [];
        $classes = [];
        $unknown = [];
        foreach ($mentions as $reference) {
            $person = $reference->person();
            if ($person === null) {
                continue;
            }
            $people[$person->id] = $person;
            if ($reference->visibleClasses() !== null) {
                $classes[$person->public_id] = $reference->visibleClasses();
            }
        }
        foreach ($people as $person) {
            if (isset($classes[$person->public_id])) {
                continue;
            }
            $known = $this->seen->known($caller, $person->publicId());
            if ($known !== null) {
                $classes[$person->public_id] = $known;
            } else {
                $unknown[] = $person;
            }
        }
        if ($unknown !== [] && $this->many !== null) {
            $many = $this->many->listVisibleClasses($caller, $unknown);
            foreach ($unknown as $person) {
                $classes[$person->public_id] = $many[$person->public_id] ?? [];
            }
        }
        foreach ($unknown as $person) {
            $classes[$person->public_id] ??= $this->permissions->visibleClasses($caller, $person->publicId());
        }
        $given = array_intersect_key($people, $this->picturesGiven($caller, array_values($people), $classes));
        $pictures = $this->photos->getGivenPhotos(array_keys($given));
        foreach ($given as $key => $person) {
            $picture = $pictures[$key] ?? null;
            $kept[$person->public_id] = $picture === null ? null : $this->addresses->ofPerson($person->publicId(), $picture->keptAt);
        }
        $this->kept[$caller] = $kept;
    }

    /**
     * Which of some people the caller is given the picture of, by exactly the question `readPersonPhoto`
     * asks: its route's key, `members.personPhoto.view`, for every record or through its mine twin's built-in
     * relationships (guardian, own, student), within what the token reaches; and then, as the read does, the
     * person's `profile` class seen, or the person the caller's student. A child seeing their guardian's
     * profile, a role with `members.person.view` alone and a token narrowed away from the members area are
     * all refused it, as the read refuses them.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Person>  $people  The people.
     * @param  array<string, list<VisibilityClass>>  $classes  What the caller sees of each, by public id.
     * @return array<int, true> By the row keys of those whose picture is given.
     */
    public function picturesGiven(Caller $caller, array $people, array $classes): array
    {
        if ($people === [] || ! TokenChoice::admits($caller, Permission::MembersPersonPhotoView, false, TokenScope::Everything)) {
            return [];
        }
        $held = $this->authorization->listAuthorizedPeopleUnstamped($caller, Permission::MembersPersonPhotoView, $people);
        $students = $this->students !== null && $caller->type() === CallerType::Person ? array_flip($this->students->listStudentsAmong($caller, $people)) : [];
        $given = [];
        foreach ($people as $person) {
            if (isset($held[$person->id]) && (isset($students[$person->id]) || in_array(VisibilityClass::Profile, $classes[$person->public_id] ?? [], true))) {
                $given[$person->id] = true;
            }
        }

        return $given;
    }

    /**
     * The picture beside a person mentioned, as read for the caller: its address, null for none, or false where
     * it is left out.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Reference  $reference  The mention.
     */
    public function of(Caller $caller, Reference $reference): string|false|null
    {
        $kept = $this->kept[$caller] ?? [];

        return isset(($this->read[$caller] ?? [])[spl_object_id($reference)]) && array_key_exists($reference->id->value, $kept) ? $kept[$reference->id->value] : false;
    }

    /**
     * Forget what was read, for every caller.
     */
    public function forget(): void
    {
        $this->kept = new \WeakMap;
        $this->read = new \WeakMap;
    }

    /**
     * Every mention of a person a value holds, however deep, in a field that declares it mentions a person
     * (`#[References('person')]`), which the contract writes as a `personReference`: a resource's public fields,
     * a list's items and a JSON object's values; a model, a moment, an id and an enum hold none.
     *
     * @param  object|array<mixed>|scalar|null  $value  The value.
     * @param  array<int, Reference>  $mentions  The mentions found, by the object.
     * @param  array<int, true>  $visited  The objects walked.
     * @param  bool  $ofPerson  Whether the field that holds the value declares it mentions a person.
     *
     * @param-out array<int, Reference> $mentions
     * @param-out array<int, true> $visited
     */
    private static function collect(mixed $value, array &$mentions, array &$visited, bool $ofPerson = false): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                self::collect($item, $mentions, $visited, $ofPerson);
            }

            return;
        }
        if (! is_object($value) || $value instanceof Model || $value instanceof \DateTimeInterface || $value instanceof \UnitEnum || $value instanceof PublicId || $value instanceof \Closure) {
            return;
        }
        $id = spl_object_id($value);
        if ($value instanceof Reference) {
            if ($ofPerson && $value->ofPerson()) {
                $mentions[$id] = $value;
            }

            return;
        }
        if (isset($visited[$id])) {
            return;
        }
        $visited[$id] = true;
        $fields = self::personFieldsOf($value);
        foreach (get_object_vars($value) as $name => $field) {
            self::collect($field, $mentions, $visited, $value instanceof \stdClass ? $ofPerson : isset($fields[$name]));
        }
    }

    /**
     * The public fields of a value's class that declare they mention a person, read once a class.
     *
     * @param  object  $value  The value.
     * @return array<string, true> By the field's name.
     */
    private static function personFieldsOf(object $value): array
    {
        static $known = [];
        $class = $value::class;
        if (! isset($known[$class])) {
            $known[$class] = [];
            foreach ((new \ReflectionClass($value))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
                $references = $property->getAttributes(References::class);
                if ($references !== [] && $references[0]->newInstance()->type === References::PERSON) {
                    $known[$class][$property->getName()] = true;
                }
            }
        }

        return $known[$class];
    }
}

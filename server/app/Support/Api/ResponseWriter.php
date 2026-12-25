<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\Authorizer;
use App\Contracts\BilledRecordResource;
use App\Contracts\Permissions\BatchVisibility;
use App\Contracts\Permissions\FieldsShownByRole;
use App\Contracts\Permissions\RecordAuthorization;
use App\Contracts\PersonRecordResource;
use App\Contracts\PersonRecordVisibility;
use App\Contracts\ReadAsWhole;
use App\Contracts\RowResource;
use App\Contracts\TextResource;
use App\Enums\CallerType;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Middleware\SetResponseStatus;
use App\Http\Resources\Reference;
use App\Services\Files\StoredFiles;
use App\Services\Permissions\MentionPhotos;
use App\Services\Permissions\PersonMentions;
use App\Services\Permissions\PersonReads;
use App\Services\Permissions\RecordPermissions;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\FieldPresence;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\Files\StoredFileDownload;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * Turns what an operation returned into its answer (API-1, API-3, API-6, SEC-10).
 *
 * An operation returns a resource, null, or a {@see Refusal}. A resource is a `final readonly` class
 * whose public typed properties are the answer's fields, in their order: a string, number, boolean or
 * null as it is, a backed enum as its value, a {@see PublicId} as its text, a moment in UTC ISO 8601, a
 * list item by item, a map (`array<string, T>`) as an object of its values, empty or not, a JSON object
 * kept as a `\stdClass` as the object it is, keyed by numbers or empty, and another resource as an
 * object, empty or not. A null field marked {@see MayBeLeftOut} is left out. A record is read by its own
 * permission, its own limits and its own relationships, which its operation asked: a record it only
 * mentions never hides it, drops its row or blanks its fields. A mention of a person ({@see Reference})
 * is given to a person signed in and to an integration key; a caller not signed in (a frontend's key
 * alone, a link's or a hand-over's token, no credential) is given it only of its own person, as a field
 * with no class of a person's record is, so such a caller is answered no person it was not before. A
 * mention of a person carries the address of their picture, `photoUrl`, read for the whole answer before
 * it is written ({@see MentionPhotos}): null where they have none, and left out where the caller is not
 * given it. A resource that is one person's record ({@see PersonRecordResource}) may carry a
 * {@see Visibility} on a private field, and that field leaves only when the permission function says the
 * caller may see its class for that person; a nested record is judged for its own person. A person read
 * whole ({@see ReadAsWhole}) is given only to a caller who reaches the person as the list of people does
 * ({@see PersonReads}). A record read for its caller with a page of people ({@see PersonRecordVisibility})
 * carries the classes the permission function gave it, and a field marked {@see VisibleOutsideClass}
 * leaves too where that record says the caller is given it. A record billed to the caller
 * ({@see BilledRecordResource}) is judged as the caller's own, and so is each record it holds of its own
 * person, whether or not the caller is related to that person now. A record is given whole or not at
 * all, by construction: a person's record whose field marked {@see AlwaysPresent} the caller may not
 * see, or whose such field holds a record that is not given, is not given; and a resource that is not a
 * person's is not given when a field that is neither nullable nor {@see MayBeLeftOut} holds a record
 * that is not given, since the contract requires that field. Such a field that is nullable is answered
 * null, and one marked {@see MayBeLeftOut} is left out. Which field is always there is
 * {@see FieldPresence}'s rule, the one the contract is written from. In a list a record not given is left
 * out of the list; as the whole answer it is refused at the records, as a record the caller may not
 * reach is, naming the key that shows the class of the field it could not leave out
 * ({@see RecordPermissions::notPermitted()}), and the API layer then rolls back whatever the operation
 * wrote and counts the refusal against the caller, as it counts one for a record it may not reach
 * ({@see ResponseWithheld}). A field marked {@see ShownWith} leaves only for a caller who holds its
 * permission for the record the resource names ({@see ShownForRecord}), or for every record where the
 * resource names none, and is otherwise left out, never written null; it is never always there. Each
 * item of a page of a list ({@see Page}) is a row, and a row leaves out every field marked
 * {@see ReadAlone} without reading it, so a list builds its rows without those fields, null in PHP;
 * anywhere else such a field is written as any other, and one the caller may see that is null where its
 * `@var` says it holds a value is a mistake. A field marked {@see IncludeDependent} is left out of every
 * row, and wherever it is null, which it is unless the call sent `include`. Each field's marks and doc
 * type are read from its class's plan ({@see ResourceFieldCatalogue}), once for each class in a process,
 * never again for each item of a list. Null is an answer with no body, 204 unless the operation declares
 * otherwise. A refusal is the one envelope. A stored file ({@see StoredFileDownload}, what
 * {@see StoredFiles::download()} gives) is its own response: its bytes as an attachment, marked as
 * nothing along the way may keep, typed as its bytes are and in a sandbox (SEC-17, SEC-62); a file of a
 * person's record is given only where the caller may see the class its purpose declares of that person,
 * and counts as that person answered. A text document ({@see TextResource}) is its text, sent as its
 * class's media type in UTF-8, and counts as no person answered. The status of a success is set
 * afterwards by the route's {@see SetResponseStatus}, where one is declared. The people the written
 * answer holds, counting only the person records actually written, are kept on the request
 * ({@see ResponsePeople}) for a repeat of an idempotency key, with each person named whom a rule of their
 * part gave the caller ({@see Reference::onRoster()}) for a repeat to ask again; and the classes of
 * another person's fields that left in it are told to the permissions part ({@see FieldsShownByRole}),
 * which stamps the roles that showed them as used (PRM-8).
 */
final readonly class ResponseWriter
{
    /** The field of a mention of a person that holds the address of their picture ({@see MentionPhotos}). */
    public const string PHOTO_URL = 'photoUrl';

    /**
     * How every answer is written as JSON: `<`, `>` and `&` as escapes, so text a person wrote never
     * reads as markup to a browser that guesses an answer is a page (SEC-19). A decoded answer is the same.
     */
    public const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR;

    /**
     * @param  Authorizer  $permissions  Says which visibility classes the caller may see.
     * @param  FieldsShownByRole  $shown  Stamps the roles that showed another person's fields.
     * @param  ResourceFieldCatalogue  $catalogue  The plan of each resource class's fields: its marks, and whether its doc type declares a map.
     * @param  VisibleClasses  $seen  What the caller sees of each person, kept for the caller's request and shared with what the operation asked.
     * @param  RecordTag  $tags  Makes each record's version tag.
     * @param  ?PersonReads  $reads  Whether the caller reaches a person read whole; null where a stand-in permission answer is
     *                               asked alone, which then gives a whole person to a caller who sees any class of theirs.
     * @param  ?PersonMentions  $mentions  Whether a person a record mentions is given to the caller; null to ask the
     *                                     same rule of `$permissions` and `$seen`.
     * @param  ?MentionPhotos  $photos  The picture beside each person an answer mentions, read for the whole answer; null to give none.
     */
    public function __construct(
        private Authorizer $permissions,
        private FieldsShownByRole $shown = new NoFieldsShownByRole,
        private ResourceFieldCatalogue $catalogue = new ResourceFieldCatalogue,
        private VisibleClasses $seen = new VisibleClasses,
        private RecordTag $tags = new RecordTag,
        private ?PersonReads $reads = null,
        private ?PersonMentions $mentions = null,
        private ?MentionPhotos $photos = null,
    ) {}

    /**
     * The answer to a request.
     *
     * @param  object|array<mixed>|scalar|null  $result  What the operation returned: a resource, null, a refusal, a stored file, a text document, or a response it made itself; anything else is a mistake.
     * @param  Request  $request  The request, which carries the caller.
     *
     * @throws \LogicException When the operation returned something that is none of those.
     */
    public function write(mixed $result, Request $request): BaseResponse
    {
        if ($result instanceof BaseResponse) {
            return $result;
        }
        if ($result instanceof Refusal) {
            return new RefusalResponse($result);
        }
        if ($result instanceof StoredFileDownload) {
            return $this->file($result, $request);
        }
        if ($result instanceof TextResource) {
            ResponsePeople::keep($request, []);

            return new Response($result->text(), 200, ['Content-Type' => $result::mediaType().'; charset=utf-8']);
        }
        if ($result === null) {
            return new Response('', 204);
        }
        if (! is_object($result)) {
            throw new \LogicException('An operation returns a resource, null or a refusal, and this one returned a '.get_debug_type($result).'.');
        }
        $caller = Caller::of($request);
        $people = [];
        $reached = [];
        $print = [];
        $hiddenBy = null;
        if (self::isPageOfList($result)) {
            $this->readPeopleOfPage($caller, $result);
        }
        $this->photos?->read($caller, $result);
        $fields = $this->given($result, $caller, $people, $reached, $print, hiddenBy: $hiddenBy);
        $this->photos?->forget();
        if ($fields === null) {
            ResponsePeople::keep($request, []);

            // Named by the class whose field the answer could not leave out, or the key that reads a person, so never a key the caller holds (PRM-8).
            return new RefusalResponse(RecordPermissions::notPermitted($request, $hiddenBy ?? Permission::MembersPersonView));
        }
        ResponsePeople::keep($request, array_map(static fn (array $person): array => array_values($person[1]), $people), $reached);
        foreach ($people as [$personId, $classes]) {
            if ($caller->personId === null || ! $caller->personId->equals($personId)) {
                $this->shown->recordShown($caller, $personId, array_values($classes));
            }
        }

        return EntityTagHeader::set(new JsonResponse(json_encode((object) $fields, self::JSON_FLAGS), 200, [], 0, true));
    }

    /**
     * A stored file as the answer. A file of a person's record is given only to a caller who may see the
     * class its purpose declares of that person, and is otherwise refused at the records, naming the key that
     * shows the class; given, it is one
     * person answered, and the class is told to the permissions part as shown, unless the person is the
     * caller.
     *
     * @param  StoredFileDownload  $file  The file.
     * @param  Request  $request  The request, which carries the caller.
     */
    private function file(StoredFileDownload $file, Request $request): BaseResponse
    {
        // A file that goes with its record, read by its own permission, is no person's private field.
        if ($file->personId === null || $file->visibility === null) {
            ResponsePeople::keep($request, []);

            return $file->toResponse($request);
        }
        $caller = Caller::of($request);
        if (! in_array($file->visibility, $this->permissions->visibleClasses($caller, $file->personId), true)) {
            ResponsePeople::keep($request, []);

            return new RefusalResponse(RecordPermissions::notPermitted($request, $file->visibility));
        }
        ResponsePeople::keep($request, [$file->personId->value => [$file->visibility]]);
        if ($caller->personId === null || ! $caller->personId->equals($file->personId)) {
            $this->shown->recordShown($caller, $file->personId, [$file->visibility]);
        }

        return $file->toResponse($request);
    }

    /**
     * A resource's fields, as the caller may see them: none where the resource is not given to the
     * caller at all.
     *
     * @param  object  $resource  The resource.
     * @param  Caller  $caller  Who is calling.
     * @return array<string, mixed>
     *
     * @throws \LogicException When the resource breaks the rules above.
     */
    public function fields(object $resource, Caller $caller): array
    {
        $people = [];
        $this->seen->forget();
        $reached = [];
        $print = [];
        $this->photos?->read($caller, $resource);
        $fields = $this->given($resource, $caller, $people, $reached, $print) ?? [];
        $this->photos?->forget();
        $this->seen->forget();

        return $fields;
    }

    /**
     * Whether a resource is given to the caller at all, written as an answer is and recording nothing. A record
     * whose every field the caller may not see is not given, and is refused at the records.
     *
     * @param  object  $resource  The record, as its read or its list's row builds it.
     * @param  Caller  $caller  Who is calling.
     * @param  bool  $row  Whether to write it as a row of a page of a list, without its fields read alone.
     *
     * @throws \LogicException When the resource breaks the rules above.
     */
    public function gives(object $resource, Caller $caller, bool $row): bool
    {
        $people = [];
        $this->seen->forget();
        $reached = [];
        $print = [];
        $given = $this->given($resource, $caller, $people, $reached, $print, $row) !== null;
        $this->seen->forget();

        return $given;
    }

    /**
     * A record's version tag as the caller would be given it, in the shape named, or null where the record is
     * not given to the caller or its class carries no tag (API-26). It is written as an answer
     * is, and records nothing: no person counted as answered, no role stamped as having shown a field.
     *
     * @param  object  $resource  The record, as its read or its list's row builds it.
     * @param  Caller  $caller  Who is calling.
     * @param  bool  $row  Whether to write it as a row of a page of a list, without its fields read alone.
     *
     * @throws \LogicException When the resource breaks the rules above.
     */
    public function tagOf(object $resource, Caller $caller, bool $row): ?string
    {
        $people = [];
        $this->seen->forget();
        $reached = [];
        $print = [];
        $tag = ($this->given($resource, $caller, $people, $reached, $print, $row) ?? [])[RecordTag::FIELD] ?? null;
        $this->seen->forget();

        return is_string($tag) ? $tag : null;
    }

    /**
     * A resource's fields, as the caller may see them, or null where it is not given to the caller.
     *
     * @param  object  $resource  The resource.
     * @param  Caller  $caller  Who is calling.
     * @param  array<string, array{0: PublicId, 1: array<string, VisibilityClass>}>  $people  The people whose records were written, with the classes of their fields written; a record's are added only once it is given.
     * @param  list<AuthorizedPerson>  $reached  The people named whom a rule of their part gave the caller, written so far ({@see Reference::onRoster()}).
     * @param  array<string, mixed>  $print  Set to the record's fingerprint, its fields as written without what its tag leaves out ({@see RecordTag}).
     * @param  bool  $row  Whether the resource is an item of a page of a list, which leaves out the fields read alone; a record made as a row ({@see RowResource}) is written as one wherever it stands.
     * @param  ?PublicId  $asOwn  The person whose records are given as the caller's own, inside a record billed to the caller ({@see BilledRecordResource}); null for none.
     * @param  VisibilityClass|Permission|null  $hiddenBy  Set, where the record is not given, to the class of the field it could not leave out, in it or in a record it holds, or to the key that reads a person.
     * @return ?array<string, mixed> With the record's tag in its place, where its class carries one.
     *
     * @param-out array<string, array{0: PublicId, 1: array<string, VisibilityClass>}> $people
     * @param-out list<AuthorizedPerson> $reached
     * @param-out array<string, mixed> $print
     * @param-out VisibilityClass|Permission|null $hiddenBy
     *
     * @throws \LogicException When the resource breaks the rules above.
     */
    private function given(object $resource, Caller $caller, array &$people, array &$reached, array &$print, bool $row = false, ?PublicId $asOwn = null, VisibilityClass|Permission|null &$hiddenBy = null): ?array
    {
        $class = $resource::class;
        // A record made as a row is written as one, though it is answered alone ({@see RowResource}).
        $row = $row || ($resource instanceof RowResource && $resource->isRow());
        $visible = null;
        $mentionsHidden = false;
        if ($resource instanceof Reference && ! $this->referenceGiven($resource, $caller, $reached, $asOwn, $hiddenBy)) {
            return null;
        }
        $isPerson = $resource instanceof PersonRecordResource;
        if ($resource instanceof BilledRecordResource && $caller->personId !== null && $resource->payerId()?->equals($caller->personId) === true) {
            $asOwn = $resource->personId();
        }
        $owner = $isPerson ? $resource->personId() : null;
        if ($isPerson) {
            $visible = match (true) {
                $owner === null => $this->listVisibleToEveryone($caller),
                // The caller is billed for the record that holds this one: its person is seen as the caller.
                $asOwn !== null && $caller->personId !== null && $owner->equals($asOwn) => $this->visibleClasses($caller, $caller->personId),
                // Read for its caller with its page, in one pass for the page.
                $resource instanceof PersonRecordVisibility && $resource->visibleClasses() !== null => $resource->visibleClasses(),
                default => $this->visibleClasses($caller, $owner),
            };
            // A personal token its person narrowed sees a person's fields of another area than members, their
            // money, roles and messages, only in an area it was given (API-18). The members fields are
            // the person's own, which every record of theirs is told by.
            $visible = TokenChoice::isNarrowed($caller)
                ? array_values(array_filter($visible, static fn (VisibilityClass $seen): bool => $seen->getVisibilityPermission()->area() === Area::Members || TokenChoice::isGrantedInAreaOf($caller, $seen->getVisibilityPermission())))
                : $visible;
            if ($this->signedInOrKey($caller)) {
                if ($resource instanceof ReadAsWhole && ($owner === null || ! $this->isAuthorizedWhole($caller, $owner, $visible))) {
                    $hiddenBy = Permission::MembersPersonView;

                    return null;
                }
            } else {
                // A caller not signed in sees a person only as its own: nothing of anyone else.
                $mentionsHidden = $visible === [];
            }
        }
        $fields = [];
        $prints = [];
        $found = [];
        $foundReached = [];
        $shownClasses = [];
        foreach ($this->catalogue->of($class) as $name => $plan) {
            $declared = $plan->visibility;
            if ($declared !== null && $visible === null) {
                throw new \LogicException($class.'::$'.$name.': only a field of a person\'s record carries a visibility class; a person record implements PersonRecordResource.');
            }
            $readAlone = $plan->readAlone;
            $includeDependent = $plan->includeDependent;
            if (($readAlone || $includeDependent) && $row) {
                continue;
            }
            $mayBeLeftOut = $plan->mayBeLeftOut;
            $required = $plan->withholds($isPerson);
            $beyond = $declared !== null && ! in_array($declared, $visible, true) && $plan->visibleOutsideClass
                && $resource instanceof PersonRecordVisibility && in_array($name, $resource->visibleOutsideClass(), true);
            $withheld = $declared !== null && $resource instanceof PersonRecordVisibility && in_array($name, $resource->withheldInClass(), true);
            if ($declared !== null ? (! in_array($declared, $visible, true) && ! $beyond) || $withheld : $mentionsHidden) {
                if ($required) {
                    $hiddenBy = $declared ?? Permission::MembersPersonView;

                    return null;
                }

                continue;
            }
            if (! $this->showsWith($resource, $plan, $caller) || ! $this->mentionShown($plan, $caller)) {
                continue;
            }
            $value = $resource->{$name};
            if ($readAlone && $value === null && ! $plan->allowsNull) {
                throw new \LogicException($class.'::$'.$name.': a field read alone is given a value wherever the record is answered but in a row of a list.');
            }
            if ($value === null && ($mayBeLeftOut || $includeDependent)) {
                continue;
            }
            $writtenPrint = null;
            $written = match (true) {
                is_array($value) && $plan->declaresMap => (object) $this->items($value, $caller, $found, $foundReached, $writtenPrint, false, $asOwn),
                is_array($value) && $resource instanceof Page && $name === 'items' => $this->items($value, $caller, $found, $foundReached, $writtenPrint, true, $asOwn),
                default => $this->value($value, $caller, $found, $foundReached, $writtenPrint, false, $asOwn, $hiddenBy),
            };
            $writtenPrint = is_array($writtenPrint) && is_object($written) ? (object) $writtenPrint : $writtenPrint;
            if ($written === Withheld::Record) {
                if ($required) {
                    return null;
                }
                if ($isPerson || $mayBeLeftOut) {
                    continue;
                }
                $written = null;
                $writtenPrint = null;
            }
            $fields[$name] = $written;
            if (! $plan->derived && ! $includeDependent) {
                $prints[$name] = $writtenPrint;
            }
            if ($declared !== null && ! $beyond) {
                $shownClasses[$declared->value] = $declared;
            }
        }
        // A mention of a person carries the address of their picture where the caller is given it, worked out at each read.
        $photo = $resource instanceof Reference && $resource->ofPerson() && $this->photos !== null ? $this->photos->of($caller, $resource) : false;
        if ($photo !== false) {
            $fields[self::PHOTO_URL] = $photo;
        }
        $personId = $isPerson ? $resource->personId() : null;
        if ($personId !== null && $fields !== []) {
            $found[$personId->value] = [$personId, [...$found[$personId->value][1] ?? [], ...$shownClasses]];
        }
        foreach ($found as $id => [$personId, $classes]) {
            $people[$id] = [$personId, [...$people[$id][1] ?? [], ...$classes]];
        }
        array_push($reached, ...$foundReached);
        $print = $prints;
        if (! $this->tags->carries($class)) {
            return $fields;
        }

        return $this->tags->placed($class, $fields, $this->tags->tag($prints, $row));
    }

    /**
     * Whether a reference is given to the caller (SEC-10): a mention of any record but a person always; a person
     * to a person signed in and to an integration key, which a mention opens nothing to; to a caller not signed
     * in, only its own person ({@see PersonMentions}). A person on a session's roster is recorded for a repeat to
     * ask again. Showing a mention stamps no role as used and counts no person answered. Where it is not given,
     * `$hiddenBy` is set to the key that reads a person.
     *
     * @param  Reference  $reference  The reference.
     * @param  Caller  $caller  Who is calling.
     * @param  list<AuthorizedPerson>  $reached  The people named whom a rule of their part gave the caller, written so far.
     * @param  ?PublicId  $asOwn  The person whose records are given as the caller's own, inside a record billed to the caller; null for none.
     * @param  VisibilityClass|Permission|null  $hiddenBy  Set to the key that reads a person where the reference is not given.
     *
     * @param-out list<AuthorizedPerson> $reached
     * @param-out VisibilityClass|Permission|null $hiddenBy
     */
    private function referenceGiven(Reference $reference, Caller $caller, array &$reached, ?PublicId $asOwn, VisibilityClass|Permission|null &$hiddenBy): bool
    {
        if (! $reference->ofPerson()) {
            return true;
        }
        $roster = $reference->authorizedPerson();
        if ($roster !== null) {
            $reached[] = $roster;

            return true;
        }
        $own = $asOwn !== null && $caller->personId !== null && $reference->id->equals($asOwn) ? $caller->personId : $reference->id;
        if (! ($this->mentions ?? new PersonMentions($this->permissions, $this->seen))->given($caller, $own)) {
            $hiddenBy = Permission::MembersPersonView;

            return false;
        }

        return true;
    }

    /**
     * Whether the caller is a person signed in or an integration key ({@see CallerType}), who is given every
     * mention of a person in a record it reads; any other caller is not signed in.
     *
     * @param  Caller  $caller  Who is calling.
     */
    private function signedInOrKey(Caller $caller): bool
    {
        return in_array($caller->type(), [CallerType::Person, CallerType::Key], true);
    }

    /**
     * Whether the caller reaches a person read whole, as the list of people does ({@see PersonReads}); with no
     * such check given, whether it sees any class of theirs.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person.
     * @param  list<VisibilityClass>  $visible  The classes of theirs the caller sees.
     */
    private function isAuthorizedWhole(Caller $caller, PublicId $personId, array $visible): bool
    {
        return $this->reads?->isAuthorizedForId($caller, $personId) ?? $visible !== [];
    }

    /**
     * Whether a field that mentions a record is given to the caller by the type it mentions (SEC-10): a mention of
     * an integration key is given to a person signed in and to a key, and left out for a frontend's key alone, a
     * link's or a hand-over's token and a call with no credential, which were never shown integration keys. Every
     * other field is, as far as this asks.
     *
     * @param  FieldPlan  $plan  The field's plan.
     * @param  Caller  $caller  Who is calling.
     */
    private function mentionShown(FieldPlan $plan, Caller $caller): bool
    {
        return $plan->references !== References::INTEGRATION_KEY
            || in_array($caller->type(), [CallerType::Person, CallerType::Key], true);
    }

    /**
     * The visibility classes of one person's fields the caller sees, asked of the permission function once
     * for each person in one answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person the fields belong to.
     * @return list<VisibilityClass>
     */
    private function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return $this->seen->of($caller, $personId, fn (): array => $this->permissions->visibleClasses($caller, $personId));
    }

    /**
     * What the caller sees of every person whose record a page of a list holds, however deep, asked of the
     * permission function once for them all and kept for the request ({@see VisibleClasses}), so writing the page
     * asks nothing more of each row's person and costs no more with more rows (API-5). A record read for its
     * caller with its page ({@see PersonRecordVisibility}) carries its classes and is not asked; a person already
     * known is not asked again; and where the permission function answers one person at a time, each is asked as
     * the page is written.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  object  $page  The page.
     */
    private function readPeopleOfPage(Caller $caller, object $page): void
    {
        if (! $this->permissions instanceof BatchVisibility) {
            return;
        }
        $owners = [];
        $visited = [];
        self::collectOwners($page, $owners, $visited);
        $unknown = array_values(array_filter($owners, fn (PublicId $personId): bool => $this->seen->known($caller, $personId) === null));
        if ($unknown === []) {
            return;
        }
        $classes = $this->permissions->listVisibleClassesOfIds($caller, $unknown);
        foreach ($unknown as $personId) {
            if (array_key_exists($personId->value, $classes)) {
                $this->seen->of($caller, $personId, static fn (): array => $classes[$personId->value]);
            }
        }
    }

    /**
     * Whether an answer is a page of a list: a {@see Page}, or a list's own page, whose fields are its `items` and
     * the cursors of the pages beside it, as the contract writes every page.
     *
     * @param  object  $answer  What the operation returned.
     */
    private static function isPageOfList(object $answer): bool
    {
        return $answer instanceof Page || (property_exists($answer, 'nextCursor') && isset($answer->items) && is_array($answer->items));
    }

    /**
     * The person of every record of one person a value holds, however deep, whose classes the writer would ask
     * of the permission function: a resource's public fields, a list's items and a JSON object's values; a model,
     * a moment, an id and an enum hold none.
     *
     * @param  object|array<mixed>|scalar|null  $value  The value.
     * @param  array<string, PublicId>  $owners  The people found, by public id.
     * @param  array<int, true>  $visited  The objects walked.
     *
     * @param-out array<string, PublicId> $owners
     * @param-out array<int, true> $visited
     */
    private static function collectOwners(mixed $value, array &$owners, array &$visited): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                self::collectOwners($item, $owners, $visited);
            }

            return;
        }
        if (! is_object($value) || $value instanceof Model || $value instanceof \DateTimeInterface || $value instanceof \UnitEnum || $value instanceof PublicId || $value instanceof \Closure) {
            return;
        }
        $id = spl_object_id($value);
        if (isset($visited[$id])) {
            return;
        }
        $visited[$id] = true;
        if ($value instanceof PersonRecordResource && ! ($value instanceof PersonRecordVisibility && $value->visibleClasses() !== null)) {
            $owner = $value->personId();
            if ($owner !== null) {
                $owners[$owner->value] = $owner;
            }
        }
        foreach (get_object_vars($value) as $field) {
            self::collectOwners($field, $owners, $visited);
        }
    }

    /**
     * Whether a field is given to the caller by its permission: one with no {@see ShownWith} always is, and
     * one with it only where the caller holds one of its permissions for the record the resource names, or
     * for every record where the resource names none, and a personal token its person narrowed was given
     * that permission's area (API-18), as a person's fields are kept to the areas it was given. Asking for
     * every record stamps the role that gives the permission as used, unless the field is declared not to
     * count as a use ({@see ShownWith::$countsAsUse}), when the question that stamps nothing is asked (PRM-8).
     *
     * @param  object  $resource  The resource.
     * @param  FieldPlan  $plan  The field's plan.
     * @param  Caller  $caller  Who is calling.
     */
    private function showsWith(object $resource, FieldPlan $plan, Caller $caller): bool
    {
        if ($plan->shownWith === null) {
            return true;
        }
        $record = $resource instanceof ShownForRecord ? $resource->shownFor() : null;
        foreach ($plan->shownWith as $permission) {
            if (TokenChoice::isNarrowed($caller) && ! TokenChoice::isGrantedInAreaOf($caller, $permission)) {
                continue;
            }
            if (! $resource instanceof ShownForRecord) {
                $holds = $plan->countsAsUse
                    ? $this->seen->holdsForEvery($caller, $permission, true, fn (): bool => $this->permissions->checkAllRecords($caller, $permission) === true)
                    : $this->seen->holdsForEvery($caller, $permission, false, fn (): bool => $this->holdsForEveryRecordUnstamped($caller, $permission));
                if ($holds) {
                    return true;
                }

                continue;
            }
            if ($record !== null && ! $caller->isNobody() && $this->seen->holds($caller, $record, $permission, fn (): bool => $this->permissions->checkRecord($caller, $permission, $record) === true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the caller holds a permission for every record, asked without stamping a use where the
     * permission function can be asked so; a stand-in for it in a test that offers no such question is asked
     * as it is.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    private function holdsForEveryRecordUnstamped(Caller $caller, Permission $permission): bool
    {
        return $this->permissions instanceof RecordAuthorization
            ? $this->permissions->checkAllRecordsUnstamped($caller, $permission) === true
            : $this->permissions->checkAllRecords($caller, $permission) === true;
    }

    /**
     * The items of a list or a map as the answer writer writes them, without those that are not given.
     *
     * @param  array<mixed>  $items  The items.
     * @param  Caller  $caller  Who is calling, for a record among them.
     * @param  array<string, array{0: PublicId, 1: array<string, VisibilityClass>}>  $people  The people written so far.
     * @param  list<AuthorizedPerson>  $reached  The people named whom a rule of their part gave the caller, written so far ({@see Reference::onRoster()}).
     * @param  array<mixed>|null  $print  Set to the items' fingerprint, as written without what a record's tag leaves out ({@see RecordTag}): an array, keyed as the items are.
     * @param  bool  $rows  Whether the items are the rows of a page of a list.
     * @param  ?PublicId  $asOwn  The person whose records are given as the caller's own; null for none.
     * @return array<mixed> A list stays a list.
     *
     * @param-out array<string, array{0: PublicId, 1: array<string, VisibilityClass>}> $people
     * @param-out list<AuthorizedPerson> $reached
     * @param-out array<mixed> $print
     */
    private function items(array $items, Caller $caller, array &$people, array &$reached, mixed &$print, bool $rows = false, ?PublicId $asOwn = null): array
    {
        $written = [];
        $prints = [];
        foreach ($items as $key => $item) {
            $value = $this->value($item, $caller, $people, $reached, $itemPrint, $rows, $asOwn);
            if ($value !== Withheld::Record) {
                $written[$key] = $value;
                $prints[$key] = $itemPrint;
            }
        }
        $print = array_is_list($items) ? array_values($prints) : $prints;

        return array_is_list($items) ? array_values($written) : $written;
    }

    /**
     * One field's value, as the answer writes it.
     *
     * @param  array<mixed>|scalar|object|resource|null  $value  The property's value.
     * @param  Caller  $caller  Who is calling, for a nested person record.
     * @param  array<string, array{0: PublicId, 1: array<string, VisibilityClass>}>  $people  The people written so far.
     * @param  list<AuthorizedPerson>  $reached  The people named whom a rule of their part gave the caller, written so far ({@see Reference::onRoster()}).
     * @param  array<mixed>|object|scalar|null  $print  Set to the value's fingerprint, as written without what a record's tag leaves out ({@see RecordTag}).
     * @param  bool  $row  Whether a record is a row of a page of a list.
     * @param  ?PublicId  $asOwn  The person whose records are given as the caller's own; null for none.
     * @param  VisibilityClass|Permission|null  $hiddenBy  Set, where a record is not given, to the class of the field it could not leave out, or to the key that reads a person.
     * @return mixed The value, or {@see Withheld::Record} for a record that is not given to the caller.
     *
     * @param-out array<string, array{0: PublicId, 1: array<string, VisibilityClass>}> $people
     * @param-out list<AuthorizedPerson> $reached
     * @param-out VisibilityClass|Permission|null $hiddenBy
     *
     * @throws \LogicException For a value an answer cannot carry.
     */
    private function value(mixed $value, Caller $caller, array &$people, array &$reached, mixed &$print, bool $row = false, ?PublicId $asOwn = null, VisibilityClass|Permission|null &$hiddenBy = null): mixed
    {
        $nested = [];
        $written = match (true) {
            $value === null, is_scalar($value) => $value,
            $value instanceof \BackedEnum => $value->value,
            $value instanceof PublicId => $value->value,
            $value instanceof \DateTimeInterface => \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            is_array($value) && array_is_list($value) => $this->items($value, $caller, $people, $reached, $nested, false, $asOwn),
            is_array($value) => (object) $this->items($value, $caller, $people, $reached, $nested, false, $asOwn),
            // A JSON object read with objects kept: an object, whatever its keys, empty or not.
            $value instanceof \stdClass => (object) $this->items(get_object_vars($value), $caller, $people, $reached, $nested, false, $asOwn),
            $value instanceof \UnitEnum => throw new \LogicException('An answer carries a backed enum, never a pure one.'),
            is_object($value) => ($given = $this->given($value, $caller, $people, $reached, $nested, $row, $asOwn, $hiddenBy)) === null ? Withheld::Record : (object) $given,
            default => throw new \LogicException('An answer cannot carry a '.get_debug_type($value).'.'),
        };
        // What is not a record or a list is its own fingerprint; a record's and a list's were made as they were written.
        $print = match (true) {
            is_array($written) => $nested,
            $written instanceof \stdClass => (object) $nested,
            default => $written,
        };

        return $written;
    }

    /**
     * The visibility classes of a record that belongs to nobody yet that the caller sees: those whose
     * permission the caller holds for every record, since no relationship to a person can give one.
     *
     * @param  Caller  $caller  Who is calling.
     * @return list<VisibilityClass>
     */
    private function listVisibleToEveryone(Caller $caller): array
    {
        return array_values(array_filter(VisibilityClass::cases(), fn (VisibilityClass $class): bool => $this->permissions->checkAllRecords($caller, $class->getVisibilityPermission()) === true));
    }
}

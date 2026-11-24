<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Permissions\BuiltInHolder;
use App\Support\Permissions\RoutePermission;

/**
 * One form by which a route declares the permission it asks (docs/design.md API-10, PRM-11, PRM-15), as
 * {@see CheckPermission::byPath()}, {@see CheckPermission::partOf()}, {@see CheckPermission::preview()} and
 * {@see CheckPermission::allPermissions()} make it, with who it is built in for and what the route says
 * beside it today. It never names a case of the permissions' catalogue: the key follows from the route by
 * rule ({@see RoutePermission}).
 *
 * A route never holds it: each form's static method returns the string the route's middleware list holds
 * ({@see self::middleware()}), and the readers parse it back. That string is this middleware's class, a colon,
 * and its parts joined by commas: the form's word first, then each part as `name=value`, a list's values joined
 * by `|`, and a pair of a path's parameter and a relationship written `parameter:relationship`. The first part
 * is a form's word and never a key, which is how {@see CheckPermission::handle()} tells it from the declarations
 * that name a key.
 */
final readonly class PermissionRoute
{
    /** The form that works out the key from the path and the method alone. */
    public const string BY_PATH = 'byPath';

    /** The form of a part of a record: the record's view for a GET, its edit otherwise. */
    public const string PART_OF = 'partOf';

    /** The form of a preview that is a read: what the operation it names asks, with who that is built in for. */
    public const string PREVIEW = 'preview';

    /** The form that asks All permissions. */
    public const string ALL_PERMISSIONS = 'allPermissions';

    /** Every form's word. */
    public const array FORMS = [self::BY_PATH, self::PART_OF, self::PREVIEW, self::ALL_PERMISSIONS];

    /** The part that names the resource, where it is not the path's word. */
    public const string RESOURCE = 'resource';

    /**
     * The part of {@see self::BY_PATH} that names the action, where the call asks a permission of its resource
     * other than its method's or its path's verb's: a small custom method that shares the edit of the record it
     * acts on, as sending a test of a notification does.
     */
    public const string ACTION = 'action';

    /** The part of {@see self::PART_OF} that names the record's resource. */
    public const string RECORD = 'record';

    /** The part of {@see self::PREVIEW} that names the operation previewed. */
    public const string OPERATION = 'operation';

    /** The relationships any one of which is answered beside the every-record key. */
    public const string ALSO_FOR = 'alsoFor';

    /** The relationships any one of which is answered, with nothing a role is given. */
    public const string ONLY_FOR = 'onlyFor';

    /** The relationship to each path parameter's record, all of which are needed, beside the every-record key. */
    public const string ALSO_FOR_EACH = 'alsoForEach';

    /** The relationship to each path parameter's record, all of which are needed, with nothing a role is given. */
    public const string ONLY_FOR_EACH = 'onlyForEach';

    /**
     * The relationships whose caller, refused the permission, is answered as for a record that does not exist
     * rather than refused it: each one the key's mine twin is built in for, which the operation itself is not
     * open to (R129). A device pointed at a class stands as its instructor.
     */
    public const string NOT_FOUND_TO = 'notFoundTo';

    /** That a member in good standing holds it. */
    public const string IN_GOOD_STANDING = 'inGoodStanding';

    /** That the operation acts only on the caller's own records, as `byPath(ownRecords: true)` says. */
    public const string OWN_RECORDS = 'ownRecords';

    /**
     * The relationships an operation on the caller's own records alone may build its permission in for, its path
     * naming no record: `own`; `scopeSubject` for what a link's token was issued for; `student` for the list of
     * people, which gives an instructor their students; `queueRole` for the records given to the caller's roles;
     * and `audience` for the pages written for the caller. Its own code asks each record it lists.
     */
    public const array OWN_RECORD_RELATIONSHIPS = [Relationship::Own, Relationship::QueueRole, Relationship::Audience, Relationship::ScopeSubject, Relationship::Student];

    /** That the operation's own code asks each record, as `byPath(eachRecord: true)` says. */
    public const string EACH_RECORD = 'eachRecord';

    /** That the operation names the person its path names, as `byPath(namingPerson: [])` says. */
    public const string NAMING_PERSON = 'namingPerson';

    /** The value of a part that is a mark and holds nothing more. */
    public const string MARKED = 'true';

    /** How the word a part names is written: one word in lowerCamelCase. */
    private const string WORD = '/^[a-z][A-Za-z0-9]*$/';

    /** The parts whose one value is a word: a resource, an action, a record or an operation. */
    private const array WORD_PARTS = [self::RESOURCE, self::ACTION, self::RECORD, self::OPERATION];

    /**
     * @param  string  $form  The form's word, one of {@see self::FORMS}.
     * @param  array<string, list<string>>  $parts  Each part by its name, with its values in order.
     */
    public function __construct(
        public string $form,
        public array $parts = [],
    ) {}

    /**
     * Read a form back from the middleware's parameters: the form's word, then each part.
     *
     * @param  list<string>  $values  The middleware's parameters.
     *
     * @throws \InvalidArgumentException When the first is no form's word, or a part is not `name=value`, is
     *                                   named twice, is not one this form takes, or one it needs is missing, or
     *                                   a resource, an action, a record or an operation is not one word, or is `mine`.
     */
    public static function parse(array $values): self
    {
        $form = $values[0] ?? '';
        if (! in_array($form, self::FORMS, true)) {
            throw new \InvalidArgumentException("'{$form}' is not a form of the permission's declaration");
        }
        $parts = [];
        foreach (array_slice($values, 1) as $part) {
            [$name, $value] = array_pad(explode('=', $part, 2), 2, null);
            if ($value === null || ! in_array($name, self::partsOf($form), true)) {
                throw new \InvalidArgumentException("the part '{$part}' is not one the form {$form} takes");
            }
            if (isset($parts[$name])) {
                throw new \InvalidArgumentException("the part {$name} is named twice");
            }
            $parts[$name] = $value === '' ? [] : explode('|', $value);
            if (in_array($name, self::WORD_PARTS, true) && (count($parts[$name]) !== 1 || preg_match(self::WORD, $parts[$name][0]) !== 1 || $parts[$name][0] === RoutePermission::MINE)) {
                throw new \InvalidArgumentException("the {$name} '{$value}' is not one word in lowerCamelCase");
            }
        }
        foreach (self::requiredOf($form) as $name) {
            if (! isset($parts[$name])) {
                throw new \InvalidArgumentException("the form {$form} names no {$name}");
            }
        }

        return new self($form, $parts);
    }

    /**
     * The parts a form takes.
     *
     * @param  string  $form  The form's word.
     * @return list<string>
     */
    private static function partsOf(string $form): array
    {
        $today = [self::OWN_RECORDS, self::EACH_RECORD, self::NAMING_PERSON];
        $builtIn = [self::ALSO_FOR, self::ONLY_FOR, self::ALSO_FOR_EACH, self::ONLY_FOR_EACH, self::IN_GOOD_STANDING, self::NOT_FOUND_TO, ...$today];

        // A preview asks what the operation it names asks, so it is built in only beside that key, and for no one
        // that operation is not: the route walk holds a preview's holders to at most its operation's.
        return match ($form) {
            self::BY_PATH => [self::RESOURCE, self::ACTION, ...$builtIn],
            self::PART_OF => [self::RECORD, ...$builtIn],
            self::PREVIEW => [self::OPERATION, self::ALSO_FOR, self::ALSO_FOR_EACH, self::IN_GOOD_STANDING, ...$today],
            default => $today,
        };
    }

    /**
     * The parts a form must name.
     *
     * @param  string  $form  The form's word.
     * @return list<string>
     */
    private static function requiredOf(string $form): array
    {
        return match ($form) {
            self::PART_OF => [self::RECORD],
            self::PREVIEW => [self::OPERATION],
            default => [],
        };
    }

    /**
     * A form with the parts named beside it, as the form's static method on {@see CheckPermission} takes them by
     * name. A list left null is not written; one given empty is written empty, which the route walk finds as built
     * in for nobody.
     *
     * @param  string  $form  The form's word.
     * @param  array<string, list<string>>  $parts  The form's own parts.
     * @param  ?list<Relationship|BuiltInHolder>  $alsoFor  Built in as well, for any one of these.
     * @param  ?list<Relationship|BuiltInHolder>  $onlyFor  Built in alone, for any one of these.
     * @param  ?array<string, Relationship>  $alsoForEach  Built in as well, for the relationship to each path parameter's record.
     * @param  ?array<string, Relationship>  $onlyForEach  Built in alone, for the relationship to each path parameter's record.
     * @param  bool  $inGoodStanding  Whether good standing gives the every-record key the route asks.
     * @param  bool  $ownRecords  Today's mark of an operation on the caller's own records alone.
     * @param  bool  $eachRecord  Today's mark of an operation whose own code asks each record.
     * @param  ?list<VisibilityClass>  $namingPerson  Today's mark of an operation about its path's person, with the
     *                                                classes it needs; their name when empty.
     * @param  ?list<Relationship>  $notFoundTo  The relationships whose caller, refused, is answered not found.
     */
    public static function declare(
        string $form,
        array $parts = [],
        ?array $alsoFor = null,
        ?array $onlyFor = null,
        ?array $alsoForEach = null,
        ?array $onlyForEach = null,
        bool $inGoodStanding = false,
        bool $ownRecords = false,
        bool $eachRecord = false,
        ?array $namingPerson = null,
        ?array $notFoundTo = null,
    ): self {
        $holders = static fn (array $named): array => array_map(static fn (Relationship|BuiltInHolder $holder): string => $holder->value, array_values($named));
        $pairs = static function (array $named): array {
            $pairs = [];
            foreach ($named as $parameter => $relationship) {
                $pairs[] = $parameter.':'.$relationship->value;
            }

            return $pairs;
        };
        $classes = $namingPerson === [] ? [VisibilityClass::Name] : $namingPerson;

        return new self($form, array_filter([
            ...$parts,
            self::ALSO_FOR => $alsoFor === null ? null : $holders($alsoFor),
            self::ONLY_FOR => $onlyFor === null ? null : $holders($onlyFor),
            self::ALSO_FOR_EACH => $alsoForEach === null ? null : $pairs($alsoForEach),
            self::ONLY_FOR_EACH => $onlyForEach === null ? null : $pairs($onlyForEach),
            self::IN_GOOD_STANDING => $inGoodStanding ? [self::MARKED] : null,
            self::OWN_RECORDS => $ownRecords ? [self::MARKED] : null,
            self::EACH_RECORD => $eachRecord ? [self::MARKED] : null,
            self::NAMING_PERSON => $classes === null ? null : array_map(static fn (VisibilityClass $class): string => $class->value, $classes),
            self::NOT_FOUND_TO => $notFoundTo === null ? null : $holders($notFoundTo),
        ], static fn (?array $values): bool => $values !== null));
    }

    /**
     * Read a form back from the whole of a route's middleware entry, `CheckPermission:<form>,<parts>`.
     *
     * @param  string  $middleware  The entry.
     *
     * @throws \InvalidArgumentException When it is no entry of {@see CheckPermission}, or no form, or a form badly written.
     */
    public static function of(string $middleware): self
    {
        if (! str_starts_with($middleware, CheckPermission::class.':')) {
            throw new \InvalidArgumentException("'{$middleware}' is not a declaration of the permission");
        }

        return self::parse(explode(',', substr($middleware, strlen(CheckPermission::class) + 1)));
    }

    /**
     * The values of a part; none where the part is not named.
     *
     * @param  string  $name  The part's name.
     * @return list<string>
     */
    public function part(string $name): array
    {
        return $this->parts[$name] ?? [];
    }

    /**
     * Whether a part is named.
     *
     * @param  string  $name  The part's name.
     */
    public function has(string $name): bool
    {
        return isset($this->parts[$name]);
    }

    /**
     * Whether it is built in alone: nothing a role is given answers it.
     */
    public function isBuiltInAlone(): bool
    {
        return $this->has(self::ONLY_FOR) || $this->has(self::ONLY_FOR_EACH);
    }

    /**
     * Whether it asks the mine key, `area.resource.mine.action`: built in alone, for a record that is the caller's.
     * Built in alone for good standing and nobody else, it asks the every-record key, since good standing alone
     * reaches every record, as the website directory's search does.
     */
    public function asksMineKey(): bool
    {
        return $this->isBuiltInAlone() && ($this->builtInFor() !== [BuiltInHolder::GoodStanding->value] || $this->has(self::ONLY_FOR_EACH));
    }

    /**
     * Whom the built-in key is built in for, any one of whom is answered: the holders of `alsoFor` or `onlyFor`,
     * each a relationship's value or a {@see BuiltInHolder}'s.
     *
     * @return list<string>
     */
    public function builtInFor(): array
    {
        return [...$this->part(self::ALSO_FOR), ...$this->part(self::ONLY_FOR)];
    }

    /**
     * The relationships whose caller, refused the permission, is answered not found, each a relationship's value.
     *
     * @return list<string>
     */
    public function notFoundTo(): array
    {
        return $this->part(self::NOT_FOUND_TO);
    }

    /**
     * Whether good standing gives the every-record key the route asks, beside the roles that are given it.
     */
    public function heldInGoodStanding(): bool
    {
        return $this->has(self::IN_GOOD_STANDING);
    }

    /**
     * The relationship to each path parameter's record of `alsoForEach` or `onlyForEach`, by the parameter.
     *
     * @return array<string, string>
     */
    public function builtInForEach(): array
    {
        $pairs = [];
        foreach ([...$this->part(self::ALSO_FOR_EACH), ...$this->part(self::ONLY_FOR_EACH)] as $pair) {
            [$parameter, $relationship] = array_pad(explode(':', $pair, 2), 2, '');
            $pairs[$parameter] = $relationship;
        }

        return $pairs;
    }

    /**
     * The declaration as the route's middleware list holds it.
     */
    public function middleware(): string
    {
        $parts = [$this->form];
        foreach ($this->parts as $name => $values) {
            $parts[] = $name.'='.implode('|', $values);
        }

        return CheckPermission::class.':'.implode(',', $parts);
    }
}

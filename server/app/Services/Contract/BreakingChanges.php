<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Enums\Catalogue\Reauthentication;
use App\Enums\Contract\BreakingType;
use App\Http\Middleware\CheckPermission;
use App\Support\Contract\BreakingChange;

/**
 * Finds the changes from the released contract that would break a client built on it (docs/design.md
 * API-2, D171), on both contracts read as a caller depends on them ({@see CallerView}).
 *
 * Breaking: an operation removed, or kept at its method and path under another id; a parameter, a body
 * field or an answer field removed; a type or format changed, a map's values among them; an input made
 * required; a field every answer carried made optional; a value removed from a list of allowed values,
 * or a key from one of the catalogues of `x-catalogues` (a refusal code, a permission, a scope, a task list
 * and the rest), which callers send and switch on; the permission, a scope, the reauthentication, the
 * credentials taken or a field's visibility made stricter, an operation that acted on the caller's
 * own records alone (`x-ownRecords`) no longer doing so, and one made to answer a person the caller may
 * not see as not found, or to ask more of that person (`x-namesPerson`); a holder the operation was built in
 * for taken away, or a relationship asked of a path parameter's record that was not (`x-builtIn`); a filter or an order of a list
 * made to ask a permission, or one that not every caller who could use it holds (`x-shownWith`); a status no longer answered, or a header of an answer no longer
 * sent; an input's default changed, gone or newly given, and an input list made to take each value once.
 *
 * Beyond the operations: a webhook the server sends removed, a header of it removed, or its body judged
 * as an answer is (a field removed, a type changed, a field made optional); a named schema removed, or
 * renamed, which is the old name removed, since a client generated from the file has a type of that
 * name; a catalogue entry asking more of a caller (a permission taken from a holder, a
 * relationship taken from a permission or from a visibility class, a permission made one that reads
 * personal data, no longer held in good standing or one whose holding may be limited
 * to another type of record, a visibility class seen with another permission, a scope that no
 * longer carries roles or can no longer give a reauthentication, a rate limit class counted by more, a
 * refusal code answered with another status, a relationship made to reach only a person under 18, a hook
 * moved to another area); and a sign-in page or a security scheme removed, or its address, a query name,
 * what it returns to or what it returns changed. A sign-in page's address and what it returns to are
 * compared only where each is an address or a parameter's name: its words are in `purpose` and `note`,
 * which a client does not depend on.
 *
 * An input may grow (another type, value or optional field) and an answer may grow (another field or
 * value) without breaking anyone, and so may a new operation, webhook, schema or catalogue key, and an
 * operation made public. A refusal code no longer named under a status asks less of a caller, and is not
 * a break.
 *
 * A read's includes (`x-includable`) break a client when one is removed, its type or the operation that
 * goes on from it changes, its permission changes, a scope is taken from it, its reauthentication is made stricter
 * or its size smaller; one added, a size grown, a scope added or what it costs changed does not. The
 * pattern of the query field `include` is not compared, since every include added changes it.
 *
 * The check also fails an operation whose protection is made weaker, which breaks no client
 * ({@see self::loosened()}).
 */
final readonly class BreakingChanges
{
    /**
     * @param  CallerView  $view  Reads both contracts the same way.
     */
    public function __construct(private CallerView $view) {}

    /**
     * Every breaking change.
     *
     * @param  array<string, mixed>  $released  The released contract.
     * @param  array<string, mixed>  $generated  The contract the code generates.
     * @return list<BreakingChange>
     */
    public function find(array $released, array $generated): array
    {
        $now = $this->view->operations($generated);
        $changes = [];
        foreach ($this->view->operations($released) as $key => $was) {
            $label = CallerView::label($key, $was);
            $is = $now[$key] ?? null;
            if ($is === null) {
                $changes[] = $this->change(BreakingType::Removed, $label, 'operation', $key, null);

                continue;
            }
            if ($is['operationId'] !== $was['operationId']) {
                $changes[] = $this->change(BreakingType::Renamed, $label, 'operationId', $was['operationId'], $is['operationId']);
            }
            $changes = [...$changes, ...$this->declarations($label, $was, $is), ...$this->security($label, $was, $is), ...$this->inputs($label, $was, $is), ...$this->answers($label, $was, $is)];
        }

        return [...$changes, ...$this->webhooks($released, $generated), ...$this->catalogues($released, $generated), ...$this->catalogueFacts($released, $generated),
            ...$this->schemaNames($released, $generated), ...$this->signInPages($released, $generated), ...$this->securitySchemes($released, $generated)];
    }

    /**
     * Every protection of an operation made weaker since the released contract: a permission no longer
     * asked, a reauthentication lower than it was, a scope that reaches an operation it did not, a
     * rate limit class changed or whether it counts marked answers, a holder the operation is built in for added or a
     * relationship to a path parameter's record no longer asked (`x-builtIn`), and a filter or an order of a list that asks less than it did. None breaks a client, and each fails the check all the same, so that a
     * protection is never loosened unseen. A loosening that is meant is accepted by releasing the contract
     * that makes it (`mh api release`). A permission changed to another is a stricter change, which
     * {@see self::find()} reports, and an operation removed or renamed is reported there too.
     *
     * @param  array<string, mixed>  $released  The released contract.
     * @param  array<string, mixed>  $generated  The contract the code generates.
     * @return list<BreakingChange>
     */
    public function loosened(array $released, array $generated): array
    {
        $now = $this->view->operations($generated);
        $changes = [];
        foreach ($this->view->operations($released) as $key => $was) {
            $is = $now[$key] ?? null;
            if ($is === null || $is['operationId'] !== $was['operationId']) {
                continue;
            }
            $label = CallerView::label($key, $was);
            $wasPublic = $was['x-permission'] === CheckPermission::PUBLIC;
            $public = $is['x-permission'] === CheckPermission::PUBLIC;
            if ($public && ! $wasPublic) {
                $changes[] = $this->change(BreakingType::Looser, $label, 'x-permission', $was['x-permission'], $is['x-permission']);
            }
            $scopes = is_array($was['x-scopes']) ? $was['x-scopes'] : [];
            $reaching = is_array($is['x-scopes']) ? $is['x-scopes'] : [];
            if (! $public && ! $wasPublic && array_diff($reaching, $scopes) !== []) {
                $changes[] = $this->change(BreakingType::Looser, $label, 'x-scopes', $scopes, $reaching);
            }
            $reauthentication = self::reauthenticationRank($is['x-reauthentication']);
            $wasReauthentication = self::reauthenticationRank($was['x-reauthentication']);
            if ($reauthentication !== null && $wasReauthentication !== null && $reauthentication < $wasReauthentication) {
                $changes[] = $this->change(BreakingType::Looser, $label, 'x-reauthentication', $was['x-reauthentication'], $is['x-reauthentication']);
            }
            if ($is['x-rateLimitClass'] !== $was['x-rateLimitClass']) {
                $changes[] = $this->change(BreakingType::Looser, $label, 'x-rateLimitClass', $was['x-rateLimitClass'], $is['x-rateLimitClass']);
            }
            if ($is['x-countsMarkedAnswers'] !== $was['x-countsMarkedAnswers']) {
                $changes[] = $this->change(BreakingType::Looser, $label, 'x-countsMarkedAnswers', $was['x-countsMarkedAnswers'], $is['x-countsMarkedAnswers']);
            }
            // A holder the operation is built in for more, or a record of a path parameter no longer asked of whom it is built in for each, answers whom it refused.
            [$wasFor, $wasForEach] = self::builtInOf($was);
            [$for, $forEach] = self::builtInOf($is);
            if (! $public && ! $wasPublic && (array_diff($for, $wasFor) !== [] || array_diff_assoc($wasForEach, $forEach) !== [])) {
                $changes[] = $this->change(BreakingType::Looser, $label, 'x-builtIn', $was['x-builtIn'], $is['x-builtIn']);
            }
            $changes = [...$changes, ...$this->filtersLoosened($label, $was, $is)];
        }

        return $changes;
    }

    /**
     * Where a filter or an order of a list asks less than it did: a permission no longer asked for it, or
     * another that now lets a caller use it beside the ones that did. A permission changed to another is
     * a stricter change, which {@see self::inputs()} reports.
     *
     * @param  string  $label  The operation.
     * @param  array<string, mixed>  $was  The released operation.
     * @param  array<string, mixed>  $is  The generated operation.
     * @return list<BreakingChange>
     */
    private function filtersLoosened(string $label, array $was, array $is): array
    {
        $changes = [];
        /** @var array<string, array{x-shownWith?: array<string, list<string>>}> $before */
        $before = $was['parameters'];
        /** @var array<string, array{x-shownWith?: array<string, list<string>>}> $after */
        $after = $is['parameters'];
        foreach ($before as $name => $parameter) {
            if (! isset($after[$name])) {
                continue;
            }
            $now = $after[$name]['x-shownWith'] ?? [];
            foreach ($parameter['x-shownWith'] ?? [] as $value => $permissions) {
                $asked = $now[$value] ?? null;
                if ($asked === null || (array_diff($permissions, $asked) === [] && array_diff($asked, $permissions) !== [])) {
                    $changes[] = $this->change(BreakingType::Looser, $label, self::shownWithPlace($name, $value), $permissions, $asked);
                }
            }
        }

        return $changes;
    }

    /**
     * Where a query field's `x-shownWith` is, for a message: the field's, or one value's of `sort`.
     *
     * @param  string  $parameter  The parameter, as `query:<name>`.
     * @param  string  $value  The value of `sort`, or the empty name for a filter.
     */
    private static function shownWithPlace(string $parameter, string $value): string
    {
        return 'parameters.'.$parameter.'.x-shownWith'.($value === '' ? '' : '.'.$value);
    }

    /**
     * The calls the server makes to outside addresses: a subscriber is a client of what it is sent, so a
     * webhook, a header of it or a field of its body taken away breaks it, and the body is judged as an
     * answer is.
     *
     * @param  array<string, mixed>  $released  The released contract.
     * @param  array<string, mixed>  $generated  The contract the code generates.
     * @return list<BreakingChange>
     */
    private function webhooks(array $released, array $generated): array
    {
        $now = $this->view->webhooks($generated);
        $changes = [];
        foreach ($this->view->webhooks($released) as $key => $was) {
            $label = CallerView::label($key, $was);
            $is = $now[$key] ?? null;
            if ($is === null) {
                $changes[] = $this->change(BreakingType::Removed, $label, 'webhook', $key, null);

                continue;
            }
            /** @var array<string, array{required: bool, schema: array<string, mixed>}> $before */
            $before = $was['parameters'];
            /** @var array<string, array{required: bool, schema: array<string, mixed>}> $after */
            $after = $is['parameters'];
            foreach ($before as $name => $parameter) {
                if (! isset($after[$name])) {
                    $changes[] = $this->change(BreakingType::Removed, $label, 'parameters.'.$name, $parameter, null);

                    continue;
                }
                if ($parameter['required'] && ! $after[$name]['required']) {
                    $changes[] = $this->change(BreakingType::MadeOptional, $label, 'parameters.'.$name, true, false);
                }
                $changes = [...$changes, ...$this->schema($label, 'parameters.'.$name, $parameter['schema'], $after[$name]['schema'], false)];
            }
            /** @var ?array{required: bool, content: list<string>, opaque: bool, schema: ?array<string, mixed>} $body */
            $body = $was['body'];
            /** @var ?array{required: bool, content: list<string>, opaque: bool, schema: ?array<string, mixed>} $newBody */
            $newBody = $is['body'];
            if ($body === null) {
                continue;
            }
            if ($newBody === null) {
                $changes[] = $this->change(BreakingType::Removed, $label, 'body', $body['content'], null);

                continue;
            }
            if ($body['content'] !== $newBody['content']) {
                $changes[] = $this->change(BreakingType::TypeChanged, $label, 'body.content', $body['content'], $newBody['content']);
            } elseif ($body['schema'] !== null && $newBody['schema'] !== null) {
                $changes = [...$changes, ...$this->schema($label, 'body', $body['schema'], $newBody['schema'], false)];
            }
        }

        return $changes;
    }

    /**
     * The facts of each catalogue entry both contracts have, each compared in the direction that asks
     * more of a caller.
     *
     * @param  array<string, mixed>  $released  The released contract.
     * @param  array<string, mixed>  $generated  The contract the code generates.
     * @return list<BreakingChange>
     */
    private function catalogueFacts(array $released, array $generated): array
    {
        $changes = [];
        foreach (['permissions', 'visibilityClasses', 'scopes', 'rateLimitClasses', 'refusalCodes', 'relationships', 'hooks'] as $name) {
            $before = self::entries($released, $name);
            $after = self::entries($generated, $name);
            foreach ($before as $key => $was) {
                $is = $after[$key] ?? null;
                if ($is === null) {
                    continue;
                }
                $where = "x-catalogues.{$name}.{$key}";
                $changes = [...$changes, ...match ($name) {
                    'permissions' => $this->permissionFacts($where, $was, $is),
                    'visibilityClasses' => [
                        ...$this->lost($where.'.seenBy.relationships', $was['seenBy']['relationships'] ?? [], $is['seenBy']['relationships'] ?? []),
                        ...$this->differs(BreakingType::Stricter, $where.'.seenBy.permission', $was['seenBy']['permission'] ?? null, $is['seenBy']['permission'] ?? null),
                    ],
                    'scopes' => [
                        ...$this->turnedOff($where.'.carriesRoles', $was['carriesRoles'] ?? false, $is['carriesRoles'] ?? false),
                        ...$this->turnedOff($where.'.canReauthenticate', $was['canReauthenticate'] ?? false, $is['canReauthenticate'] ?? false),
                    ],
                    'rateLimitClasses' => $this->lost($where.'.countedBy', $was['countedBy'] ?? [], $is['countedBy'] ?? [], true),
                    'relationships' => $this->turnedOn($where.'.onlyUnder18', $was['onlyUnder18'] ?? false, $is['onlyUnder18'] ?? false),
                    'hooks' => $this->differs(BreakingType::Stricter, $where.'.area', $was['area'] ?? null, $is['area'] ?? null),
                    default => $this->differs(BreakingType::TypeChanged, $where.'.status', $was['status'] ?? null, $is['status'] ?? null),
                }];
            }
        }

        return $changes;
    }

    /**
     * Where a permission asks more of whoever holds it: its area changed, made built in where a role gave it,
     * one it was built in for taken from it, made one that reads personal data, no longer
     * held by being in good standing, or a type of record a holding of it may be limited to added.
     *
     * @param  string  $where  The entry.
     * @param  array<mixed>  $was  The released entry.
     * @param  array<mixed>  $is  The generated entry.
     * @return list<BreakingChange>
     */
    private function permissionFacts(string $where, array $was, array $is): array
    {
        $changes = $this->differs(BreakingType::Stricter, $where.'.area', $was['area'] ?? null, $is['area'] ?? null);
        $holders = static fn (mixed $entry): array => is_array($entry) ? array_values(array_filter($entry, is_string(...))) : [];

        return [
            ...$changes,
            ...$this->turnedOn($where.'.builtIn', $was['builtIn'] ?? false, $is['builtIn'] ?? false),
            ...$this->lost($where.'.builtInFor', $holders($was['builtInFor'] ?? []), $holders($is['builtInFor'] ?? [])),
            ...$this->turnedOn($where.'.readsPersonalData', $was['readsPersonalData'] ?? false, $is['readsPersonalData'] ?? false),
            ...$this->turnedOff($where.'.heldInGoodStanding', $was['heldInGoodStanding'] ?? false, $is['heldInGoodStanding'] ?? false),
            ...$this->lost($where.'.mayBeLimitedTo', $was['mayBeLimitedTo'] ?? [], $is['mayBeLimitedTo'] ?? [], true),
        ];
    }

    /**
     * The named schemas the released contract has and the generated one lacks: a client generated from
     * the file has a type of each name, so a schema removed, or renamed, breaks it.
     *
     * @param  array<string, mixed>  $released  The released contract.
     * @param  array<string, mixed>  $generated  The contract the code generates.
     * @return list<BreakingChange>
     */
    private function schemaNames(array $released, array $generated): array
    {
        $kept = self::section($generated, 'schemas');
        $changes = [];
        foreach (array_keys(self::section($released, 'schemas')) as $name) {
            if (! array_key_exists($name, $kept)) {
                $changes[] = $this->change(BreakingType::Removed, 'components', 'components.schemas.'.$name, $name, null);
            }
        }

        return $changes;
    }

    /**
     * The sign-in pages a client sends a browser to: a page removed, or its address, a query name, what
     * it returns to or a value it returns changed.
     *
     * @param  array<string, mixed>  $released  The released contract.
     * @param  array<string, mixed>  $generated  The contract the code generates.
     * @return list<BreakingChange>
     */
    private function signInPages(array $released, array $generated): array
    {
        $before = is_array($released['x-signInPages'] ?? null) ? $released['x-signInPages'] : [];
        $after = is_array($generated['x-signInPages'] ?? null) ? $generated['x-signInPages'] : [];
        $changes = [];
        foreach ($before as $name => $page) {
            $where = 'x-signInPages.'.$name;
            $is = $after[$name] ?? null;
            if (! is_array($page)) {
                continue;
            }
            if (! is_array($is)) {
                $changes[] = $this->change(BreakingType::Removed, 'x-signInPages', $where, $name, null);

                continue;
            }
            $changes = [
                ...$changes,
                ...$this->differs(BreakingType::TypeChanged, $where.'.address', self::addressOrName($page['address'] ?? null), self::addressOrName($is['address'] ?? null), 'x-signInPages'),
                ...$this->differs(BreakingType::TypeChanged, $where.'.returnsTo', self::addressOrName($page['returnsTo'] ?? null), self::addressOrName($is['returnsTo'] ?? null), 'x-signInPages'),
                ...$this->keysLost('x-signInPages', $where.'.query', $page['query'] ?? [], $is['query'] ?? []),
                ...$this->keysLost('x-signInPages', $where.'.returns', $page['returns'] ?? [], $is['returns'] ?? []),
            ];
        }

        return $changes;
    }

    /**
     * A sign-in page's address or what it returns to, where it is an address (`/signIn/security`) or a
     * parameter's name (`returnAddress`); null for words, which a client does not depend on.
     *
     * @param  array<mixed>|scalar|null  $value  The page's `address` or `returnsTo`.
     */
    private static function addressOrName(mixed $value): ?string
    {
        return is_string($value) && preg_match('#^(/[^\s]*|[A-Za-z_][A-Za-z0-9_]*)$#', $value) === 1 ? $value : null;
    }

    /**
     * The security schemes: one removed, or how a credential is sent changed, or a scope taken from it.
     *
     * @param  array<string, mixed>  $released  The released contract.
     * @param  array<string, mixed>  $generated  The contract the code generates.
     * @return list<BreakingChange>
     */
    private function securitySchemes(array $released, array $generated): array
    {
        $after = self::section($generated, 'securitySchemes');
        $changes = [];
        foreach (self::section($released, 'securitySchemes') as $name => $scheme) {
            $where = 'components.securitySchemes.'.$name;
            $is = $after[$name] ?? null;
            if (! is_array($is)) {
                $changes[] = $this->change(BreakingType::Removed, 'components', $where, $name, null);

                continue;
            }
            foreach (['type', 'in', 'name', 'scheme', 'bearerFormat'] as $word) {
                $changes = [...$changes, ...$this->differs(BreakingType::TypeChanged, $where.'.'.$word, $scheme[$word] ?? null, $is[$word] ?? null, 'components')];
            }
            $flows = is_array($scheme['flows'] ?? null) ? $scheme['flows'] : [];
            $newFlows = is_array($is['flows'] ?? null) ? $is['flows'] : [];
            foreach ($flows as $flowName => $flow) {
                $place = $where.'.flows.'.$flowName;
                $newFlow = $newFlows[$flowName] ?? null;
                if (! is_array($flow)) {
                    continue;
                }
                if (! is_array($newFlow)) {
                    $changes[] = $this->change(BreakingType::Removed, 'components', $place, $flowName, null);

                    continue;
                }
                foreach (['authorizationUrl', 'tokenUrl', 'refreshUrl'] as $word) {
                    $changes = [...$changes, ...$this->differs(BreakingType::TypeChanged, $place.'.'.$word, $flow[$word] ?? null, $newFlow[$word] ?? null, 'components')];
                }
                $changes = [...$changes, ...$this->keysLost('components', $place.'.scopes', $flow['scopes'] ?? [], $newFlow['scopes'] ?? [])];
            }
        }

        return $changes;
    }

    /**
     * One catalogue's entries, by key; none for a catalogue that is a list or is missing.
     *
     * @param  array<string, mixed>  $contract  The contract.
     * @param  string  $name  The catalogue.
     * @return array<string, array<mixed>>
     */
    private static function entries(array $contract, string $name): array
    {
        $catalogue = is_array($contract['x-catalogues'] ?? null) ? ($contract['x-catalogues'][$name] ?? null) : null;
        if (! is_array($catalogue) || array_is_list($catalogue)) {
            return [];
        }
        $entries = [];
        foreach ($catalogue as $key => $entry) {
            $entries[(string) $key] = is_array($entry) ? $entry : [];
        }

        return $entries;
    }

    /**
     * One section of a contract's components, by name.
     *
     * @param  array<string, mixed>  $contract  The contract.
     * @param  string  $section  Such as `schemas`.
     * @return array<string, mixed>
     */
    private static function section(array $contract, string $section): array
    {
        $components = is_array($contract['components'] ?? null) ? $contract['components'] : [];
        $found = is_array($components[$section] ?? null) ? $components[$section] : [];
        $named = [];
        foreach ($found as $name => $value) {
            $named[(string) $name] = $value;
        }

        return $named;
    }

    /**
     * A change where a value is not what it was.
     *
     * @param  BreakingType  $type  What type of change it is.
     * @param  string  $where  Where.
     * @param  array<mixed>|scalar|null  $was  The released value.
     * @param  array<mixed>|scalar|null  $is  The generated value.
     * @param  string  $label  What the place belongs to.
     * @return list<BreakingChange>
     */
    private function differs(BreakingType $type, string $where, mixed $was, mixed $is, string $label = 'x-catalogues'): array
    {
        return $was === $is ? [] : [$this->change($type, $label, $where, $was, $is)];
    }

    /**
     * A change where a list that gives a caller something lost a value, or, where more values ask more
     * of a caller, gained one.
     *
     * @param  string  $where  Where.
     * @param  array<mixed>|scalar|null  $was  The released list.
     * @param  array<mixed>|scalar|null  $is  The generated list.
     * @param  bool  $gained  Whether a value added is what asks more.
     * @return list<BreakingChange>
     */
    private function lost(string $where, mixed $was, mixed $is, bool $gained = false): array
    {
        $before = is_array($was) ? array_values($was) : [];
        $after = is_array($is) ? array_values($is) : [];
        [$from, $to] = $gained ? [$after, $before] : [$before, $after];

        return array_diff(array_map(self::fact(...), $from), array_map(self::fact(...), $to)) === []
            ? [] : [$this->change(BreakingType::Stricter, 'x-catalogues', $where, $before, $after)];
    }

    /**
     * A change where an object lost a key.
     *
     * @param  string  $label  What the place belongs to.
     * @param  string  $where  Where.
     * @param  array<mixed>|scalar|null  $was  The released object.
     * @param  array<mixed>|scalar|null  $is  The generated object.
     * @return list<BreakingChange>
     */
    private function keysLost(string $label, string $where, mixed $was, mixed $is): array
    {
        $kept = is_array($is) ? array_map('strval', array_keys($is)) : [];
        $changes = [];
        foreach (is_array($was) ? array_map('strval', array_keys($was)) : [] as $key) {
            if (! in_array($key, $kept, true)) {
                $changes[] = $this->change(BreakingType::Removed, $label, $where.'.'.$key, $key, null);
            }
        }

        return $changes;
    }

    /**
     * A change where a flag that gave a caller something no longer does.
     *
     * @param  string  $where  Where.
     * @param  array<mixed>|scalar|null  $was  Whether it gave it in the released contract.
     * @param  array<mixed>|scalar|null  $is  Whether it gives it now.
     * @return list<BreakingChange>
     */
    private function turnedOff(string $where, mixed $was, mixed $is): array
    {
        return $was === true && $is !== true ? [$this->change(BreakingType::Stricter, 'x-catalogues', $where, true, false)] : [];
    }

    /**
     * A change where a flag that asks more of a caller is now set.
     *
     * @param  string  $where  Where.
     * @param  array<mixed>|scalar|null  $was  Whether it was set in the released contract.
     * @param  array<mixed>|scalar|null  $is  Whether it is set now.
     * @return list<BreakingChange>
     */
    private function turnedOn(string $where, mixed $was, mixed $is): array
    {
        return $was !== true && $is === true ? [$this->change(BreakingType::Stricter, 'x-catalogues', $where, false, true)] : [];
    }

    /**
     * A fact as text, to compare lists of them.
     *
     * @param  array<mixed>|scalar|null  $value  The fact.
     */
    private static function fact(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : (string) json_encode($value);
    }

    /**
     * The catalogue keys the released contract has and the generated one lacks.
     *
     * @param  array<string, mixed>  $released  The released contract.
     * @param  array<string, mixed>  $generated  The contract the code generates.
     * @return list<BreakingChange>
     */
    private function catalogues(array $released, array $generated): array
    {
        $changes = [];
        $before = is_array($released['x-catalogues'] ?? null) ? $released['x-catalogues'] : [];
        $after = is_array($generated['x-catalogues'] ?? null) ? $generated['x-catalogues'] : [];
        foreach ($before as $name => $catalogue) {
            $kept = self::catalogueKeys($after[$name] ?? null);
            foreach (self::catalogueKeys($catalogue) as $key) {
                if (! in_array($key, $kept, true)) {
                    $changes[] = $this->change(BreakingType::EnumValueRemoved, 'x-catalogues', "x-catalogues.{$name}.{$key}", $key, null);
                }
            }
        }

        return $changes;
    }

    /**
     * The keys of one catalogue: a list's values, or an object's keys.
     *
     * @param  array<mixed>|scalar|null  $catalogue  The catalogue.
     * @return list<string>
     */
    private static function catalogueKeys(mixed $catalogue): array
    {
        if (! is_array($catalogue)) {
            return [];
        }

        return array_map(static fn (mixed $key): string => is_scalar($key) ? (string) $key : '', array_is_list($catalogue) ? $catalogue : array_keys($catalogue));
    }

    /**
     * The credentials an operation takes: an alternative taken away breaks the callers who use it, unless
     * the operation now takes no credential at all.
     *
     * @param  string  $label  The operation.
     * @param  array<string, mixed>  $was  The released operation.
     * @param  array<string, mixed>  $is  The generated operation.
     * @return list<BreakingChange>
     */
    private function security(string $label, array $was, array $is): array
    {
        $before = is_array($was['security'] ?? null) ? $was['security'] : null;
        $after = is_array($is['security'] ?? null) ? $is['security'] : [];
        if ($before === null || in_array('', $after, true) || array_diff($before, $after) === []) {
            return [];
        }

        return [$this->change(BreakingType::Stricter, $label, 'security', $before, $after)];
    }

    /**
     * What the four declarations ask of a caller.
     *
     * @param  string  $label  The operation.
     * @param  array<string, mixed>  $was  The released operation.
     * @param  array<string, mixed>  $is  The generated operation.
     * @return list<BreakingChange>
     */
    private function declarations(string $label, array $was, array $is): array
    {
        $changes = [];
        $public = $is['x-permission'] === CheckPermission::PUBLIC;
        if ($is['x-permission'] !== $was['x-permission'] && ! $public) {
            $changes[] = $this->change(BreakingType::Stricter, $label, 'x-permission', $was['x-permission'], $is['x-permission']);
        }
        $scopes = is_array($was['x-scopes']) ? $was['x-scopes'] : [];
        $kept = is_array($is['x-scopes']) ? $is['x-scopes'] : [];
        // A public operation takes no scope, and asks less of every caller than one that lists some.
        if ($was['x-permission'] !== CheckPermission::PUBLIC && ! $public && array_diff($scopes, $kept) !== []) {
            $changes[] = $this->change(BreakingType::Stricter, $label, 'x-scopes', $scopes, $kept);
        }
        // An operation for own records alone answers a caller who holds its permission by a relationship; without the mark it refuses one.
        if ($was['x-ownRecords'] === true && $is['x-ownRecords'] !== true && ! $public) {
            $changes[] = $this->change(BreakingType::Stricter, $label, 'x-ownRecords', true, false);
        }
        // An operation about the person its path names answers a caller who may not see what it lists of them as not found.
        $named = is_array($was['x-namesPerson']) ? $was['x-namesPerson'] : [];
        $naming = is_array($is['x-namesPerson']) ? $is['x-namesPerson'] : [];
        if (array_diff($naming, $named) !== [] && ! $public) {
            $changes[] = $this->change(BreakingType::Stricter, $label, 'x-namesPerson', $named, $naming);
        }
        // A holder the operation is no longer built in for, or a relationship asked of a path parameter's record that was not, refuses whom it answered.
        [$wasFor, $wasForEach] = self::builtInOf($was);
        [$for, $forEach] = self::builtInOf($is);
        if (! $public && (array_diff($wasFor, $for) !== [] || array_diff_assoc($forEach, $wasForEach) !== [])) {
            $changes[] = $this->change(BreakingType::Stricter, $label, 'x-builtIn', $was['x-builtIn'], $is['x-builtIn']);
        }
        $reauthentication = self::reauthenticationRank($is['x-reauthentication']);
        $wasReauthentication = self::reauthenticationRank($was['x-reauthentication']);
        if ($reauthentication === null || $wasReauthentication === null || $reauthentication > $wasReauthentication) {
            $changes[] = $this->change($reauthentication === null || $wasReauthentication === null ? BreakingType::TypeChanged : BreakingType::Stricter, $label, 'x-reauthentication', $was['x-reauthentication'], $is['x-reauthentication']);
        }

        return [...$changes, ...$this->includes($label, is_array($was['x-includable'] ?? null) ? $was['x-includable'] : [], is_array($is['x-includable'] ?? null) ? $is['x-includable'] : [])];
    }

    /**
     * What a read's includes ask of a caller (R578): an include removed, its type or the operation that
     * goes on from it changed, its permission changed, a scope taken away, its reauthentication made stricter, or
     * its size made smaller breaks a client. One added, a size grown, a scope added or what it costs
     * changed does not.
     *
     * @param  string  $label  The operation.
     * @param  array<mixed>  $was  The released includes, by name, as {@see CallerView} reads them.
     * @param  array<mixed>  $is  The generated includes, by name.
     * @return list<BreakingChange>
     */
    private function includes(string $label, array $was, array $is): array
    {
        $changes = [];
        foreach ($was as $name => $before) {
            $where = 'x-includable.'.$name;
            $after = $is[$name] ?? null;
            if (! is_array($before)) {
                continue;
            }
            if (! is_array($after)) {
                $changes[] = $this->change(BreakingType::Removed, $label, $where, (string) $name, null);

                continue;
            }
            foreach (['type', 'continuedBy'] as $fact) {
                if (($before[$fact] ?? null) !== ($after[$fact] ?? null)) {
                    $changes[] = $this->change(BreakingType::TypeChanged, $label, $where.'.'.$fact, self::scalar($before[$fact] ?? null), self::scalar($after[$fact] ?? null));
                }
            }
            if (($before['permission'] ?? null) !== ($after['permission'] ?? null)) {
                $changes[] = $this->change(BreakingType::Stricter, $label, $where.'.permission', self::scalar($before['permission'] ?? null), self::scalar($after['permission'] ?? null));
            }
            $scopes = is_array($before['scopes'] ?? null) ? $before['scopes'] : [];
            $kept = is_array($after['scopes'] ?? null) ? $after['scopes'] : [];
            if (array_diff($scopes, $kept) !== []) {
                $changes[] = $this->change(BreakingType::Stricter, $label, $where.'.scopes', $scopes, $kept);
            }
            $reauthentication = self::reauthenticationRank($after['reauthentication'] ?? null);
            $wasReauthentication = self::reauthenticationRank($before['reauthentication'] ?? null);
            if ($reauthentication === null || $wasReauthentication === null || $reauthentication > $wasReauthentication) {
                $changes[] = $this->change($reauthentication === null || $wasReauthentication === null ? BreakingType::TypeChanged : BreakingType::Stricter, $label, $where.'.reauthentication', self::scalar($before['reauthentication'] ?? null), self::scalar($after['reauthentication'] ?? null));
            }
            $size = $before['size'] ?? null;
            $newSize = $after['size'] ?? null;
            if (is_int($size) && is_int($newSize) && $newSize < $size) {
                $changes[] = $this->change(BreakingType::Stricter, $label, $where.'.size', $size, $newSize);
            }
        }

        return $changes;
    }

    /**
     * Whom an operation is built in for, as {@see CallerView} reads `x-builtIn`: the holders of `for`, and the
     * relationship of `forEach` to each path parameter's record.
     *
     * @param  array<string, mixed>  $operation  The operation, as {@see CallerView} reads it.
     * @return array{0: list<string>, 1: array<string, string>}
     */
    private static function builtInOf(array $operation): array
    {
        $builtIn = is_array($operation['x-builtIn'] ?? null) ? $operation['x-builtIn'] : [];
        $for = array_values(array_filter(is_array($builtIn['for'] ?? null) ? $builtIn['for'] : [], 'is_string'));
        $forEach = [];
        foreach (is_array($builtIn['forEach'] ?? null) ? $builtIn['forEach'] : [] as $parameter => $relationship) {
            if (is_string($relationship)) {
                $forEach[(string) $parameter] = $relationship;
            }
        }

        return [$for, $forEach];
    }

    /**
     * A fact of an include as a change shows it: its text, or nothing where it is not one.
     *
     * @param  array<mixed>|scalar|null  $value  The fact as written.
     */
    private static function scalar(mixed $value): string|int|null
    {
        return is_string($value) || is_int($value) ? $value : null;
    }

    /**
     * How much a reauthentication asks of a caller; null for a value outside the catalogue, which is judged a
     * break rather than ranked by accident.
     *
     * @param  array<mixed>|scalar|null  $value  The operation's `x-reauthentication`.
     */
    private static function reauthenticationRank(mixed $value): ?int
    {
        return match (is_string($value) ? Reauthentication::tryFrom($value) : null) {
            Reauthentication::None => 0,
            Reauthentication::RecentForOthers => 1,
            Reauthentication::Recent => 2,
            Reauthentication::Each => 3,
            null => null,
        };
    }

    /**
     * What the caller sends: the parameters and the body.
     *
     * @param  string  $label  The operation.
     * @param  array<string, mixed>  $was  The released operation.
     * @param  array<string, mixed>  $is  The generated operation.
     * @return list<BreakingChange>
     */
    private function inputs(string $label, array $was, array $is): array
    {
        $changes = [];
        /** @var array<string, array{required: bool, schema: array<string, mixed>, x-shownWith?: array<string, list<string>>}> $before */
        $before = $was['parameters'];
        /** @var array<string, array{required: bool, schema: array<string, mixed>, x-shownWith?: array<string, list<string>>}> $after */
        $after = $is['parameters'];
        foreach ($before as $name => $parameter) {
            $where = 'parameters.'.$name;
            if ($name === 'query:include' && isset($after[$name])) {
                // The pattern of `include` names every include, so one added changes it.
                unset($parameter['schema']['pattern'], $after[$name]['schema']['pattern']);
            }
            if (! isset($after[$name])) {
                $changes[] = $this->change(BreakingType::Removed, $label, $where, $parameter, null);

                continue;
            }
            if ($after[$name]['required'] && ! $parameter['required']) {
                $changes[] = $this->change(BreakingType::MadeRequired, $label, $where, false, true);
            }
            $changes = [...$changes, ...$this->schema($label, $where, $parameter['schema'], $after[$name]['schema'], true)];
            // A filter or an order now asks a permission, or asks one that not every caller who could use it holds.
            foreach ($after[$name]['x-shownWith'] ?? [] as $value => $permissions) {
                $asked = $parameter['x-shownWith'][$value] ?? null;
                if ($asked === null || array_diff($asked, $permissions) !== []) {
                    $changes[] = $this->change(BreakingType::Stricter, $label, self::shownWithPlace($name, $value), $asked, $permissions);
                }
            }
        }
        foreach ($after as $name => $parameter) {
            if (! isset($before[$name]) && $parameter['required']) {
                $changes[] = $this->change(BreakingType::MadeRequired, $label, 'parameters.'.$name, null, true);
            }
        }
        /** @var ?array{required: bool, content: list<string>, opaque: bool, schema: ?array<string, mixed>} $body */
        $body = $was['body'];
        /** @var ?array{required: bool, content: list<string>, opaque: bool, schema: ?array<string, mixed>} $newBody */
        $newBody = $is['body'];
        if ($body !== null && $newBody === null) {
            $changes[] = $this->change(BreakingType::Removed, $label, 'body', $body['content'], null);
        } elseif ($newBody !== null && $newBody['required'] && ($body === null || ! $body['required'])) {
            $changes[] = $this->change(BreakingType::MadeRequired, $label, 'body', $body['required'] ?? null, true);
        }
        if ($body !== null && $newBody !== null) {
            if (array_diff($body['content'], $newBody['content']) !== []) {
                $changes[] = $this->change(BreakingType::TypeChanged, $label, 'body.content', $body['content'], $newBody['content']);
            }
            if ($body['schema'] !== null && $newBody['schema'] !== null) {
                $changes = [...$changes, ...$this->schema($label, 'body', $body['schema'], $newBody['schema'], true)];
            }
        }

        return $changes;
    }

    /**
     * What the caller is answered: each status, and each success's body.
     *
     * @param  string  $label  The operation.
     * @param  array<string, mixed>  $was  The released operation.
     * @param  array<string, mixed>  $is  The generated operation.
     * @return list<BreakingChange>
     */
    private function answers(string $label, array $was, array $is): array
    {
        $changes = [];
        /** @var array<string, array{content: list<string>, headers?: list<string>, schema: ?array<string, mixed>}> $before */
        $before = $was['responses'];
        /** @var array<string, array{content: list<string>, headers?: list<string>, schema: ?array<string, mixed>}> $after */
        $after = $is['responses'];
        foreach ($before as $status => $response) {
            $where = 'responses.'.$status;
            $answer = $after[$status] ?? null;
            if ($answer === null) {
                $changes[] = $this->change(BreakingType::StatusRemoved, $label, $where, $status, null);

                continue;
            }
            /** @var list<string> $headers */
            $headers = $response['headers'] ?? [];
            /** @var list<string> $newHeaders */
            $newHeaders = $answer['headers'] ?? [];
            foreach (array_diff($headers, $newHeaders) as $header) {
                $changes[] = $this->change(BreakingType::Removed, $label, $where.'.headers.'.$header, $header, null);
            }
            if ((int) $status >= 400) {
                continue;
            }
            if ($response['content'] !== $answer['content']) {
                $changes[] = $this->change(BreakingType::TypeChanged, $label, $where.'.content', $response['content'], $answer['content']);
            } elseif ($response['schema'] !== null && $answer['schema'] !== null) {
                $changes = [...$changes, ...$this->schema($label, $where, $response['schema'], $answer['schema'], false)];
            }
        }

        return $changes;
    }

    /**
     * Where a schema breaks a client: an input may only accept more, an answer may only say more.
     *
     * @param  string  $label  The operation.
     * @param  string  $where  Where the schema is.
     * @param  array<string, mixed>  $was  The released schema.
     * @param  array<string, mixed>  $is  The generated schema.
     * @param  bool  $input  Whether the caller sends it.
     * @return list<BreakingChange>
     */
    private function schema(string $label, string $where, array $was, array $is, bool $input): array
    {
        $changes = [];
        /** @var list<string> $before */
        $before = $was['type'] ?? ['any'];
        /** @var list<string> $after */
        $after = $is['type'] ?? ['any'];
        $lost = $input ? array_diff($before, $after) : array_diff($after, $before);
        if (($lost !== [] && ! in_array('any', $input ? $after : $before, true)) || ($was['format'] ?? null) !== ($is['format'] ?? null)
            || isset($was['oneOf']) !== isset($is['oneOf']) || ($was['ref'] ?? null) !== ($is['ref'] ?? null)) {
            return [$this->change(BreakingType::TypeChanged, $label, $where, $was, $is)];
        }
        if (isset($was['enum']) || isset($is['enum'])) {
            /** @var list<int|string> $values */
            $values = $was['enum'] ?? [];
            /** @var list<int|string> $newValues */
            $newValues = $is['enum'] ?? [];
            // An input that now lists its values accepts less; an answer that stops listing them may carry any.
            $narrowed = $input ? isset($is['enum']) && ! isset($was['enum']) : isset($was['enum']) && ! isset($is['enum']);
            if ($narrowed || (isset($was['enum'], $is['enum']) && array_diff($values, $newValues) !== [])) {
                $changes[] = $this->change(BreakingType::EnumValueRemoved, $label, $where.'.enum', $was['enum'] ?? null, $is['enum'] ?? null);
            }
        }
        if ($input) {
            $changes = [...$changes, ...$this->bounds($label, $where, $was, $is)];
        } elseif (($was['x-visibility'] ?? null) !== ($is['x-visibility'] ?? null)) {
            $changes[] = $this->change(BreakingType::Stricter, $label, $where.'.x-visibility', $was['x-visibility'] ?? null, $is['x-visibility'] ?? null);
        }
        if (! $input && str_contains($where, '[]') && ($was['x-readAlone'] ?? false) !== true && ($is['x-readAlone'] ?? false) === true) {
            // A field a row of a list carried, and now leaves out.
            $changes[] = $this->change(BreakingType::Stricter, $label, $where.'.x-readAlone', null, true);
        }
        if (is_array($was['items'] ?? null) && is_array($is['items'] ?? null)) {
            /** @var array<string, mixed> $items */
            $items = $was['items'];
            /** @var array<string, mixed> $newItems */
            $newItems = $is['items'];
            $changes = [...$changes, ...$this->schema($label, $where.'[]', $items, $newItems, $input)];
        }
        if (is_array($was['properties'] ?? null) && is_array($is['properties'] ?? null)) {
            $changes = [...$changes, ...$this->fields($label, $where, $was, $is, $input)];
        }

        return [...$changes, ...$this->mapValues($label, $where, $was, $is, $input)];
    }

    /**
     * Where a map's values break a client: their schema changed, or an answer's map now open to any
     * value, or an input's map no longer taking any.
     *
     * @param  string  $label  The operation.
     * @param  string  $where  Where the map is.
     * @param  array<string, mixed>  $was  The released schema.
     * @param  array<string, mixed>  $is  The generated schema.
     * @param  bool  $input  Whether the caller sends it.
     * @return list<BreakingChange>
     */
    private function mapValues(string $label, string $where, array $was, array $is, bool $input): array
    {
        if (! array_key_exists('additionalProperties', $was) || ! array_key_exists('additionalProperties', $is)) {
            return [];
        }
        $before = $was['additionalProperties'];
        $after = $is['additionalProperties'];
        if (is_array($before) && is_array($after)) {
            /** @var array<string, mixed> $before */
            /** @var array<string, mixed> $after */
            return $this->schema($label, $where.'{}', $before, $after, $input);
        }
        $opened = ! $input && is_array($before) && $after === true;
        $typed = $input && $before === true && is_array($after);
        if ($opened || $typed) {
            return [$this->change(BreakingType::TypeChanged, $label, $where.'{}', $before, $after)];
        }

        return [];
    }

    /**
     * Where an object's fields break a client.
     *
     * @param  string  $label  The operation.
     * @param  string  $where  Where the object is.
     * @param  array<string, mixed>  $was  The released object.
     * @param  array<string, mixed>  $is  The generated object.
     * @param  bool  $input  Whether the caller sends it.
     * @return list<BreakingChange>
     */
    private function fields(string $label, string $where, array $was, array $is, bool $input): array
    {
        $changes = [];
        /** @var array<string, array<string, mixed>> $before */
        $before = $was['properties'];
        /** @var array<string, array<string, mixed>> $after */
        $after = $is['properties'];
        /** @var list<string> $required */
        $required = $was['required'] ?? [];
        /** @var list<string> $newRequired */
        $newRequired = $is['required'] ?? [];
        foreach ($before as $name => $field) {
            $place = self::field($where, $name);
            if (! isset($after[$name])) {
                $changes[] = $this->change(BreakingType::Removed, $label, $place, $field, null);

                continue;
            }
            $changes = [...$changes, ...$this->schema($label, $place, $field, $after[$name], $input)];
        }
        foreach ($newRequired as $name) {
            if ($input && ! in_array($name, $required, true)) {
                $changes[] = $this->change(BreakingType::MadeRequired, $label, self::field($where, $name), false, true);
            }
        }
        foreach ($required as $name) {
            if (! $input && isset($after[$name]) && ! in_array($name, $newRequired, true) && isset($is['required'])) {
                $changes[] = $this->change(BreakingType::MadeOptional, $label, self::field($where, $name), true, false);
            }
        }
        if ($input && ($was['additionalProperties'] ?? true) !== false && ($is['additionalProperties'] ?? true) === false) {
            $changes[] = $this->change(BreakingType::Stricter, $label, $where.'.additionalProperties', $was['additionalProperties'] ?? true, false);
        }

        return $changes;
    }

    /**
     * The place of a field of an object.
     *
     * @param  string  $where  Where the object is.
     * @param  string  $name  The field's name.
     */
    private static function field(string $where, string $name): string
    {
        return $where === '' ? $name : $where.'.'.$name;
    }

    /**
     * Where an input's bounds accept less than they did, or its default is not what it was.
     *
     * @param  string  $label  The operation.
     * @param  string  $where  Where the input is.
     * @param  array<string, mixed>  $was  The released schema.
     * @param  array<string, mixed>  $is  The generated schema.
     * @return list<BreakingChange>
     */
    private function bounds(string $label, string $where, array $was, array $is): array
    {
        $changes = [];
        foreach (['minLength' => 1, 'minimum' => 1, 'minItems' => 1, 'minProperties' => 1, 'maxLength' => -1, 'maximum' => -1, 'maxItems' => -1, 'maxProperties' => -1] as $word => $direction) {
            $before = $was[$word] ?? null;
            $after = $is[$word] ?? null;
            if ($after !== null && ($before === null || ($after <=> $before) === $direction)) {
                $changes[] = $this->change(BreakingType::Stricter, $label, $where.'.'.$word, $before, $after);
            }
        }
        if (isset($is['pattern']) && ($was['pattern'] ?? null) !== $is['pattern']) {
            $changes[] = $this->change(BreakingType::Stricter, $label, $where.'.pattern', $was['pattern'] ?? null, $is['pattern']);
        }
        if (($is['uniqueItems'] ?? false) === true && ($was['uniqueItems'] ?? false) !== true) {
            $changes[] = $this->change(BreakingType::Stricter, $label, $where.'.uniqueItems', $was['uniqueItems'] ?? null, true);
        }
        // A default is what the server does for a caller who leaves the input out.
        if (array_key_exists('default', $was) !== array_key_exists('default', $is) || ($was['default'] ?? null) !== ($is['default'] ?? null)) {
            /** @var array<mixed>|scalar|null $default */
            $default = $was['default'] ?? null;
            /** @var array<mixed>|scalar|null $newDefault */
            $newDefault = $is['default'] ?? null;
            $changes[] = $this->change(BreakingType::DefaultChanged, $label, $where.'.default', $default, $newDefault);
        }

        return $changes;
    }

    /**
     * One breaking change.
     *
     * @param  BreakingType  $type  What type.
     * @param  string  $label  The operation.
     * @param  string  $where  Where.
     * @param  array<mixed>|scalar|null  $released  What the released contract says.
     * @param  array<mixed>|scalar|null  $generated  What the code now declares; null for nothing.
     */
    private function change(BreakingType $type, string $label, string $where, mixed $released, mixed $generated): BreakingChange
    {
        return new BreakingChange($type, $label, $where, self::show($released), self::show($generated));
    }

    /**
     * A value as a change shows it: as JSON, or `(none)` where there is nothing.
     *
     * @param  array<mixed>|scalar|null  $value  The value; null for nothing.
     */
    private static function show(mixed $value): string
    {
        return $value === null ? '(none)' : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}

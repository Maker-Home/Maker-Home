<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Enums\Catalogue\FreshProof;
use App\Enums\Contract\BreakingKind;
use App\Http\Middleware\CheckPermission;
use App\Support\Contract\BreakingChange;

/**
 * Finds the changes from the released contract that would break a client built on it (docs/design.md
 * API-2, D171), on both contracts read as a caller depends on them ({@see CallerView}).
 *
 * Breaking: an operation removed, or kept at its method and path under another id; a parameter, a body
 * field or an answer field removed; a type or format changed, a map's values among them; an input made
 * required; a field every answer carried made optional; a value removed from a list of allowed values,
 * or a key from one of the catalogues of `x-catalogues` (a refusal code, a permission, a scope, a queue
 * and the rest), which callers send and switch on; the permission, a scope, the fresh proof, the
 * credentials taken or a field's visibility made stricter; a status no longer answered. An input may grow
 * (another type, value or optional field) and an answer may grow (another field or value) without
 * breaking anyone, and so may a new operation, a new catalogue key, and an operation made public. A
 * refusal code no longer named under a status asks less of a caller, and is not a break.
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
                $changes[] = $this->change(BreakingKind::Removed, $label, 'operation', $key, null);

                continue;
            }
            if ($is['operationId'] !== $was['operationId']) {
                $changes[] = $this->change(BreakingKind::Renamed, $label, 'operationId', $was['operationId'], $is['operationId']);
            }
            $changes = [...$changes, ...$this->declarations($label, $was, $is), ...$this->security($label, $was, $is), ...$this->inputs($label, $was, $is), ...$this->answers($label, $was, $is)];
        }

        return [...$changes, ...$this->catalogues($released, $generated)];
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
                    $changes[] = $this->change(BreakingKind::EnumValueRemoved, 'x-catalogues', "x-catalogues.{$name}.{$key}", $key, null);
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

        return [$this->change(BreakingKind::Stricter, $label, 'security', $before, $after)];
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
            $changes[] = $this->change(BreakingKind::Stricter, $label, 'x-permission', $was['x-permission'], $is['x-permission']);
        }
        $scopes = is_array($was['x-scopes']) ? $was['x-scopes'] : [];
        $kept = is_array($is['x-scopes']) ? $is['x-scopes'] : [];
        // A public operation takes no scope, and asks less of every caller than one that lists some.
        if ($was['x-permission'] !== CheckPermission::PUBLIC && ! $public && array_diff($scopes, $kept) !== []) {
            $changes[] = $this->change(BreakingKind::Stricter, $label, 'x-scopes', $scopes, $kept);
        }
        $proof = self::proofRank($is['x-freshProof']);
        $wasProof = self::proofRank($was['x-freshProof']);
        if ($proof === null || $wasProof === null || $proof > $wasProof) {
            $changes[] = $this->change($proof === null || $wasProof === null ? BreakingKind::TypeChanged : BreakingKind::Stricter, $label, 'x-freshProof', $was['x-freshProof'], $is['x-freshProof']);
        }

        return $changes;
    }

    /**
     * How much a fresh proof asks of a caller; null for a value outside the catalogue, which is judged a
     * break rather than ranked by accident.
     *
     * @param  array<mixed>|scalar|null  $value  The operation's `x-freshProof`.
     */
    private static function proofRank(mixed $value): ?int
    {
        return match (is_string($value) ? FreshProof::tryFrom($value) : null) {
            FreshProof::None => 0,
            FreshProof::Recent => 1,
            FreshProof::Each => 2,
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
        /** @var array<string, array{required: bool, schema: array<string, mixed>}> $before */
        $before = $was['parameters'];
        /** @var array<string, array{required: bool, schema: array<string, mixed>}> $after */
        $after = $is['parameters'];
        foreach ($before as $name => $parameter) {
            $where = 'parameters.'.$name;
            if (! isset($after[$name])) {
                $changes[] = $this->change(BreakingKind::Removed, $label, $where, $parameter, null);

                continue;
            }
            if ($after[$name]['required'] && ! $parameter['required']) {
                $changes[] = $this->change(BreakingKind::MadeRequired, $label, $where, false, true);
            }
            $changes = [...$changes, ...$this->schema($label, $where, $parameter['schema'], $after[$name]['schema'], true)];
        }
        foreach ($after as $name => $parameter) {
            if (! isset($before[$name]) && $parameter['required']) {
                $changes[] = $this->change(BreakingKind::MadeRequired, $label, 'parameters.'.$name, null, true);
            }
        }
        /** @var ?array{required: bool, content: list<string>, opaque: bool, schema: ?array<string, mixed>} $body */
        $body = $was['body'];
        /** @var ?array{required: bool, content: list<string>, opaque: bool, schema: ?array<string, mixed>} $newBody */
        $newBody = $is['body'];
        if ($body !== null && $newBody === null) {
            $changes[] = $this->change(BreakingKind::Removed, $label, 'body', $body['content'], null);
        } elseif ($newBody !== null && $newBody['required'] && ($body === null || ! $body['required'])) {
            $changes[] = $this->change(BreakingKind::MadeRequired, $label, 'body', $body['required'] ?? null, true);
        }
        if ($body !== null && $newBody !== null) {
            if (array_diff($body['content'], $newBody['content']) !== []) {
                $changes[] = $this->change(BreakingKind::TypeChanged, $label, 'body.content', $body['content'], $newBody['content']);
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
        /** @var array<string, array{content: list<string>, schema: ?array<string, mixed>}> $before */
        $before = $was['responses'];
        /** @var array<string, array{content: list<string>, schema: ?array<string, mixed>}> $after */
        $after = $is['responses'];
        foreach ($before as $status => $response) {
            $where = 'responses.'.$status;
            $answer = $after[$status] ?? null;
            if ($answer === null) {
                $changes[] = $this->change(BreakingKind::StatusRemoved, $label, $where, $status, null);

                continue;
            }
            if ((int) $status >= 400) {
                continue;
            }
            if ($response['content'] !== $answer['content']) {
                $changes[] = $this->change(BreakingKind::TypeChanged, $label, $where.'.content', $response['content'], $answer['content']);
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
            return [$this->change(BreakingKind::TypeChanged, $label, $where, $was, $is)];
        }
        if (isset($was['enum']) || isset($is['enum'])) {
            /** @var list<int|string> $values */
            $values = $was['enum'] ?? [];
            /** @var list<int|string> $newValues */
            $newValues = $is['enum'] ?? [];
            // An input that now lists its values accepts less; an answer that stops listing them may carry any.
            $narrowed = $input ? isset($is['enum']) && ! isset($was['enum']) : isset($was['enum']) && ! isset($is['enum']);
            if ($narrowed || (isset($was['enum'], $is['enum']) && array_diff($values, $newValues) !== [])) {
                $changes[] = $this->change(BreakingKind::EnumValueRemoved, $label, $where.'.enum', $was['enum'] ?? null, $is['enum'] ?? null);
            }
        }
        if ($input) {
            $changes = [...$changes, ...$this->bounds($label, $where, $was, $is)];
        } elseif (($was['x-visibility'] ?? null) !== ($is['x-visibility'] ?? null)) {
            $changes[] = $this->change(BreakingKind::Stricter, $label, $where.'.x-visibility', $was['x-visibility'] ?? null, $is['x-visibility'] ?? null);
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
            return [$this->change(BreakingKind::TypeChanged, $label, $where.'{}', $before, $after)];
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
                $changes[] = $this->change(BreakingKind::Removed, $label, $place, $field, null);

                continue;
            }
            $changes = [...$changes, ...$this->schema($label, $place, $field, $after[$name], $input)];
        }
        foreach ($newRequired as $name) {
            if ($input && ! in_array($name, $required, true)) {
                $changes[] = $this->change(BreakingKind::MadeRequired, $label, self::field($where, $name), false, true);
            }
        }
        foreach ($required as $name) {
            if (! $input && isset($after[$name]) && ! in_array($name, $newRequired, true) && isset($is['required'])) {
                $changes[] = $this->change(BreakingKind::MadeOptional, $label, self::field($where, $name), true, false);
            }
        }
        if ($input && ($was['additionalProperties'] ?? true) !== false && ($is['additionalProperties'] ?? true) === false) {
            $changes[] = $this->change(BreakingKind::Stricter, $label, $where.'.additionalProperties', $was['additionalProperties'] ?? true, false);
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
     * Where an input's bounds accept less than they did.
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
                $changes[] = $this->change(BreakingKind::Stricter, $label, $where.'.'.$word, $before, $after);
            }
        }
        if (isset($is['pattern']) && ($was['pattern'] ?? null) !== $is['pattern']) {
            $changes[] = $this->change(BreakingKind::Stricter, $label, $where.'.pattern', $was['pattern'] ?? null, $is['pattern']);
        }

        return $changes;
    }

    /**
     * One breaking change.
     *
     * @param  BreakingKind  $kind  What kind.
     * @param  string  $label  The operation.
     * @param  string  $where  Where.
     * @param  array<mixed>|scalar|null  $released  What the released contract says.
     * @param  array<mixed>|scalar|null  $generated  What the code now declares; null for nothing.
     */
    private function change(BreakingKind $kind, string $label, string $where, mixed $released, mixed $generated): BreakingChange
    {
        return new BreakingChange($kind, $label, $where, self::show($released), self::show($generated));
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

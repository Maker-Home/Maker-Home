<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Support\Contract\ContractDifference;

/**
 * Compares the operations the code declares with their entries in the designed contract, until the
 * phase gate makes the generated file the contract (docs/design.md D153, D171).
 *
 * Only operations that have a route are compared, and the calls to outside addresses the code declares
 * (the `webhooks` block), each on what a caller depends on ({@see CallerView}):
 * wording, examples and order are not compared. Each difference is reported as operation, where,
 * designed and built; an operation the designed file lacks is one difference.
 */
final readonly class ContractComparison
{
    /**
     * @param  CallerView  $view  Reads both contracts the same way.
     */
    public function __construct(private CallerView $view) {}

    /**
     * Where the built operations differ from the designed ones.
     *
     * @param  array<string, mixed>  $designed  The designed contract.
     * @param  array<string, mixed>  $built  The contract the code generates.
     * @param  list<string>  $tags  Only operations of these tags; none means every tag.
     * @param  list<string>  $operationIds  Only these operations; none means every operation.
     * @return array{compared: int, differences: list<ContractDifference>}
     */
    public function compare(array $designed, array $built, array $tags = [], array $operationIds = []): array
    {
        $designedOperations = $this->view->operations($designed);
        $designedById = [];
        foreach ($designedOperations as $key => $operation) {
            $designedById[(string) $operation['operationId']] = $key;
        }
        $compared = 0;
        $differences = [];
        $designedOperations = [...$designedOperations, ...$this->view->webhooks($designed)];
        foreach ([...$this->view->operations($built), ...$this->view->webhooks($built)] as $key => $operation) {
            if (($tags !== [] && ! in_array($operation['tag'], $tags, true)) || ($operationIds !== [] && ! in_array($operation['operationId'], $operationIds, true))) {
                continue;
            }
            $compared++;
            $label = CallerView::label($key, $operation);
            $entry = $designedOperations[$key] ?? null;
            if ($entry === null) {
                $elsewhere = $designedById[(string) $operation['operationId']] ?? null;
                $differences[] = new ContractDifference($label, 'operation', $elsewhere === null ? '(none)' : json_encode($elsewhere, JSON_UNESCAPED_SLASHES).' is this operation', json_encode($key, JSON_UNESCAPED_SLASHES) ?: '');

                continue;
            }
            foreach (self::diff($entry, $operation) as [$where, $was, $now]) {
                $differences[] = new ContractDifference($label, $where, $was, $now);
            }
        }

        return ['compared' => $compared, 'differences' => $differences];
    }

    /**
     * Every place two views differ: a field one has and the other lacks, or a value not the same.
     *
     * @param  array<mixed>|scalar|null  $one  The first.
     * @param  array<mixed>|scalar|null  $other  The second.
     * @param  string  $where  Where they are.
     * @param  bool  $fields  Whether their keys are the names of a schema's fields.
     * @return list<array{0: string, 1: string, 2: string}> Where, the first as JSON, the second as JSON.
     */
    public static function diff(mixed $one, mixed $other, string $where = '', bool $fields = false): array
    {
        if (is_array($one) && is_array($other) && ! array_is_list($one) && ! array_is_list($other)) {
            $differences = [];
            $keys = array_unique([...array_map('strval', array_keys($one)), ...array_map('strval', array_keys($other))]);
            sort($keys, SORT_STRING);
            foreach ($keys as $key) {
                $place = $fields ? ($where === '' ? $key : $where.'.'.$key) : self::place($where, $key);
                if (! array_key_exists($key, $one) || ! array_key_exists($key, $other)) {
                    $differences[] = [$place, self::show($one[$key] ?? null, array_key_exists($key, $one)), self::show($other[$key] ?? null, array_key_exists($key, $other))];

                    continue;
                }
                /** @var array<mixed>|scalar|null $first */
                $first = $one[$key];
                /** @var array<mixed>|scalar|null $second */
                $second = $other[$key];
                $differences = [...$differences, ...self::diff($first, $second, $place, ! $fields && $key === 'properties')];
            }

            return $differences;
        }

        return $one === $other ? [] : [[$where === '' ? '(whole)' : $where, self::show($one, true), self::show($other, true)]];
    }

    /**
     * A value as a difference shows it.
     *
     * @param  array<mixed>|scalar|null  $value  The value.
     * @param  bool  $present  Whether it is there at all.
     */
    public static function show(mixed $value, bool $present): string
    {
        return $present ? (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '(none)';
    }

    /**
     * The place of a key under another: a schema's fields by their names, a list's items as `[]`.
     *
     * @param  string  $where  The place so far.
     * @param  string  $key  The key.
     */
    public static function place(string $where, string $key): string
    {
        return match ($key) {
            'properties', 'schema' => $where,
            'items' => $where.'[]',
            default => $where === '' ? $key : $where.'.'.$key,
        };
    }
}

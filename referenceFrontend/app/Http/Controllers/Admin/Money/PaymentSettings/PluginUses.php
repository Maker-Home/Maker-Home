<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\PaymentSettings;

use App\ApiClient\PaymentPluginUse;

/**
 * The matrix of the payment settings as the page holds it (docs/design.md PAY-4, ADM-18): for each of the
 * three uses, the payment plugins' ids that have a yes in it, in order. The two customer columns' order is
 * the order the checkout shows. It is read from the value the server answered, carried in each of the
 * card's forms as it was drawn, and given back with one change, to be sent whole (setSetting). The page
 * decides nothing of what may be given a yes: the server checks the value it is sent.
 */
final readonly class PluginUses
{
    /**
     * @param  array<string, list<string>>  $columns  Each use's ids in order, by the use's value, all three present.
     */
    private function __construct(private array $columns) {}

    /**
     * The matrix in a value as the server answers it or as a form carried it: an object of the three uses,
     * each a list of ids. A use left out, or a list that holds anything but ids, reads as no yes in it.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|\stdClass|null  $value  The value, as decoded: an object or an array by use; anything else reads as no yes anywhere.
     */
    public static function of(string|int|float|bool|array|\stdClass|null $value): self
    {
        $fields = $value instanceof \stdClass ? get_object_vars($value) : (is_array($value) ? $value : []);
        $columns = [];
        foreach (PaymentPluginUse::cases() as $use) {
            $listed = $fields[$use->value] ?? [];
            $ids = [];
            foreach (is_array($listed) ? $listed : [] as $id) {
                if (is_string($id) && $id !== '' && ! in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }
            $columns[$use->value] = $ids;
        }

        return new self($columns);
    }

    /**
     * The matrix in the text a form carries; null where the text is not the JSON of an object.
     *
     * @param  string  $text  The text the form sent.
     */
    public static function fromText(string $text): ?self
    {
        try {
            $decoded = json_decode($text, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return $decoded instanceof \stdClass ? self::of($decoded) : null;
    }

    /**
     * The ids with a yes in a use, in order.
     *
     * @param  PaymentPluginUse  $use  The use.
     * @return list<string>
     */
    public function in(PaymentPluginUse $use): array
    {
        return $this->columns[$use->value];
    }

    /**
     * A plugin's place in a use's order, from 1; null where it has no yes there.
     *
     * @param  PaymentPluginUse  $use  The use.
     * @param  string  $pluginId  The plugin's id.
     */
    public function placeOf(PaymentPluginUse $use, string $pluginId): ?int
    {
        $index = array_search($pluginId, $this->columns[$use->value], true);

        return is_int($index) ? $index + 1 : null;
    }

    /**
     * The matrix with one change: a yes added at the end of the use's order, a yes taken out, or a yes
     * moved one place up or down. A change that changes nothing (a yes given twice, a move past the end)
     * gives the matrix as it is.
     *
     * @param  PaymentPluginUse  $use  The use changed.
     * @param  string  $pluginId  The plugin's id.
     * @param  UseChange  $change  The change.
     */
    public function with(PaymentPluginUse $use, string $pluginId, UseChange $change): self
    {
        $ids = $this->columns[$use->value];
        $index = array_search($pluginId, $ids, true);
        if ($change === UseChange::Yes && $index === false) {
            $ids[] = $pluginId;
        } elseif ($change === UseChange::No && is_int($index)) {
            array_splice($ids, $index, 1);
        } elseif (($change === UseChange::Up || $change === UseChange::Down) && is_int($index)) {
            $other = $change === UseChange::Up ? $index - 1 : $index + 1;
            if (isset($ids[$other])) {
                [$ids[$index], $ids[$other]] = [$ids[$other], $ids[$index]];
            }
        }
        $columns = $this->columns;
        $columns[$use->value] = array_values($ids);

        return new self($columns);
    }

    /**
     * The value to send, an object of the three uses in their order.
     */
    public function value(): \stdClass
    {
        return (object) $this->columns;
    }

    /**
     * The value as the JSON a form carries.
     */
    public function text(): string
    {
        return json_encode($this->value(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}

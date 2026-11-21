<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\ApiClient\CheckoutsPlugin;

/**
 * The ways to pay one paying form draws (docs/design.md PAY-4), as the server offers them for what the
 * checkout pays: the plugins of one column of the payment settings, in that column's order. A form that
 * starts one checkout draws one set; a form whose box saves the card entered draws two, the set of the
 * checkout that does not save and the set of the one that does, each shown while the box says so
 * (`data-mh-shown-when`, public/assets/formFits.js). A set of one plugin, or of none, draws nothing, and its
 * press goes to the one offered, or is answered that there is no way to pay ({@see CheckoutWords::noWayToPay()}).
 * Drawn by `<x-pay-with>`; its press is read by {@see CheckoutStarts::plugin()}.
 */
final readonly class PaymentChoice
{
    /** The field a set's radio buttons send the chosen plugin's id in, as `pluginId[pay]` or `pluginId[save]`. */
    public const string FIELD = 'pluginId';

    /** The key of the set of a checkout that does not save the card entered. */
    public const string PAYS = 'pay';

    /** The key of the set of a checkout that saves the card entered. */
    public const string SAVES = 'save';

    /**
     * Each set is the form's own: its key, the plugins offered in order, and the rule of the box it is
     * shown under, null for always.
     *
     * @param  list<array{key: string, plugins: list<CheckoutsPlugin>, shownWhen: ?string}>  $sets  Each set the form may draw.
     */
    public function __construct(public array $sets) {}

    /** The choice of a form that draws no ways to pay. */
    public static function none(): self
    {
        return new self([]);
    }

    /**
     * The sets to draw: those with more than one plugin offered.
     *
     * @return list<array{key: string, plugins: list<CheckoutsPlugin>, shownWhen: ?string}>
     */
    public function shown(): array
    {
        return array_values(array_filter($this->sets, static fn (array $set): bool => count($set['plugins']) > 1));
    }

    /**
     * The name of a set's radio buttons.
     *
     * @param  string  $key  The set's key.
     */
    public static function fieldOf(string $key): string
    {
        return self::FIELD.'['.$key.']';
    }
}

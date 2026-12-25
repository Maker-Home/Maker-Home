<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\ApiClient\ApiClient;
use App\ApiClient\CheckoutsPlugin;
use App\ApiClient\PaymentPluginUse;
use App\ApiClient\Refusal;

/**
 * The payment plugins the server offers for each use, the columns of the payment settings (PAY-4), as one
 * page or one press reads them: `listPaymentPlugins` is read once for each use, to its last page, and its order
 * is kept.
 *
 * The use is always the server's own: an invoice's or a purchase's `checkoutUse`, or `recurringCharges` for
 * a checkout that saves the method entered. A use this frontend does not know offers nothing, since it
 * cannot be asked for.
 */
final class OfferedPlugins
{
    /** The most plugins a page of the list holds: the largest the API gives. */
    public const int PAGE = 200;

    /** @var array<string, list<CheckoutsPlugin>|Refusal> What each use was answered, by its value. */
    private array $read = [];

    /** Reads through the API as the page's caller reaches it. */
    public function __construct(private readonly ApiClient $api) {}

    /**
     * The plugins offered for a use, in the column's order, only those that save the method entered where
     * the checkout saves it.
     *
     * @param  PaymentPluginUse|string  $use  The use, as the server gave it; a string for one this frontend does not know.
     * @param  bool  $savesMethod  Whether only a plugin that saves the method entered will do.
     * @return list<CheckoutsPlugin>|Refusal The plugins; the refusal of the list.
     */
    public function of(PaymentPluginUse|string $use, bool $savesMethod = false): array|Refusal
    {
        if (! $use instanceof PaymentPluginUse) {
            return [];
        }
        $this->read[$use->value] ??= $this->every($use);
        $plugins = $this->read[$use->value];
        if ($plugins instanceof Refusal) {
            return $plugins;
        }

        return array_values(array_filter($plugins, static fn (CheckoutsPlugin $plugin): bool => ! $savesMethod || $plugin->savesMethod));
    }

    /**
     * Every plugin offered for a use, from the list's first page on to its last; or the refusal of a page.
     *
     * @return list<CheckoutsPlugin>|Refusal
     */
    private function every(PaymentPluginUse $use): array|Refusal
    {
        $plugins = [];
        $cursor = null;
        do {
            $page = $this->api->listPaymentPlugins($use, $cursor, self::PAGE);
            if ($page instanceof Refusal) {
                return $page;
            }
            $plugins = [...$plugins, ...$page->items];
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $plugins;
    }

    /**
     * The choice of a form that starts one checkout: one set, of the use given, shown always or while a
     * choice of the form it is drawn in says so.
     *
     * @param  PaymentPluginUse|string  $use  The use, as the server gave it.
     * @param  bool  $savesMethod  Whether the checkout saves the method entered.
     * @param  ?string  $shownWhen  The rule of the choice of the form it is shown under (`<x-fits>`); null for always.
     */
    public function choice(PaymentPluginUse|string $use, bool $savesMethod = false, ?string $shownWhen = null): PaymentChoice
    {
        return new PaymentChoice([self::set($savesMethod ? PaymentChoice::SAVES : PaymentChoice::PAYS, $use, $this->of($use, $savesMethod), $shownWhen)]);
    }

    /**
     * The choice of a form whose box saves the card entered: the set of the use given while the box is
     * not ticked, and the set of `recurringCharges`, of plugins that save, while it is.
     *
     * @param  PaymentPluginUse|string  $use  The use of the checkout that does not save, as the server gave it.
     * @param  string  $box  The name of the box that saves the card.
     */
    public function choiceWithSave(PaymentPluginUse|string $use, string $box): PaymentChoice
    {
        return new PaymentChoice([
            self::set(PaymentChoice::PAYS, $use, $this->of($use), $box.':'),
            self::set(PaymentChoice::SAVES, PaymentPluginUse::RecurringCharges, $this->of(PaymentPluginUse::RecurringCharges, true), $box.':1'),
        ]);
    }

    /**
     * One set of a choice; a refused list draws none, and its press shows the refusal.
     *
     * @param  PaymentPluginUse|string  $use  The use it was read for, as the server gave it.
     * @param  list<CheckoutsPlugin>|Refusal  $plugins  The plugins offered, or the refusal of the list.
     * @param  ?string  $shownWhen  The rule of the box it is shown under; null for always.
     * @return array{key: string, use: string, plugins: list<CheckoutsPlugin>, shownWhen: ?string}
     */
    private static function set(string $key, PaymentPluginUse|string $use, array|Refusal $plugins, ?string $shownWhen): array
    {
        return ['key' => $key, 'use' => $use instanceof PaymentPluginUse ? $use->value : $use, 'plugins' => $plugins instanceof Refusal ? [] : $plugins, 'shownWhen' => $shownWhen];
    }
}

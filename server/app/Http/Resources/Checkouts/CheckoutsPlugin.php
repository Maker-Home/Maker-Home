<?php

declare(strict_types=1);

namespace App\Http\Resources\Checkouts;

use App\Enums\Integrations\PaymentPresentationType;
use App\Services\Checkouts\PaymentPluginOffers;
use App\Support\Contract\Example;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;

/**
 * A payment plugin on offer for a checkout (PAY-4, PAY-25): how its checkout is
 * shown and whether it saves the method a payer enters.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Sample Pay', 'presents' => 'fields', 'savesMethod' => true])]
final readonly class CheckoutsPlugin
{
    /**
     * @param  PublicId  $id  The plugin's id, which a checkout is started with.
     * @param  string  $name  The plugin's name.
     * @param  PaymentPresentationType  $presents  Its own fields on the frontend's page, or its company's own page.
     * @param  bool  $savesMethod  Whether it saves the method a payer enters, to be charged later.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public PaymentPresentationType $presents,
        public bool $savesMethod,
    ) {}

    /**
     * The answer for a plugin on offer.
     *
     * @param  InstalledPlugin  $plugin  The plugin, a payment plugin.
     *
     * @throws \LogicException For a plugin that does not say how its checkout is shown, which no payment plugin is.
     */
    public static function of(InstalledPlugin $plugin): self
    {
        $presents = $plugin->manifest->presents ?? throw new \LogicException('A payment plugin says how its checkout is shown.');

        return new self($plugin->id, $plugin->name(), $presents, PaymentPluginOffers::savesMethod($plugin));
    }
}

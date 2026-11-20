<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Store;

use App\Http\Controllers\Portal\Payments\PaymentForms;

/**
 * The pages that draw the card Recurring (docs/design.md POR-20), so that ending a recurring item from
 * one goes back to it: the Store and the Billing page. The form that ends it sends
 * the page's value in {@see self::FIELD}, and a value that is none of these goes back to the Store.
 */
enum RecurringPage: string
{
    /** The form's field that names the page. */
    public const string FIELD = 'from';

    /** The card's id as a part of the page it is drawn on, which End and Stop redraw in place. */
    public const string PART = 'recurringList';

    case Store = 'store';
    case Payments = 'payments';

    /**
     * The page as a query carries it to a page that comes back to it, such as the page that waits for a
     * charge: nothing for the Store, which such a page goes back to by default.
     *
     * @return array<string, string>
     */
    public function query(): array
    {
        return $this === self::Store ? [] : [self::FIELD => $this->value];
    }

    /**
     * The page's name, as a link back to it reads.
     */
    public function name(): string
    {
        return match ($this) {
            self::Store => 'Store',
            self::Payments => 'Billing',
        };
    }

    /**
     * The words of a button back to the page: "Back to the Store", "Back to Billing".
     */
    public function backLabel(): string
    {
        return match ($this) {
            self::Store => SaveCardToBuy::BACK_LABEL,
            self::Payments => PaymentForms::BACK_LABEL,
        };
    }

    /**
     * The page's route name.
     */
    public function route(): string
    {
        return match ($this) {
            self::Store => 'portal.store',
            self::Payments => 'portal.payments',
        };
    }
}

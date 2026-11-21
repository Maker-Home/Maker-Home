<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\PaymentSettings;

/**
 * The one change a press of the matrix's card makes to one plugin in one column (docs/design.md ADM-18):
 * its switch to Yes or to No, or Move up or Move down in the column's order.
 */
enum UseChange: string
{
    case Yes = 'yes';
    case No = 'no';
    case Up = 'up';
    case Down = 'down';
}

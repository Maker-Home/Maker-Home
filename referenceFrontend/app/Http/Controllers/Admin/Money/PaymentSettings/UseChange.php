<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\PaymentSettings;

/**
 * The one change a press of a switch of the matrix's card makes to one plugin in one column
 * (docs/design.md ADM-18): to Yes or to No. The order of a customer column is set by priority
 * (SetPluginPriorities).
 */
enum UseChange: string
{
    case Yes = 'yes';
    case No = 'no';
}

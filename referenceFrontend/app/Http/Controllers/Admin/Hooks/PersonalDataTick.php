<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\CurrentToken;
use App\ApiClient\OperationPermissions;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Http\Request;

/**
 * The tick Include personal data on a subscription's form (docs/design.md INT-8). Ticking it, or saving a
 * subscription that still carries personal data, needs a permission the operation that sends the form also
 * asks, beside its own, as the contract names it (`x-alsoAsks`: to export personal data); unticking it does
 * not. So where the person is known not to hold it, the tick is drawn disabled with the kit's words only where
 * it is drawn unticked, and a tick drawn ticked stays open, so they can turn it off. Known means the token in
 * use was read; where it could not be, nothing is known, the tick is drawn to press, and the server's refusal
 * stands at it. A tick drawn disabled is sent with a hidden marker ({@see self::DISABLED}) and is never read
 * from what is sent: it was drawn unticked, and stays so, whatever the person may do by the time it is sent.
 * The server still decides.
 */
final readonly class PersonalDataTick
{
    /** The hidden field a form carries with a tick drawn disabled. */
    public const string DISABLED = 'drawn[carriesPersonalDataDisabled]';

    /** The line beside a tick drawn ticked, for a person known not to hold the permission. */
    public const string OFF_ONLY = 'You don\'t have permission to export personal data. You can turn this off, but you can\'t save other changes while it is on.';

    /**
     * Whether the person is known not to hold a permission the operation also asks.
     *
     * @param  CurrentPerson  $person  The person signed in.
     * @param  string  $operationId  The operation the form sends: addWebhookSubscription or changeWebhookSubscription.
     */
    public static function knownNotPermitted(CurrentPerson $person, string $operationId): bool
    {
        if (! $person->token() instanceof CurrentToken) {
            return false;
        }
        $held = $person->permissions();
        foreach (OperationPermissions::alsoAsks($operationId) as $permission) {
            if (! in_array($permission->value, $held, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the form asks for personal data: never where the tick was drawn disabled (the form carries
     * {@see self::DISABLED}), which was drawn unticked; otherwise as it was ticked.
     *
     * @param  Request  $request  The form, with `carriesPersonalData` and, for a tick drawn disabled, the marker.
     */
    public static function sent(Request $request): bool
    {
        if ((FormInput::named($request, 'drawn')['carriesPersonalDataDisabled'] ?? null) === '1') {
            return false;
        }

        return FormInput::ticked($request, 'carriesPersonalData');
    }
}

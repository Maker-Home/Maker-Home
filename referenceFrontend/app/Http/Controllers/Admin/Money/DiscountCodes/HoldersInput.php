<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\ProofTypeList;
use App\ApiClient\ProofTypeState;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Http\Request;

/**
 * Whom a discount code applies to, as its create and edit forms send it (docs/design.md PAY-17, MEM-23):
 * the type of proof whose holders alone it applies to, empty for anyone, and whether it applies by itself,
 * a tick sent only where it is ticked.
 */
final class HoldersInput
{
    /** The most types offered, one page of the list. */
    private const int TYPES = 200;

    /**
     * Ask for the types of proof the forms offer, to be sent with the page's other reads: those not retired;
     * nothing is asked for a person who may not list them, whose form offers Anyone alone.
     *
     * @param  ApiPool  $pool  The request's reads.
     * @param  CurrentPerson  $access  Whether the person may list the types.
     * @return ?PendingCall<ProofTypeList> Null where nothing is asked.
     */
    public static function ask(ApiPool $pool, CurrentPerson $access): ?PendingCall
    {
        return $access->mayCall('listProofTypes') ? $pool->listProofTypes(state: ProofTypeState::Offered, limit: self::TYPES) : null;
    }

    /**
     * The types of proof the forms offer, by id, from what {@see self::ask()} asked; none where nothing was
     * asked or the list could not be read.
     *
     * @param  ?PendingCall<ProofTypeList>  $asked  The read; null for none.
     * @return array<string, string> Each type's name, by its id.
     */
    public static function choices(?PendingCall $asked): array
    {
        $types = $asked?->answer();
        $choices = [];
        if ($types instanceof ProofTypeList) {
            foreach ($types->items as $type) {
                $choices[$type->id] = $type->name;
            }
        }

        return $choices;
    }

    /**
     * The type of proof chosen; null for anyone.
     *
     * @param  Request  $request  The form, with `proofTypeId`.
     */
    public static function proofTypeId(Request $request): ?string
    {
        $chosen = trim(FormInput::text($request, 'proofTypeId'));

        return $chosen === '' ? null : $chosen;
    }

    /**
     * Whether Applies by itself is ticked.
     *
     * @param  Request  $request  The form, with `appliesByItself` where it is ticked.
     */
    public static function byItself(Request $request): bool
    {
        return FormInput::text($request, 'appliesByItself') === '1';
    }
}

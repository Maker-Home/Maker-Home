<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Refusal;

/**
 * The lists of options a plugin's settings of type `choice` are picked from (docs/design.md INT-17). A
 * plugin whose manifest declares such a setting, or a choice map, implements this beside its capability's
 * contract, and reads each list from its outside system when it is asked.
 */
interface SettingOptions
{
    /** The most options one list gives. */
    public const int MOST = 1000;

    /**
     * The options of one of its lists, in the order its outside system gives them.
     *
     * @param  string  $list  The list's name, as its manifest names it on a setting.
     * @param  ?string  $search  Words the names must hold, ignoring case; null for every one.
     * @return list<SettingChoice>|Refusal A refusal with code `notFound` for a list it does not have;
     *                                     `unavailable` when its outside system cannot be asked now.
     */
    public function listOptions(string $list, ?string $search): array|Refusal;
}

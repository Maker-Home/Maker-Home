<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Refusal;

/**
 * What every provider is, whatever its capability (docs/design.md section 6.1): a drop-in implementation
 * of one capability contract, made by the registry with its {@see ProviderContext} and handed to the core
 * only inside a guard for its contract (INT-11).
 *
 * A provider acts when told and decides nothing (P14). A method that can fail answers with a refusal;
 * a throw, a call past its time or an answer its contract does not allow is caught by the guard,
 * recorded as a fault and answered to the core as a refusal.
 */
interface Provider
{
    /**
     * Run the provider's own test against its outside system, with its settings as saved (ADM-4): a
     * light call that proves the settings work, and changes nothing there.
     *
     * @return SelfTestOutcome|Refusal A refusal with code `addressRefused` when an address in its settings
     *                                 may not be called (SEC-65).
     */
    public function selfTest(): SelfTestOutcome|Refusal;
}

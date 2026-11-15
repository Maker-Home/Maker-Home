<?php

declare(strict_types=1);

namespace App\Services\CheckoutGuard;

use App\Contracts\Capabilities\ChallengeAnswer;
use App\Contracts\Capabilities\ChallengeInterface;
use App\Contracts\Capabilities\ChallengeRequest;
use App\Contracts\Capabilities\ChallengeVerdict;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginWork;
use App\Http\Resources\CheckoutGuard\CheckoutChallenge;
use App\Services\Integrations\PluginRegistry;
use App\Support\CheckoutGuard\CheckoutChallengeAnswer;
use App\Support\CheckoutGuard\CheckoutGuardSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * The challenge a checkout asks (docs/design.md SEC-15): issued and judged by the challenge plugin the
 * setting names, or, with the setting empty, by the one challenge plugin in use. The core never names
 * one; which service stands behind the plugin is open (question 74), and this asks it only through
 * {@see ChallengeInterface}, guarded.
 *
 * A challenge is issued for the form `checkout` and the caller's address. A caller is given the guard's
 * own id for it ({@see CheckoutChallengeAnswer}) and answers with that id and the response.
 */
final readonly class CheckoutChallenges
{
    /** The core's name for the form a checkout's challenge is shown on. */
    public const string FORM = 'checkout';

    /**
     * @param  PluginRegistry  $registry  The challenge plugins.
     * @param  SettingsReader  $settings  Which one is named.
     */
    public function __construct(
        private PluginRegistry $registry,
        private SettingsReader $settings,
    ) {}

    /**
     * Issue a challenge for a caller.
     *
     * @param  string  $callerAddress  The caller's address, from the one caller-address function.
     * @return CheckoutChallenge|Refusal A refusal with code `unavailable` when no challenge plugin can be
     *                                   had, or its own when it cannot issue one now.
     */
    public function issue(string $callerAddress): CheckoutChallenge|Refusal
    {
        $plugin = $this->plugin();
        if ($plugin instanceof Refusal) {
            return $plugin;
        }
        $challenge = $plugin->issue(new ChallengeRequest(self::FORM, $callerAddress));
        if ($challenge instanceof Refusal) {
            return $challenge;
        }

        return new CheckoutChallenge(CheckoutChallengeAnswer::idFor($challenge->challengeId), $challenge->parameters);
    }

    /**
     * Judge an answer a caller sent.
     *
     * @param  string  $answer  The answer as sent: the challenge's id as it was given, a full stop and the response.
     * @param  string  $callerAddress  The caller's address, from the one caller-address function.
     * @return bool|Refusal Whether it passed; an answer that is not one the guard could take fails. A
     *                      refusal with code `unavailable` when no challenge plugin can be had, or its
     *                      own when it cannot judge now.
     */
    public function passes(string $answer, string $callerAddress): bool|Refusal
    {
        $plugin = $this->plugin();
        if ($plugin instanceof Refusal) {
            return $plugin;
        }
        $read = CheckoutChallengeAnswer::read($answer);
        if ($read === null) {
            return false;
        }
        $verdict = $plugin->verify(new ChallengeAnswer($read->challengeId, $read->response, $callerAddress));

        return $verdict instanceof ChallengeVerdict ? $verdict->passed : $verdict;
    }

    /**
     * Whether a challenge plugin can be had now, so that a challenge can be asked at all.
     */
    public function canAsk(): bool
    {
        return ! $this->plugin() instanceof Refusal;
    }

    /**
     * What is wrong with a value of the setting that names the challenge plugin, as it is saved.
     *
     * An empty value means the one challenge plugin in use, so while more than one is in use it names
     * none, and the challenge's number would close public checkout for everybody: that is a problem too.
     * With none in use there is no plugin to name, and the empty value is no problem of this setting's.
     *
     * @param  string  $value  The value.
     * @return ?string Null when it names a challenge plugin in use, or is empty while at most one is.
     */
    public function settingProblem(string $value): ?string
    {
        $named = trim($value);
        $inUse = $this->registry->ofCapability(Capability::ChallengeInterface);
        if ($named === '') {
            return count($inUse) <= 1 ? null
                : 'More than one challenge plugin is in use and the setting names none, so no checkout could be asked a challenge and public checkout would close once one is asked; name the one to ask through.';
        }
        foreach ($inUse as $plugin) {
            if ($plugin->id->value === $named) {
                return null;
            }
        }

        return 'No challenge plugin with this id is in use, so no checkout could be asked a challenge and public checkout would pause once one is asked; put it in use first, then name it.';
    }

    /**
     * Whether a plugin is one checkouts are asked through.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    public static function serves(InstalledPlugin $plugin): bool
    {
        return $plugin->manifest->capability === Capability::ChallengeInterface;
    }

    /**
     * The challenge plugin, guarded.
     *
     * @return ChallengeInterface|Refusal A refusal with code `unavailable` when the setting names none in
     *                                    use, or is empty and not exactly one is in use, or it cannot be made.
     */
    private function plugin(): ChallengeInterface|Refusal
    {
        $named = trim($this->settings->text(CheckoutGuardSettings::CHALLENGE_PLUGIN));
        $handed = $this->registry->ofCapability(Capability::ChallengeInterface);
        $chosen = null;
        foreach ($handed as $plugin) {
            if ($named === '' ? count($handed) === 1 : $plugin->id->value === $named) {
                $chosen = $plugin;
            }
        }
        if ($chosen === null) {
            return new Refusal(
                RefusalCode::Unavailable,
                'No challenge can be shown just now.',
                'A checkout\'s challenge is asked through the challenge plugin the setting '.CheckoutGuardSettings::CHALLENGE_PLUGIN.' names, or the one in use when it is empty.',
            );
        }

        return $this->registry->challengePlugin($chosen, PluginWork::New);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Challenges;

use App\Contracts\Capabilities\ChallengeAnswer;
use App\Contracts\Capabilities\ChallengeInterface;
use App\Contracts\Capabilities\ChallengeRequest;
use App\Contracts\Capabilities\ChallengeVerdict;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\ChallengeForm;
use App\Http\Resources\Challenges\Challenge;
use App\Services\CheckoutGuard\CheckoutChallenges;
use App\Services\Integrations\PluginRegistry;
use App\Services\SignInPages\SignInChallenges;
use App\Support\Challenges\ChallengeSettings;
use App\Support\Challenges\SentChallengeAnswer;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * The one way the core asks a challenge on a public form (docs/design.md SEC-15): issued and judged by the
 * challenge plugin the setting names, or, with the setting empty, by the one challenge plugin in use. The
 * core never names one, and asks it only through {@see ChallengeInterface}, guarded. A checkout asks it
 * through {@see CheckoutChallenges} and a step of signing in through
 * {@see SignInChallenges}, each for its own type of form.
 *
 * A challenge is issued for one type of form and the caller's address. A caller is given the server's own
 * id for it ({@see SentChallengeAnswer}) and answers with that id and the response, and the answer passes
 * only for the type of form it was issued for.
 */
final readonly class Challenges
{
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
     * @param  ChallengeForm  $form  The type of form it is drawn on.
     * @param  string  $callerAddress  The caller's address, from the one caller-address function.
     * @return Challenge|Refusal A refusal with code `unavailable` when no challenge plugin can be had, or
     *                           its own when it cannot issue one now.
     */
    public function issue(ChallengeForm $form, string $callerAddress): Challenge|Refusal
    {
        $plugin = $this->plugin();
        if ($plugin instanceof Refusal) {
            return $plugin;
        }
        $challenge = $plugin->issue(new ChallengeRequest($form, $callerAddress));
        if ($challenge instanceof Refusal) {
            return $challenge;
        }

        return new Challenge(SentChallengeAnswer::idFor($challenge->challengeId), $challenge->parameters);
    }

    /**
     * Judge an answer a caller sent.
     *
     * @param  ChallengeForm  $form  The type of form it was sent from.
     * @param  string  $answer  The answer as sent: the challenge's id as it was given, a full stop and the response.
     * @param  string  $callerAddress  The caller's address, from the one caller-address function.
     * @return bool|Refusal Whether it passed; an answer that is not one the server could take fails. A
     *                      refusal with code `unavailable` when no challenge plugin can be had, or its
     *                      own when it cannot judge now.
     */
    public function passes(ChallengeForm $form, #[\SensitiveParameter] string $answer, string $callerAddress): bool|Refusal
    {
        $plugin = $this->plugin();
        if ($plugin instanceof Refusal) {
            return $plugin;
        }
        $read = SentChallengeAnswer::read($answer);
        if ($read === null) {
            return false;
        }
        $verdict = $plugin->verify(new ChallengeAnswer($read->challengeId, $read->response, $callerAddress, $form));

        return $verdict instanceof ChallengeVerdict ? $verdict->passed : $verdict;
    }

    /**
     * Whether a challenge plugin is on now, so that every public form that asks one asks it.
     */
    public function canAsk(): bool
    {
        return ! $this->plugin() instanceof Refusal;
    }

    /**
     * What is wrong with a value of the setting that names the challenge plugin, as it is saved.
     *
     * An empty value means the one challenge plugin in use, so while more than one is in use it names
     * none, and no public form would draw a check: that is a problem too. With none in use there is no
     * plugin to name, and the empty value is no problem of this setting's.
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
                : 'More than one challenge plugin is in use and the setting names none, so no public form draws a check; name the one to ask through.';
        }
        foreach ($inUse as $plugin) {
            if ($plugin->id->value === $named) {
                return null;
            }
        }

        return 'No challenge plugin with this id is in use, so no public form draws a check; enable it first, then name it.';
    }

    /**
     * Whether a plugin is one the public forms are asked through.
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
        $named = trim($this->settings->text(ChallengeSettings::PLUGIN));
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
                'No check can be shown just now.',
                'A public form\'s challenge is asked through the challenge plugin the setting '.ChallengeSettings::PLUGIN.' names, or the one in use when it is empty.',
            );
        }

        return $this->registry->challengePlugin($chosen);
    }
}

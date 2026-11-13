<?php

declare(strict_types=1);

namespace Providers\Slack;

use App\Contracts\Capabilities\ProviderSettings;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The provider's settings as saved, read and checked once for each call (docs/design.md INT-6): the
 * app's bot token, its signing secret and the channels a post may go to. Nothing here comes from
 * Laravel's configuration or the environment.
 *
 * A setting that is not set, or is not of the form Slack gives it, is a refusal that names the setting
 * and never its value. Neither secret is ever shown in a dump.
 */
final readonly class SlackSettings
{
    /** What a bot token looks like. */
    private const string BOT_TOKEN = '/^xoxb-[A-Za-z0-9-]{10,250}$/';

    /** What a signing secret looks like: hexadecimal. */
    private const string SIGNING_SECRET = '/^[a-f0-9]{16,128}$/';

    /** What a channel's id looks like: a public channel begins with C, a private one with G or C. */
    public const string CHANNEL_ID = '/^[CG][A-Z0-9]{8,20}$/';

    /**
     * @param  ?string  $botToken  The app's bot token.
     * @param  ?string  $signingSecret  The app's signing secret.
     * @param  list<string>  $channels  The channels a post may go to, by their ids; each of a channel id's form.
     * @param  bool  $channelsReadable  Whether every channel set is of a channel id's form.
     */
    private function __construct(
        #[\SensitiveParameter] public ?string $botToken,
        #[\SensitiveParameter] public ?string $signingSecret,
        public array $channels,
        public bool $channelsReadable,
    ) {}

    /**
     * Read the settings as saved.
     *
     * @param  ProviderSettings  $settings  The provider's settings.
     */
    public static function read(ProviderSettings $settings): self
    {
        $channels = [];
        $readable = true;
        foreach (explode(',', (string) $settings->text('channels')) as $channel) {
            $channel = trim($channel);
            if ($channel === '') {
                continue;
            }
            if (preg_match(self::CHANNEL_ID, $channel) !== 1) {
                $readable = false;

                continue;
            }
            $channels[] = $channel;
        }

        return new self(self::filled($settings->text('botToken')), self::filled($settings->text('signingSecret')), array_values(array_unique($channels)), $readable);
    }

    /**
     * Why Slack cannot be called with these settings, or null when it can: a bot token of Slack's form.
     */
    public function callRefusal(): ?Refusal
    {
        if ($this->botToken === null || preg_match(self::BOT_TOKEN, $this->botToken) !== 1) {
            return self::unset('botToken', 'The bot token is not set, or is not a bot token, which begins xoxb-.');
        }

        return null;
    }

    /**
     * Why no event can be proven with these settings, or null when one can: a signing secret of Slack's
     * form.
     */
    public function eventRefusal(): ?string
    {
        return $this->signingSecret === null || preg_match(self::SIGNING_SECRET, $this->signingSecret) !== 1
            ? 'The signing secret is not set in the provider\'s settings, or is not one of Slack\'s.'
            : null;
    }

    /**
     * Whether a post may go to a channel: it is one of the channels set.
     *
     * @param  string  $channel  The channel's id.
     */
    public function allows(string $channel): bool
    {
        return in_array($channel, $this->channels, true);
    }

    /**
     * The settings without the secrets, for a dump.
     *
     * @return array{channels: list<string>}
     */
    public function __debugInfo(): array
    {
        return ['channels' => $this->channels];
    }

    /**
     * A text that is set and not blank, else null.
     *
     * @param  ?string  $value  The value as saved.
     */
    private static function filled(#[\SensitiveParameter] ?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : trim($value);
    }

    /**
     * The refusal of a setting that is missing or of the wrong form.
     *
     * @param  string  $key  The setting.
     * @param  string  $why  Why, for an admin.
     */
    private static function unset(string $key, string $why): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $why.' Set it on the provider\'s settings.', 'The provider\'s settings are not complete.', [$key => $why]);
    }
}

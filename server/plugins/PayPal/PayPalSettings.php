<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The plugin's settings as saved, read and checked once for each call (docs/design.md INT-6): which of
 * PayPal's two systems it talks to, the REST app's credentials, the webhook its signed notifications are
 * sent for, and the account its legacy notifications must be meant for. Nothing here comes from Laravel's
 * configuration or the environment.
 *
 * The environment fixes every address the plugin calls (SEC-26): PayPal's REST API, the address a
 * legacy notification is sent back to, and the host a signing certificate is fetched from. Each is one
 * of two constants for each environment, so no address is ever read from a setting typed freely or from
 * a call. A setting that is not set, or is not of the form PayPal gives it, is a refusal that names the
 * setting and never its value. The secret is never shown in a dump.
 */
final readonly class PayPalSettings
{
    /** The live system. */
    public const string LIVE = 'live';

    /** The sandbox, PayPal's own test system. */
    public const string SANDBOX = 'sandbox';

    /** The REST API's address in each environment. */
    public const array API = [self::LIVE => 'https://api-m.paypal.com', self::SANDBOX => 'https://api-m.sandbox.paypal.com'];

    /** Where a legacy notification is sent back to be confirmed, in each environment. */
    public const array LEGACY_CONFIRMATION = [self::LIVE => 'https://ipnpb.paypal.com/cgi-bin/webscr', self::SANDBOX => 'https://ipnpb.sandbox.paypal.com/cgi-bin/webscr'];

    /** The host a signed notification's certificate is fetched from, in each environment. */
    public const array CERTIFICATE_HOST = [self::LIVE => 'api.paypal.com', self::SANDBOX => 'api.sandbox.paypal.com'];

    /** What a REST app's client id and secret look like. */
    private const string CREDENTIAL = '/^[A-Za-z0-9_-]{16,128}$/';

    /** What a webhook's id looks like. */
    private const string WEBHOOK_ID = '/^[A-Za-z0-9-]{8,64}$/';

    /** What an account's merchant id looks like: thirteen capital letters and digits. */
    private const string MERCHANT_ID = '/^[A-Z0-9]{13}$/';

    /**
     * @param  ?string  $environment  `live` or `sandbox`; null when it is set to neither.
     * @param  ?string  $clientId  The REST app's client id.
     * @param  ?string  $clientSecret  The REST app's secret.
     * @param  ?string  $webhookId  The id PayPal gave the webhook of this plugin's address.
     * @param  ?string  $merchantId  The account's merchant id.
     * @param  ?string  $accountEmail  The account's primary email address, in lower case.
     */
    private function __construct(
        public ?string $environment,
        public ?string $clientId,
        #[\SensitiveParameter] public ?string $clientSecret,
        public ?string $webhookId,
        public ?string $merchantId,
        public ?string $accountEmail,
    ) {}

    /**
     * Read the settings as saved.
     *
     * @param  PluginSettings  $settings  The plugin's settings.
     */
    public static function read(PluginSettings $settings): self
    {
        $environment = self::filled($settings->text('environment'));
        $email = self::filled($settings->text('accountEmail'));

        return new self(
            in_array($environment, [self::LIVE, self::SANDBOX], true) ? $environment : null,
            self::filled($settings->text('clientId')),
            self::filled($settings->text('clientSecret')),
            self::filled($settings->text('webhookId')),
            self::filled($settings->text('merchantId')),
            $email === null ? null : strtolower($email),
        );
    }

    /**
     * Why PayPal's REST API cannot be called with these settings, or null when it can: an environment and
     * both halves of the app's credentials, each of PayPal's form.
     */
    public function callRefusal(): ?Refusal
    {
        if ($this->environment === null) {
            return self::unset('environment', 'The environment is not set to live or sandbox.');
        }
        if ($this->clientId === null || preg_match(self::CREDENTIAL, $this->clientId) !== 1
            || $this->clientSecret === null || preg_match(self::CREDENTIAL, $this->clientSecret) !== 1) {
            return self::unset('clientId', 'The REST app\'s client id and secret are not both set, or are not of PayPal\'s form.');
        }

        return null;
    }

    /**
     * Why no signed notification can be proven with these settings, or null when one can: an environment
     * and the webhook's id.
     */
    public function signedRefusal(): ?string
    {
        if ($this->environment === null) {
            return 'The environment is not set to live or sandbox in the plugin\'s settings.';
        }

        return $this->webhookId === null || preg_match(self::WEBHOOK_ID, $this->webhookId) !== 1
            ? 'The webhook\'s id is not set in the plugin\'s settings, or is not one of PayPal\'s.'
            : null;
    }

    /**
     * Why no legacy notification can be confirmed with these settings, or null when one can: an
     * environment, and both the account's merchant id and its primary email address, since a message is
     * meant for the account by the one it carries ({@see LegacyNotice::meantFor()}), and with one of the
     * two missing a genuine message would be read as another account's.
     */
    public function legacyRefusal(): ?string
    {
        if ($this->environment === null) {
            return 'The environment is not set to live or sandbox in the plugin\'s settings.';
        }
        $merchantId = $this->merchantId !== null && preg_match(self::MERCHANT_ID, $this->merchantId) === 1;
        $email = $this->accountEmail !== null && filter_var($this->accountEmail, FILTER_VALIDATE_EMAIL) !== false;

        return $merchantId && $email ? null : 'The account\'s merchant id and its primary email address are not both set in the plugin\'s settings, or are not of their forms.';
    }

    /**
     * The REST API's address. Only called once {@see callRefusal()} found none.
     */
    public function api(): string
    {
        return self::API[$this->environment ?? self::SANDBOX];
    }

    /**
     * Where a legacy notification is sent back. Only called once {@see legacyRefusal()} found none.
     */
    public function legacyConfirmation(): string
    {
        return self::LEGACY_CONFIRMATION[$this->environment ?? self::SANDBOX];
    }

    /**
     * The host a signing certificate is fetched from. Only called once {@see signedRefusal()} found none.
     */
    public function certificateHost(): string
    {
        return self::CERTIFICATE_HOST[$this->environment ?? self::SANDBOX];
    }

    /**
     * The certificate host of PayPal's other environment than the one set; null while none is set.
     */
    public function otherCertificateHost(): ?string
    {
        return match ($this->environment) {
            self::LIVE => self::CERTIFICATE_HOST[self::SANDBOX],
            self::SANDBOX => self::CERTIFICATE_HOST[self::LIVE],
            default => null,
        };
    }

    /**
     * The settings without the secret, for a dump.
     *
     * @return array<string, ?string>
     */
    public function __debugInfo(): array
    {
        return ['environment' => $this->environment, 'clientId' => $this->clientId, 'webhookId' => $this->webhookId, 'merchantId' => $this->merchantId, 'accountEmail' => $this->accountEmail];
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
        return new Refusal(RefusalCode::Unavailable, $why.' Set it on the plugin\'s settings.', 'The plugin\'s settings are not complete.', [$key => $why]);
    }
}

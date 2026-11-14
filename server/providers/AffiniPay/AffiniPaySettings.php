<?php

declare(strict_types=1);

namespace Providers\AffiniPay;

use App\Contracts\Capabilities\ProviderSettings;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The provider's settings as saved, read and checked once for each call (docs/design.md INT-6): the
 * account's secret key, which every call to the gateway is made with; its public key, which the hosted
 * fields are started with and which the page may read; and, where the account has more than one, the
 * card account a charge goes to. Nothing here comes from Laravel's configuration or the environment.
 *
 * A setting that is not set, or is not of the form the gateway gives it, is a refusal that names the
 * setting and never its value. The secret key is never shown in a dump.
 */
final readonly class AffiniPaySettings
{
    /** What a key looks like: letters, digits, dashes and underscores. */
    private const string KEY = '/^[A-Za-z0-9_-]{8,200}$/';

    /** What an account's id looks like. */
    private const string ACCOUNT_ID = '/^[A-Za-z0-9_-]{4,100}$/';

    /**
     * @param  ?string  $secretKey  The account's secret key, of a key's form.
     * @param  ?string  $publicKey  The account's public key, of a key's form.
     * @param  ?string  $accountId  The card account a charge goes to; null for the account's primary one.
     * @param  list<string>  $unreadable  The settings that are set and not of their form.
     */
    private function __construct(
        #[\SensitiveParameter] public ?string $secretKey,
        public ?string $publicKey,
        public ?string $accountId,
        public array $unreadable,
    ) {}

    /**
     * Read the settings as saved.
     *
     * @param  ProviderSettings  $settings  The provider's settings.
     */
    public static function read(ProviderSettings $settings): self
    {
        $unreadable = [];
        $read = static function (string $key, string $form) use ($settings, &$unreadable): ?string {
            $value = trim((string) $settings->text($key));
            if ($value === '') {
                return null;
            }
            if (preg_match($form, $value) !== 1) {
                $unreadable[] = $key;

                return null;
            }

            return $value;
        };
        $secretKey = $read('secretKey', self::KEY);
        $publicKey = $read('publicKey', self::KEY);
        $accountId = $read('accountId', self::ACCOUNT_ID);

        return new self($secretKey, $publicKey, $accountId, $unreadable);
    }

    /**
     * Why the gateway cannot be called with these settings, or null when it can.
     */
    public function callRefusal(): ?Refusal
    {
        if (in_array('secretKey', $this->unreadable, true)) {
            return self::refused('The payment gateway\'s secret key is not of the form the gateway gives.');
        }
        if ($this->secretKey === null) {
            return self::refused('The payment gateway\'s secret key is not set.');
        }
        if (in_array('accountId', $this->unreadable, true)) {
            return self::refused('The card account set for the payment gateway is not an account\'s id.');
        }

        return null;
    }

    /**
     * Why a checkout cannot be shown with these settings, or null when it can.
     */
    public function checkoutRefusal(): ?Refusal
    {
        $call = $this->callRefusal();
        if ($call !== null) {
            return $call;
        }

        return $this->publicKey === null
            ? self::refused(in_array('publicKey', $this->unreadable, true) ? 'The payment gateway\'s public key is not of the form the gateway gives.' : 'The payment gateway\'s public key is not set, so its card fields cannot be shown.')
            : null;
    }

    /**
     * The settings with the secret key hidden, for a dump.
     *
     * @return array<string, string|list<string>|null>
     */
    public function __debugInfo(): array
    {
        return ['secretKey' => $this->secretKey === null ? null : '(hidden)', 'publicKey' => $this->publicKey, 'accountId' => $this->accountId, 'unreadable' => $this->unreadable];
    }

    /**
     * A refusal for settings that are not right.
     *
     * @param  string  $message  Which setting, never its value.
     */
    private static function refused(string $message): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $message, 'The payment provider\'s settings are not complete or not of their form.');
    }
}

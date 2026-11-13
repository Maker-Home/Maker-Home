<?php

declare(strict_types=1);

namespace Providers\SesEmail;

use App\Contracts\Capabilities\ProviderSettings;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The provider's settings as saved, read and checked once for each call (docs/design.md INT-6): where
 * and as whom it sends, and which topic and certificate its notices must come from. Nothing here comes
 * from Laravel's configuration or the environment.
 *
 * A setting that is not set, or is not of the form Amazon gives it, is a refusal that names the setting
 * and never its value. The secret access key is never shown in a dump.
 */
final readonly class SesSettings
{
    /** What a region's name looks like, such as us-east-1 or ap-southeast-2. */
    private const string REGION = '/^[a-z]{2}(-[a-z]+)+-\d{1,2}$/';

    /** What a topic's ARN looks like: arn:aws:sns:<region>:<account>:<name>. */
    private const string TOPIC_ARN = '/^arn:aws(-[a-z]+)*:sns:[a-z]{2}(-[a-z]+)+-\d{1,2}:\d{12}:[A-Za-z0-9_-]{1,256}(\.fifo)?$/';

    /**
     * @param  ?string  $region  The region the identity is in.
     * @param  ?string  $accessKeyId  The IAM user's access key id.
     * @param  ?string  $secretAccessKey  Its secret access key.
     * @param  ?string  $fromAddress  The address messages come from.
     * @param  ?string  $configurationSet  The configuration set messages are sent with.
     * @param  ?string  $topicArn  The topic notices must come from.
     * @param  ?string  $signingCertificateAddress  The one certificate address fetched.
     */
    private function __construct(
        public ?string $region,
        public ?string $accessKeyId,
        #[\SensitiveParameter] public ?string $secretAccessKey,
        public ?string $fromAddress,
        public ?string $configurationSet,
        public ?string $topicArn,
        public ?string $signingCertificateAddress,
    ) {}

    /**
     * Read the settings as saved.
     *
     * @param  ProviderSettings  $settings  The provider's settings.
     */
    public static function read(ProviderSettings $settings): self
    {
        return new self(
            self::filled($settings->text('region')),
            self::filled($settings->text('accessKeyId')),
            self::filled($settings->text('secretAccessKey')),
            self::filled($settings->text('fromAddress')),
            self::filled($settings->text('configurationSet')),
            self::filled($settings->text('topicArn')),
            self::filled($settings->text('signingCertificateAddress')),
        );
    }

    /**
     * Why Amazon cannot be called with these settings, or null when it can: a region of Amazon's form
     * and both halves of the key. Without the key nothing is sent, so the kit never looks for
     * credentials of its own in the environment or on the host.
     */
    public function callRefusal(): ?Refusal
    {
        if ($this->region === null || preg_match(self::REGION, $this->region) !== 1) {
            return self::unset('region', 'The region is not set, or is not a region\'s name such as us-east-1.');
        }
        if ($this->accessKeyId === null || $this->secretAccessKey === null) {
            return self::unset('accessKeyId', 'The access key id and the secret access key are not both set.');
        }

        return null;
    }

    /**
     * Why nothing can be sent with these settings, or null when it can: a call is possible and the
     * address messages come from is set.
     */
    public function sendingRefusal(): ?Refusal
    {
        $call = $this->callRefusal();
        if ($call !== null) {
            return $call;
        }

        return $this->fromAddress === null ? self::unset('fromAddress', 'The address messages come from is not set.') : null;
    }

    /**
     * Why no notice can be proven with these settings, or null when one can: the topic and the
     * certificate's address are set, the topic of Amazon's form.
     */
    public function noticeRefusal(): ?string
    {
        if ($this->topicArn === null || preg_match(self::TOPIC_ARN, $this->topicArn) !== 1) {
            return 'The topic is not set in the provider\'s settings, or is not a topic\'s ARN.';
        }

        return $this->signingCertificateAddress === null ? 'The signing certificate\'s address is not set in the provider\'s settings.' : null;
    }

    /**
     * The settings without the secret, for a dump.
     *
     * @return array<string, ?string>
     */
    public function __debugInfo(): array
    {
        return ['region' => $this->region, 'fromAddress' => $this->fromAddress, 'configurationSet' => $this->configurationSet, 'topicArn' => $this->topicArn];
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

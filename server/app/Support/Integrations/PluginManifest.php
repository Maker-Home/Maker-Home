<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Contracts\Capabilities\AccessRule;
use App\Contracts\Capabilities\PaymentCheckoutHosts;
use App\Contracts\Capabilities\PluginAbility;
use App\Contracts\Capabilities\PluginNonsense;
use App\Enums\Catalogue\HookName;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\ChoiceMapEntries;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentPresentationType;
use App\Enums\Integrations\PluginOwnAbility;
use App\Enums\Integrations\PluginSettingType;
use App\Enums\Integrations\WebhookReceiverAbility;

/**
 * A plugin's manifest, `manifest.json` in its folder (INT-2, INT-4, INT-6, INT-9,
 * INT-12): what the plugin is and needs, as data the core reads without running the plugin.
 *
 *     {
 *       "name": "<the folder's name>",
 *       "version": "<the plugin's own version>",
 *       "capability": "messageTransportInterface",
 *       "contractVersion": "2",
 *       "class": "Plugins\\<Name>\\<Class>",
 *       "abilities": ["carriesEmail"],
 *       "settings": [{"key": "apiKey", "type": "text", "secret": true, "needed": true, "description": "..."}],
 *       "leastAuthority": "A key that can only send.",
 *       "services": ["Psr\\Clock\\ClockInterface"],
 *       "webhook": {"contractVersion": "1", "headers": ["x-event-type"], "resendDays": 3},
 *       "listensTo": [],
 *       "local": false,
 *       "devModeSetting": null,
 *       "devModeReadsOnly": false,
 *       "devModeCredentials": null
 *     }
 *
 * Reading refuses a manifest whose fields are missing or of the wrong type, whose name is not its folder's,
 * whose capability, ability, setting type or hook is not one there is, or whose settings repeat a key; one
 * with a secret setting that states no least authority (INT-6); one that keeps a header that carries a
 * credential; and one that listens to hooks, since nothing hands a hook to a plugin. Whether its versions,
 * its class and its services fit is a separate question the registry asks (SEC-25, INT-12), so a plugin
 * built for another version is listed and refused, never hidden. A setting marked `needed`, false when it
 * is left out, must be set before the plugin is put in use. A payment plugin's manifest also says how its
 * checkout is shown (PAY-2, SEC-18): `presents`, `fields` or `redirect`; for fields, `checkoutScript`, the
 * file name of its own small script in its folder, which the frontend serves from its own origin, and the
 * outside hosts a checkout page must allow for it, by directive (`scriptHosts`, `frameHosts`,
 * `connectHosts`, `imageHosts`, `styleHosts`, `fontHosts`), each a list of host names; for a redirect, no
 * script and none of those, and in `redirectHosts` the hosts of the pages it may send the payer to, at
 * least one, since a redirect to any other host is nonsense. No other capability names any of these. A
 * payment plugin that declares `reportsSubscriptions` also gives `cancelUrl`, the https address of the
 * company's own page where a payer cancels such a subscription, and `cancelInstructions`, the steps in
 * plain words, since the core names no company (PAY-59, P3); reading refuses such a plugin that gives
 * either not, or not of its shape, and any other plugin that gives either. A plugin that declares
 * {@see PluginOwnAbility::AddsAccessRule} gives the version of the {@see AccessRule} contract it implements
 * beside it, `"accessRuleVersion": "2"`, and reading refuses one that gives either without the other
 * (INT-10, INT-12); such a plugin may leave `capability` out, and `contractVersion` with it, when it brings
 * only its rule, and every other plugin names a capability and its version. `webhook` is null or left out
 * for a plugin that receives no calls; its `headers` name the headers the plugin needs of a call after
 * the door, kept with the stored call, and its `resendDays`, a whole number from 1 to
 * {@see RESEND_DAYS_MOST}, the longest its sender may send a call again, which the sender's id of a stored
 * call outlives. `abilities` may hold those of its capability, those any plugin may declare
 * ({@see PluginOwnAbility}) and, for one that receives calls, those of the webhook receiver. `services`
 * names each core service the plugin's classes take besides their context (SEC-25, INT-6): the registry
 * compares it with what their constructors ask for and with the services a plugin may take at all.
 * `local`, false when it is left out, says the plugin reaches nothing beyond this machine whatever library
 * it uses, so it may run on a developer's machine (OPS-6); review checks the claim, and the registry still
 * holds one that names a way out. A plugin's dev mode (OPS-6) is given one of three ways, and a manifest
 * names a dev mode setting or dev mode credentials, never both: `devModeSetting` names the key of one of
 * its own yes-or-no settings, the one that, on, confines every call to its outside company's test account,
 * such as a payment company's sandbox, which a development site forces on and a production site's admin
 * switches as any other setting ({@see InstalledPlugin::$devModeValue}); `devModeReadsOnly`, false when
 * it is left out, says instead that its dev mode is reading alone, so a development site uses it as it is
 * and a write it could make in production, as an import source's of its roll, is refused there before it
 * is asked (MIG-42), which only a plugin whose type of work writes nothing outside production may say
 * ({@see Capability::onlyReads()}); `devModeCredentials` is the words that say which credentials a
 * development site is to give a plugin whose company marks no account as a test one, and nothing checks
 * them. Whether the dev mode setting names a yes-or-no setting of its own, and whether reading alone fits
 * the capability, are questions the registry asks.
 */
final readonly class PluginManifest
{
    /**
     * The fields a manifest may give, each with what it holds and whether every manifest gives it, as the
     * plugin interfaces publish them (INT-19). {@see read()} reads these and no others.
     *
     * @var array<string, array{required: bool, summary: string}>
     */
    public const array FIELDS = [
        'name' => ['required' => true, 'summary' => 'The plugin\'s name, which is its folder\'s.'],
        'version' => ['required' => true, 'summary' => 'The plugin\'s own version.'],
        'capability' => ['required' => false, 'summary' => 'The key of the capability it implements. Left out only by a plugin that brings an access rule alone.'],
        'contractVersion' => ['required' => false, 'summary' => 'The version of that capability\'s interface it was built for, given with the capability and never without it.'],
        'class' => ['required' => true, 'summary' => 'Its main class, which implements the capability\'s interface, by its fully qualified name.'],
        'abilities' => ['required' => false, 'summary' => 'The optional abilities it declares: those of its capability, those any plugin may declare and, for one that receives calls, those of the receiver. None where it is left out.'],
        'settings' => ['required' => false, 'summary' => 'The settings and secrets it needs, each with its key, its type, whether it is a secret, whether it must be set before the plugin is used, its description and, for a plain setting that is not a secret, the default the core hands the plugin where nothing is saved.'],
        'leastAuthority' => ['required' => false, 'summary' => 'The least authority its key needs at the outside system, which a plugin that takes a secret states.'],
        'services' => ['required' => false, 'summary' => 'The core services its classes take beside their context, each from the fixed list of services a manifest may name.'],
        'webhook' => ['required' => false, 'summary' => 'For a plugin that receives calls: the receiver\'s version it was built for as contractVersion, the headers of a call it needs after the door as headers, and as resendDays the longest, in whole days, its sender may send a call again. Left out or null for a plugin that receives none.'],
        'listensTo' => ['required' => false, 'summary' => 'The hooks it listens to. A manifest that names one is refused, since nothing yet hands a hook to a plugin.'],
        'local' => ['required' => false, 'summary' => 'Whether it reaches nothing beyond this machine, so that it may run on a developer\'s machine. False where it is left out.'],
        'presents' => ['required' => false, 'summary' => 'For a payment plugin: how its checkout is shown, fields or redirect.'],
        'checkoutScript' => ['required' => false, 'summary' => 'For a payment plugin that shows fields: the file name, in its folder, of its own small script for them.'],
        'scriptHosts' => ['required' => false, 'summary' => 'For a payment plugin that shows fields: the outside hosts a checkout page must allow scripts from.'],
        'frameHosts' => ['required' => false, 'summary' => 'For a payment plugin that shows fields: the outside hosts a checkout page must allow frames from.'],
        'connectHosts' => ['required' => false, 'summary' => 'For a payment plugin that shows fields: the outside hosts a checkout page must allow connections to.'],
        'imageHosts' => ['required' => false, 'summary' => 'For a payment plugin that shows fields: the outside hosts a checkout page must allow images from.'],
        'styleHosts' => ['required' => false, 'summary' => 'For a payment plugin that shows fields: the outside hosts a checkout page must allow styles from.'],
        'fontHosts' => ['required' => false, 'summary' => 'For a payment plugin that shows fields: the outside hosts a checkout page must allow fonts from.'],
        'redirectHosts' => ['required' => false, 'summary' => 'For a payment plugin that sends the payer away: the hosts of the pages it may send them to, at least one.'],
        'devModeSetting' => ['required' => false, 'summary' => 'The key of its own yes-or-no setting that confines every call to its outside company\'s test account, which a development site forces on. Null where it has none.'],
        'devModeReadsOnly' => ['required' => false, 'summary' => 'Whether its dev mode is reading alone, for a capability that writes nothing outside production. False where it is left out.'],
        'devModeCredentials' => ['required' => false, 'summary' => 'The words that say which credentials a development site is to give it, for a plugin whose company marks no account as a test one. Never given with devModeSetting.'],
        'cancelUrl' => ['required' => false, 'summary' => 'For a payment plugin that reports the subscriptions its company runs itself: the https address of the company\'s page where a payer cancels one.'],
        'cancelInstructions' => ['required' => false, 'summary' => 'For a payment plugin that reports the subscriptions its company runs itself: the steps on that page, in plain words.'],
        'accessRuleVersion' => ['required' => false, 'summary' => 'For a plugin that declares addsAccessRule: the version of the access rule\'s interface it was built for, given with that ability and never without it.'],
    ];

    /** The headers a manifest may never keep, since each carries a credential of its own. */
    private const array CREDENTIAL_HEADERS = ['authorization', 'proxy-authorization', 'cookie', 'mh-integration-key', 'mh-caller-key'];

    /** The first part of the action of each call to an access rule, and to a plugin that brings only one. */
    public const string ACCESS_RULE_ACTIONS = 'accessRule';

    /** The most days a manifest may say its sender sends a call again. */
    public const int RESEND_DAYS_MOST = 365;

    /**
     * @param  string  $name  The plugin's name, which is its folder's.
     * @param  string  $version  Its own version.
     * @param  ?Capability  $capability  The capability it implements; null for a plugin that brings only an access rule.
     * @param  ?string  $contractVersion  The version of that capability's contract it implements; null where it names no capability.
     * @param  string  $class  Its class, which implements the contract.
     * @param  list<PluginAbility>  $abilities  The optional abilities it declares.
     * @param  list<ManifestSetting>  $settings  The settings and secrets it needs.
     * @param  ?string  $leastAuthority  The least authority its key needs at the outside system.
     * @param  ?string  $webhookContractVersion  The webhook receiver contract's version it implements;
     *                                           null when it receives no calls.
     * @param  list<HookName>  $listensTo  The hooks it listens to.
     * @param  list<string>  $services  The core services its classes take besides their context, by class or PHP interface name.
     * @param  list<string>  $webhookHeaders  The headers of a call it needs after the door, by lower-case name.
     * @param  bool  $local  Whether it declares that it reaches nothing beyond this machine.
     * @param  ?PaymentPresentationType  $presents  How a payment plugin's checkout is shown; null for any other.
     * @param  ?string  $checkoutScript  The file name, in its folder, of a payment plugin's own script for its fields.
     * @param  PaymentCheckoutHosts  $checkoutHosts  The outside hosts a checkout page must allow for it.
     * @param  list<string>  $redirectHosts  The hosts of the pages a payment plugin that sends the payer away may send them to.
     * @param  ?int  $webhookResendDays  The longest, in days, its sender may send a call again; null where it says none.
     * @param  ?string  $devModeSetting  The key of the setting that confines it to its company's test account; null where it has none.
     * @param  bool  $devModeReadsOnly  Whether it says its dev mode is reading alone, as it is.
     * @param  ?string  $devModeCredentials  The words that say which credentials a development site is to give it; null where it has none.
     * @param  ?string  $cancelUrl  The https address of the payment company's page where a payer cancels a subscription it runs itself; null for a plugin that reports none.
     * @param  ?string  $cancelInstructions  The steps there, in plain words; null for a plugin that reports none.
     * @param  ?string  $accessRuleVersion  The version of the access rule contract it implements; null for a plugin that brings no access rule.
     */
    public function __construct(
        public string $name,
        public string $version,
        public ?Capability $capability,
        public ?string $contractVersion,
        public string $class,
        public array $abilities,
        public array $settings,
        public ?string $leastAuthority,
        public ?string $webhookContractVersion,
        public array $listensTo,
        public array $services = [],
        public array $webhookHeaders = [],
        public bool $local = false,
        public ?PaymentPresentationType $presents = null,
        public ?string $checkoutScript = null,
        public PaymentCheckoutHosts $checkoutHosts = new PaymentCheckoutHosts,
        public array $redirectHosts = [],
        public ?int $webhookResendDays = null,
        public ?string $devModeSetting = null,
        public bool $devModeReadsOnly = false,
        public ?string $devModeCredentials = null,
        public ?string $cancelUrl = null,
        public ?string $cancelInstructions = null,
        public ?string $accessRuleVersion = null,
    ) {}

    /**
     * Read a manifest from its JSON text.
     *
     * @param  string  $json  The text of `manifest.json`.
     * @param  string  $folder  The name of the folder it is in.
     *
     * @throws ManifestRefused When it is not a manifest this registry can read.
     */
    public static function read(string $json, string $folder): self
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ManifestRefused("The manifest of {$folder} is not JSON.");
        }
        if (! is_array($data)) {
            throw new ManifestRefused("The manifest of {$folder} is not a JSON object.");
        }
        $name = self::text($data, 'name', $folder);
        if ($name !== $folder) {
            throw new ManifestRefused("The manifest of {$folder} names another plugin, {$name}.");
        }
        $capability = null;
        if (array_key_exists('capability', $data) && $data['capability'] !== null) {
            $capability = Capability::tryFrom(self::text($data, 'capability', $folder));
            if ($capability === null) {
                throw new ManifestRefused("The manifest of {$folder} names a capability there is not.");
            }
        }
        $webhook = $data['webhook'] ?? null;
        if ($webhook !== null && ! is_array($webhook)) {
            throw new ManifestRefused("The manifest of {$folder} gives its webhook as something other than an object.");
        }
        $webhookVersion = $webhook === null ? null : self::text($webhook, 'contractVersion', $folder);
        $resendDays = $webhook === null ? null : ($webhook['resendDays'] ?? null);
        if ($resendDays !== null && (! is_int($resendDays) || $resendDays < 1 || $resendDays > self::RESEND_DAYS_MOST)) {
            throw new ManifestRefused("The manifest of {$folder} says the days its sender sends a call again as something other than a whole number from 1 to ".self::RESEND_DAYS_MOST.'.');
        }
        $leastAuthority = $data['leastAuthority'] ?? null;
        if ($leastAuthority !== null && ! is_string($leastAuthority)) {
            throw new ManifestRefused("The manifest of {$folder} gives its least authority as something other than text.");
        }
        $settings = self::settings($data['settings'] ?? [], $folder);
        foreach ($settings as $setting) {
            if ($setting->secret && trim((string) $leastAuthority) === '') {
                throw new ManifestRefused("The manifest of {$folder} takes a secret, {$setting->key}, and does not state the least authority its key needs.");
            }
        }
        $local = $data['local'] ?? false;
        if (! is_bool($local)) {
            throw new ManifestRefused("The manifest of {$folder} says whether it is local as something other than true or false.");
        }
        $listensTo = self::hooks($data['listensTo'] ?? [], $folder);
        if ($listensTo !== []) {
            throw new ManifestRefused("The manifest of {$folder} listens to hooks, and nothing yet hands a hook to a plugin.");
        }
        [$presents, $checkoutScript, $checkoutHosts, $redirectHosts] = self::checkout($data, $capability, $folder);
        $devModeSetting = $data['devModeSetting'] ?? null;
        if ($devModeSetting !== null && (! is_string($devModeSetting) || trim($devModeSetting) === '')) {
            throw new ManifestRefused("The manifest of {$folder} names the setting of its dev mode as something other than a setting's key.");
        }
        $devModeCredentials = $data['devModeCredentials'] ?? null;
        if ($devModeCredentials !== null && (! is_string($devModeCredentials) || trim($devModeCredentials) === '')) {
            throw new ManifestRefused("The manifest of {$folder} gives the credentials of its dev mode as something other than words.");
        }
        if ($devModeCredentials !== null && $devModeSetting !== null) {
            throw new ManifestRefused("The manifest of {$folder} names both a dev mode setting and dev mode credentials, and a plugin has one or the other.");
        }
        $devModeReadsOnly = $data['devModeReadsOnly'] ?? false;
        if (! is_bool($devModeReadsOnly)) {
            throw new ManifestRefused("The manifest of {$folder} says whether its dev mode only reads as something other than true or false.");
        }

        $abilities = self::abilities($data['abilities'] ?? [], $capability, $webhookVersion !== null, $folder);
        [$cancelUrl, $cancelInstructions] = self::cancelSteps($data, in_array(PaymentAbility::ReportsSubscriptions, $abilities, true), $folder);
        $accessRuleVersion = self::accessRuleVersion($data, in_array(PluginOwnAbility::AddsAccessRule, $abilities, true), $folder);
        $contractVersion = null;
        if ($capability !== null) {
            $contractVersion = self::text($data, 'contractVersion', $folder);
        } elseif ($accessRuleVersion === null) {
            throw new ManifestRefused("The manifest of {$folder} has no capability.");
        } elseif (($data['contractVersion'] ?? null) !== null) {
            throw new ManifestRefused("The manifest of {$folder} gives a contractVersion and names no capability.");
        }

        return new self(
            $name,
            self::text($data, 'version', $folder),
            $capability,
            $contractVersion,
            self::text($data, 'class', $folder),
            $abilities,
            $settings,
            $leastAuthority,
            $webhookVersion,
            $listensTo,
            self::names($data['services'] ?? [], $folder, 'services'),
            $webhook === null ? [] : self::headers($webhook['headers'] ?? [], $folder),
            $local,
            $presents,
            $checkoutScript,
            $checkoutHosts,
            $redirectHosts,
            $resendDays,
            $devModeSetting,
            $devModeReadsOnly,
            $devModeCredentials,
            $cancelUrl,
            $cancelInstructions,
            $accessRuleVersion,
        );
    }

    /**
     * The version of the access rule contract a plugin that declares it adds an access rule implements.
     *
     * @param  array<array-key, mixed>  $data  The manifest.
     * @param  bool  $addsAccessRule  Whether it declares it adds an access rule.
     * @param  string  $folder  The folder, for the message.
     * @return ?string The version; null for a plugin that brings no access rule.
     *
     * @throws ManifestRefused When a plugin that declares a rule gives no version, or one that declares none gives one.
     */
    private static function accessRuleVersion(array $data, bool $addsAccessRule, string $folder): ?string
    {
        if (! $addsAccessRule) {
            if (($data['accessRuleVersion'] ?? null) !== null) {
                throw new ManifestRefused("The manifest of {$folder} gives an accessRuleVersion, and it does not declare addsAccessRule.");
            }

            return null;
        }

        return self::text($data, 'accessRuleVersion', $folder);
    }

    /**
     * The first part of the action of each call to it, as a fault keeps it (INT-11): its capability's key,
     * or `accessRule` for a plugin that brings only an access rule.
     */
    public function actionPrefix(): string
    {
        return $this->capability === null ? self::ACCESS_RULE_ACTIONS : $this->capability->value;
    }

    /**
     * How a payer cancels at the company a subscription it runs itself, for a plugin that reports them.
     *
     * @param  array<array-key, mixed>  $data  The manifest.
     * @param  bool  $reportsSubscriptions  Whether it declares it reports them.
     * @param  string  $folder  The folder, for the message.
     * @return array{0: ?string, 1: ?string} The address and the steps; both null for a plugin that reports none.
     *
     * @throws ManifestRefused When a plugin that reports them gives either not, or not of its shape, or another gives either.
     */
    private static function cancelSteps(array $data, bool $reportsSubscriptions, string $folder): array
    {
        if (! $reportsSubscriptions) {
            if (array_key_exists('cancelUrl', $data) || array_key_exists('cancelInstructions', $data)) {
                throw new ManifestRefused("The manifest of {$folder} says how a subscription is canceled, and it reports no subscriptions.");
            }

            return [null, null];
        }
        $url = $data['cancelUrl'] ?? null;
        if (! is_string($url) || ! str_starts_with($url, 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new ManifestRefused("The manifest of {$folder} reports subscriptions and gives no https address, cancelUrl, where a payer cancels one.");
        }

        return [$url, self::text($data, 'cancelInstructions', $folder)];
    }

    /**
     * Whether it declares an ability.
     *
     * @param  PluginAbility  $ability  The ability.
     */
    public function declares(PluginAbility $ability): bool
    {
        return in_array($ability, $this->abilities, true);
    }

    /**
     * The setting it declares under a key, if it does.
     *
     * @param  string  $key  The key.
     */
    public function setting(string $key): ?ManifestSetting
    {
        foreach ($this->settings as $setting) {
            if ($setting->key === $key) {
                return $setting;
            }
        }

        return null;
    }

    /**
     * A field that must be text that is not empty.
     *
     * @param  array<array-key, mixed>  $data  The object.
     * @param  string  $field  The field.
     * @param  string  $folder  The folder, for the message.
     *
     * @throws ManifestRefused When it is missing, not text or empty.
     */
    private static function text(array $data, string $field, string $folder): string
    {
        $value = $data[$field] ?? null;
        if (! is_string($value) || trim($value) === '') {
            throw new ManifestRefused("The manifest of {$folder} has no {$field}.");
        }

        return $value;
    }

    /**
     * The abilities, each one the capability's contract, every plugin or the webhook receiver names.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The field as decoded: a list of text.
     * @param  ?Capability  $capability  The capability; null where it names none.
     * @param  bool  $receivesCalls  Whether the plugin receives calls.
     * @param  string  $folder  The folder, for the message.
     * @return list<PluginAbility>
     *
     * @throws ManifestRefused When it is not a list of abilities there are.
     */
    private static function abilities(mixed $value, ?Capability $capability, bool $receivesCalls, string $folder): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new ManifestRefused("The manifest of {$folder} gives its abilities as something other than a list.");
        }
        $known = [...($capability?->abilities() ?? []), ...PluginOwnAbility::cases(), ...($receivesCalls ? WebhookReceiverAbility::cases() : [])];
        $abilities = [];
        foreach ($value as $item) {
            $found = null;
            foreach ($known as $ability) {
                if ($ability->value === $item) {
                    $found = $ability;
                }
            }
            if ($found === null) {
                throw new ManifestRefused("The manifest of {$folder} declares an ability its contracts do not name.");
            }
            if (! in_array($found, $abilities, true)) {
                $abilities[] = $found;
            }
        }

        return $abilities;
    }

    /**
     * The settings, or the fields of a choice map's entry (INT-17).
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The field as decoded: a list of objects.
     * @param  string  $folder  The folder, for the message.
     * @param  bool  $inMap  Whether these are the fields of a choice map's entry, each a choice or a boolean.
     * @return list<ManifestSetting>
     *
     * @throws ManifestRefused When it is not a list of settings with keys of their own.
     */
    private static function settings(mixed $value, string $folder, bool $inMap = false): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new ManifestRefused("The manifest of {$folder} gives its settings as something other than a list.");
        }
        $settings = [];
        $keys = [];
        foreach ($value as $item) {
            if (! is_array($item)) {
                throw new ManifestRefused("The manifest of {$folder} has a setting that is not an object.");
            }
            $key = self::text($item, 'key', $folder);
            if (preg_match('/^[a-z][A-Za-z0-9]{0,63}$/', $key) !== 1 || in_array($key, $keys, true)) {
                throw new ManifestRefused("The manifest of {$folder} has a setting whose key is not lowerCamelCase or is given twice.");
            }
            $type = PluginSettingType::tryFrom(self::text($item, 'type', $folder));
            $secret = $item['secret'] ?? false;
            $description = $item['description'] ?? '';
            $needed = $item['needed'] ?? false;
            if ($type === null || ! is_bool($secret) || ! is_string($description) || ! is_bool($needed)) {
                throw new ManifestRefused("The manifest of {$folder} has a setting, {$key}, of a type there is not.");
            }
            // INT-17: a field of a choice map's entry is a pick or yes or no, and nothing else.
            if ($inMap && $type !== PluginSettingType::Choice && $type !== PluginSettingType::Boolean) {
                throw new ManifestRefused("The manifest of {$folder} has a field, {$key}, of a choice map that is neither a choice nor a boolean.");
            }
            $list = null;
            $entries = null;
            $fields = [];
            if ($type === PluginSettingType::Choice) {
                $list = self::text($item, 'list', $folder);
            }
            if ($type === PluginSettingType::ChoiceMap) {
                $entries = ChoiceMapEntries::tryFrom(self::text($item, 'entries', $folder));
                $fields = self::settings($item['fields'] ?? null, $folder, true);
                if ($entries === null || $fields === []) {
                    throw new ManifestRefused("The manifest of {$folder} has a choice map, {$key}, that names no list of the core or no fields.");
                }
            }
            if ($type->picks() && $secret) {
                throw new ManifestRefused("The manifest of {$folder} marks a pick, {$key}, as a secret.");
            }
            $default = self::settingDefault($item, $key, $type, $secret, $folder);
            $keys[] = $key;
            $settings[] = new ManifestSetting($key, $type, $secret, $description, $needed, $list, $entries, $fields, $default);
        }

        return $settings;
    }

    /**
     * The defaults its settings declare, by key: what the core hands the plugin where nothing is saved (INT-2).
     *
     * @return array<string, string|int|float|bool>
     */
    public function defaults(): array
    {
        $defaults = [];
        foreach ($this->settings as $setting) {
            if ($setting->default !== null) {
                $defaults[$setting->key] = $setting->default;
            }
        }

        return $defaults;
    }

    /**
     * The default a setting declares: a plain value of its type, never on a secret or a pick (INT-2).
     *
     * @param  array<array-key, mixed>  $item  The setting as decoded.
     * @param  string  $key  Its key, for the message.
     * @param  PluginSettingType  $type  Its type.
     * @param  bool  $secret  Whether it is a secret.
     * @param  string  $folder  The folder, for the message.
     *
     * @throws ManifestRefused When it gives a default on a secret or a pick, or one not of its type.
     */
    private static function settingDefault(array $item, string $key, PluginSettingType $type, bool $secret, string $folder): string|int|float|bool|null
    {
        $default = $item['default'] ?? null;
        if ($default === null) {
            return null;
        }
        if ($secret) {
            throw new ManifestRefused("The manifest of {$folder} gives a default to a secret, {$key}.");
        }
        if ($type->picks()) {
            throw new ManifestRefused("The manifest of {$folder} gives a default to a pick, {$key}.");
        }
        if (is_array($default) || ! $type->accepts($default)) {
            throw new ManifestRefused("The manifest of {$folder} gives a setting, {$key}, a default that is not of its type.");
        }

        return $default;
    }

    /**
     * A list of names, each text that is not empty, each once.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The field as decoded: a list of text.
     * @param  string  $folder  The folder, for the message.
     * @param  string  $field  The field, for the message.
     * @return list<string>
     *
     * @throws ManifestRefused When it is not a list of names.
     */
    private static function names(mixed $value, string $folder, string $field): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new ManifestRefused("The manifest of {$folder} gives its {$field} as something other than a list.");
        }
        $names = [];
        foreach ($value as $item) {
            if (! is_string($item) || trim($item) === '') {
                throw new ManifestRefused("The manifest of {$folder} has one of its {$field} that is not a name.");
            }
            if (! in_array($item, $names, true)) {
                $names[] = $item;
            }
        }

        return $names;
    }

    /**
     * The headers a call keeps after the door, by lower-case name; never one that carries a credential.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The field as decoded: a list of header names.
     * @param  string  $folder  The folder, for the message.
     * @return list<string>
     *
     * @throws ManifestRefused When it is not a list of header names, or names a credential's header.
     */
    private static function headers(mixed $value, string $folder): array
    {
        $headers = [];
        foreach (self::names($value, $folder, 'webhook headers') as $name) {
            $name = strtolower($name);
            if (preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $name) !== 1 || in_array($name, self::CREDENTIAL_HEADERS, true)) {
                throw new ManifestRefused("The manifest of {$folder} keeps a header that is not a header's name or that carries a credential.");
            }
            if (! in_array($name, $headers, true)) {
                $headers[] = $name;
            }
        }

        return $headers;
    }

    /**
     * How a payment plugin's checkout is shown: what it presents, its own script and the hosts a page
     * must allow, or the hosts it sends a payer to. Any other capability names none of these.
     *
     * @param  array<array-key, mixed>  $data  The manifest as decoded.
     * @param  ?Capability  $capability  Its capability; null where it names none.
     * @param  string  $folder  The folder, for the message.
     * @return array{0: ?PaymentPresentationType, 1: ?string, 2: PaymentCheckoutHosts, 3: list<string>}
     *
     * @throws ManifestRefused When a payment plugin does not say how it presents, a field is not of its
     *                         shape, or another capability names any of them.
     */
    private static function checkout(array $data, ?Capability $capability, string $folder): array
    {
        $directives = ['scriptHosts', 'frameHosts', 'connectHosts', 'imageHosts', 'styleHosts', 'fontHosts'];
        $named = array_intersect(['presents', 'checkoutScript', 'redirectHosts', ...$directives], array_keys($data));
        if ($capability !== Capability::PaymentInterface) {
            if ($named !== []) {
                throw new ManifestRefused("The manifest of {$folder} says how a checkout is shown, and it is not a payment plugin.");
            }

            return [null, null, new PaymentCheckoutHosts, []];
        }
        $presents = is_string($data['presents'] ?? null) ? PaymentPresentationType::tryFrom($data['presents']) : null;
        if ($presents === null) {
            throw new ManifestRefused("The manifest of {$folder} does not say how its checkout is shown: presents is fields or redirect.");
        }
        $script = $data['checkoutScript'] ?? null;
        $hosts = [];
        foreach ([...$directives, 'redirectHosts'] as $directive) {
            $list = $data[$directive] ?? [];
            if (! is_array($list) || ! array_is_list($list) || array_filter($list, static fn (mixed $host): bool => ! is_string($host)) !== []) {
                throw new ManifestRefused("The manifest of {$folder} gives its {$directive} as something other than a list of host names.");
            }
            /** @var list<string> $list */
            $hosts[$directive] = $list;
        }
        try {
            $checkoutHosts = new PaymentCheckoutHosts($hosts['scriptHosts'], $hosts['frameHosts'], $hosts['connectHosts'], $hosts['imageHosts'], $hosts['styleHosts'], $hosts['fontHosts']);
        } catch (PluginNonsense $nonsense) {
            throw new ManifestRefused("The manifest of {$folder} names a checkout host that is not a host's name: {$nonsense->getMessage()}");
        }
        $redirectHosts = $hosts['redirectHosts'];
        if (count($redirectHosts) > PaymentCheckoutHosts::MAX_PER_DIRECTIVE || array_filter($redirectHosts, static fn (string $host): bool => ! PaymentCheckoutHosts::isHost($host)) !== []) {
            throw new ManifestRefused("The manifest of {$folder} names a redirect host that is not a host's name, or more than ".PaymentCheckoutHosts::MAX_PER_DIRECTIVE.'.');
        }
        if ($presents === PaymentPresentationType::Redirect) {
            if ($script !== null || array_intersect_key($hosts, array_flip($directives)) !== array_fill_keys($directives, [])) {
                throw new ManifestRefused("The manifest of {$folder} sends the payer away, and so names no checkout script and no host.");
            }
            if ($redirectHosts === []) {
                throw new ManifestRefused("The manifest of {$folder} sends the payer away, and so names the hosts it sends them to, in redirectHosts.");
            }

            return [$presents, null, $checkoutHosts, $redirectHosts];
        }
        if ($redirectHosts !== []) {
            throw new ManifestRefused("The manifest of {$folder} shows fields, and so names no redirect host.");
        }
        if (! is_string($script) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,99}\.js\z/', $script) !== 1) {
            throw new ManifestRefused("The manifest of {$folder} shows fields, and so names its own checkout script, a file name in its folder ending .js.");
        }

        return [$presents, $script, $checkoutHosts, []];
    }

    /**
     * The hooks it listens to.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The field as decoded: a list of hook names.
     * @param  string  $folder  The folder, for the message.
     * @return list<HookName>
     *
     * @throws ManifestRefused When it is not a list of hooks there are.
     */
    private static function hooks(mixed $value, string $folder): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new ManifestRefused("The manifest of {$folder} gives the hooks it listens to as something other than a list.");
        }
        $hooks = [];
        foreach ($value as $item) {
            $hook = is_string($item) ? HookName::tryFrom($item) : null;
            if ($hook === null) {
                throw new ManifestRefused("The manifest of {$folder} listens to a hook there is not.");
            }
            $hooks[] = $hook;
        }

        return $hooks;
    }
}

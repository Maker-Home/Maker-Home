<?php

declare(strict_types=1);

namespace App\Http\Requests\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PermissionListFields;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\IntegrationKeys\AllowedNetworks;
use App\Support\IntegrationKeys\IntegrationKeyFields;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;
use Psr\Clock\ClockInterface;

/**
 * The input of making an integration key (API-22, API-17, PRM-12, INT-14): its name, the
 * permissions it is given from the catalogue, when it stops working, if it should, how often it is
 * expected to call, if it is, the client it serves, for a first-party frontend's key, where it may be
 * used from, and the piece of hardware it is tied to, for a device's key (HW-3, HW-4), with the address to
 * send it to, for a piece whose type says its key is sent. Beyond the rules, an end is still to come, and the ranges are checked as each operation that
 * takes them checks them ({@see AllowedNetworksFields}). Whether the maker may give those permissions, and whether the key may
 * name that client, is the operation's to answer.
 */
#[Describes('When the key ends by itself, where it should: a moment later than now.', field: 'expiresAt', checkedBeyondRules: true)]
#[Describes('The id of the registered client a first-party frontend\'s key serves. Sent exactly when the key is given system.signIn.pass, and refused otherwise; a client that is not registered, or was removed, is refused with unknownReference, and one none of whose return addresses is on a host a frontend can state as its own address (a plain host name or number address) is refused as invalidArgument. Set when the key is made and never changed.', field: 'clientId')]
#[Describes('The id of the piece of hardware the key is tied to, which makes it that device\'s key: the device then calls with it, and what it holds is narrowed by the hardware at each call. Asks access.hardware.edit for that piece. A piece not on record, or retired, is refused with unknownReference, and one that holds a working key with takenByAnother. Kept when the key is replaced. The hardware type\'s preset in x-catalogues.hardwareTypes gives the values a device\'s key is usually made with.', field: 'hardwareId')]
#[Describes(SendToField::WORDS, field: SendToField::FIELD)]
#[Describes(AllowedNetworksFields::WORDS, field: AllowedNetworksFields::FIELD)]
#[Describes(AllowedNetworksFields::BUILDING_WORDS, field: AllowedNetworksFields::FIELD.'.buildingNetwork')]
#[Describes(AllowedNetworksFields::RANGES_WORDS, field: AllowedNetworksFields::FIELD.'.ranges', checkedBeyondRules: true)]
#[Example(['name' => 'Frontend key', 'permissions' => ['system.callerAddress.state']])]
#[Describes('What the key is called.', field: 'name')]
#[Describes('The permissions it is given, each once: only those the caller holds.', field: 'permissions')]
#[Describes('Its pace: how often, in seconds, the key is expected to call. Left out for no pace.', field: 'heartbeatIntervalSeconds')]
final class MakeIntegrationKeyRequest extends ApiRequest
{
    /** The shape of a client's public id. */
    private const string CLIENT_ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /** The shape of a piece of hardware's public id. */
    private const string HARDWARE_ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:'.IntegrationKeyFields::NAME_LENGTH],
            'permissions' => ['required', 'list', 'min:1', 'max:'.IntegrationKeyFields::MOST_PERMISSIONS],
            'permissions.*' => PermissionListFields::itemRules(),
            'expiresAt' => ['sometimes', 'nullable', 'string', 'date_format:'.IntegrationKeyFields::MOMENT_FORMATS],
            'heartbeatIntervalSeconds' => ['sometimes', 'nullable', 'integer:strict', 'min:'.IntegrationKeyFields::FEWEST_EXPECTED_SECONDS, 'max:'.IntegrationKeyFields::MOST_EXPECTED_SECONDS],
            'clientId' => ['sometimes', 'string', self::CLIENT_ID_PATTERN],
            'hardwareId' => ['sometimes', 'string', self::HARDWARE_ID_PATTERN],
            SendToField::FIELD => SendToField::rules(),
            ...AllowedNetworksFields::rules(AllowedNetworksFields::FIELD.'.'),
        ];
    }

    /**
     * The checks the rules cannot state.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(ClockInterface $clock): array
    {
        return ['expiresAt' => function (Validator $validator) use ($clock): void {
            $expiresAt = $this->input('expiresAt');
            if ($validator->errors()->isEmpty() && is_string($expiresAt) && CarbonImmutable::parse($expiresAt)->lessThanOrEqualTo($clock->now())) {
                $validator->errors()->add('expiresAt', 'The end time must be in the future.');
            }
        }, ...AllowedNetworksFields::after($this, AllowedNetworksFields::FIELD.'.')];
    }

    /**
     * Its name, as sent.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }

    /**
     * What it is given, each once, in the order sent.
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        $sent = $this->validated('permissions');

        return is_array($sent) ? IntegrationKeyFields::permissionsOf($sent) : [];
    }

    /**
     * When it stops working; null for no end.
     */
    public function expiresAt(): ?\DateTimeImmutable
    {
        $expiresAt = $this->validated('expiresAt');

        return is_string($expiresAt) ? CarbonImmutable::parse($expiresAt)->utc()->toDateTimeImmutable() : null;
    }

    /**
     * How often it is expected to call at least; null for no expectation.
     */
    public function heartbeatIntervalSeconds(): ?int
    {
        $seconds = $this->validated('heartbeatIntervalSeconds');

        return is_int($seconds) ? $seconds : null;
    }

    /**
     * Where it may be used from; null for anywhere, where none was sent or null was.
     */
    public function allowedNetworks(): ?AllowedNetworks
    {
        return AllowedNetworksFields::of($this, AllowedNetworksFields::FIELD.'.');
    }

    /**
     * The public id of the piece of hardware the key is tied to; null where none was sent.
     */
    public function hardwareId(): ?string
    {
        $hardwareId = $this->validated('hardwareId');

        return is_string($hardwareId) ? $hardwareId : null;
    }

    /**
     * What a person is told for an address that is not one.
     *
     * @return array<string, string>
     */
    #[\Override]
    public function messages(): array
    {
        return [...parent::messages(), ...SendToField::messages()];
    }

    /**
     * The address to send the key to, an IPv4 address; null where none was sent.
     */
    public function sendTo(): ?string
    {
        return SendToField::of($this);
    }

    /**
     * The public id of the client the key serves; null where none was sent.
     */
    public function clientId(): ?string
    {
        $clientId = $this->validated('clientId');

        return is_string($clientId) ? $clientId : null;
    }
}

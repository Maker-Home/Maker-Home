<?php

declare(strict_types=1);

namespace App\Http\Requests\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\IntegrationKeys\AllowedNetworks;
use App\Support\IntegrationKeys\IntegrationKeyFields;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Psr\Clock\ClockInterface;

/**
 * The input of making an integration key (docs/design.md API-22, API-17, PRM-12, INT-14): its name, the
 * permissions it is given from the catalogue, when it stops working, if it should, how often it is
 * expected to call, if it is, the client it serves, for a first-party frontend's key, and where it may be
 * used from. Beyond the rules, an end is still to come, and the ranges are checked as each operation that
 * takes them checks them ({@see AllowedNetworksFields}). Whether the maker may give those permissions, and whether the key may
 * name that client, is the operation's to answer.
 */
#[Describes('When the key ends by itself, where it should: a moment later than now.', field: 'expiresAt', checkedBeyondRules: true)]
#[Describes('The id of the registered client a first-party frontend\'s key serves. Sent exactly when the key is given system.signIn.pass, and refused otherwise; a client that is not registered, or was removed, is refused with unknownReference, and one none of whose return addresses is on a host a frontend can state as its own address (a plain host name or number address) is refused as malformed. Set when the key is made and never changed.', field: 'clientId')]
#[Describes(AllowedNetworksFields::WORDS, field: AllowedNetworksFields::FIELD)]
#[Describes(AllowedNetworksFields::BUILDING_WORDS, field: AllowedNetworksFields::FIELD.'.buildingNetwork')]
#[Describes(AllowedNetworksFields::RANGES_WORDS, field: AllowedNetworksFields::FIELD.'.ranges', checkedBeyondRules: true)]
#[Example(['name' => 'Frontend key', 'permissions' => ['system.callerAddress.state']])]
final class MakeIntegrationKeyRequest extends ApiRequest
{
    /** The shape of a client's public id. */
    private const string CLIENT_ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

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
            'permissions.*' => [Rule::enum(Permission::class)],
            'expiresAt' => ['sometimes', 'nullable', 'string', 'date_format:'.IntegrationKeyFields::MOMENT_FORMATS],
            'heartbeatIntervalSeconds' => ['sometimes', 'nullable', 'integer:strict', 'min:'.IntegrationKeyFields::FEWEST_EXPECTED_SECONDS, 'max:'.IntegrationKeyFields::MOST_EXPECTED_SECONDS],
            'clientId' => ['sometimes', 'string', self::CLIENT_ID_PATTERN],
            ...AllowedNetworksFields::rules(AllowedNetworksFields::FIELD.'.'),
        ];
    }

    /**
     * The checks the rules cannot state.
     *
     * @param  ClockInterface  $clock  The time now.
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
     * The public id of the client the key serves; null where none was sent.
     */
    public function clientId(): ?string
    {
        $clientId = $this->validated('clientId');

        return is_string($clientId) ? $clientId : null;
    }
}

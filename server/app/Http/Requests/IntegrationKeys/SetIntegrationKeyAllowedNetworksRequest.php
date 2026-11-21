<?php

declare(strict_types=1);

namespace App\Http\Requests\IntegrationKeys;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\IntegrationKeys\AllowedNetworks;
use Illuminate\Validation\Validator;

/**
 * The input of setting where an integration key may be used from (docs/design.md API-22, SEC-60): the
 * building's network by reference and ranges of the key's own, sent whole, in the shape making a key
 * takes ({@see AllowedNetworksFields}).
 */
#[Describes('Where the key may be used from, sent whole: the building network, ranges of its own, or both. It replaces what was set. A call from anywhere else is refused with addressNotAllowed. It limits nothing the key may do.')]
#[Describes(AllowedNetworksFields::BUILDING_WORDS, field: 'buildingNetwork')]
#[Describes(AllowedNetworksFields::RANGES_WORDS, field: 'ranges', checkedBeyondRules: true)]
#[Example(['buildingNetwork' => false, 'ranges' => ['203.0.113.7', '2001:db8::/32']])]
final class SetIntegrationKeyAllowedNetworksRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return AllowedNetworksFields::rules('');
    }

    /**
     * The checks the rules cannot state.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return AllowedNetworksFields::after($this, '');
    }

    /**
     * Where it may be used from, as sent.
     *
     * @throws \LogicException When the request was not validated whole, which the layer never lets through.
     */
    public function allowedNetworks(): AllowedNetworks
    {
        return AllowedNetworksFields::of($this, '') ?? throw new \LogicException('A setting of a key\'s networks is sent whole.');
    }
}

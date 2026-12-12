<?php

declare(strict_types=1);

namespace App\Http\Requests\BlockedAddresses;

use App\Http\Requests\ApiRequest;
use App\Support\Api\AddressDetails;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\RateLimits\IpAddress;
use App\Support\RateLimits\IpRange;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;
use Psr\Clock\ClockInterface;

/**
 * The input of blocking an address or a range (docs/design.md SEC-7, SEC-63): the range, the reason,
 * when it lifts by itself, if it should, and whether a block of the caller's own address is meant.
 *
 * Beyond the rules, the range must be an address or a CIDR range, and an end must be still to come.
 * Whether the range holds the caller's own address is a fact for the operation to answer, with
 * `ownAddress` unless the caller confirms it: the input is well formed either way.
 */
#[Describes('An address, or a range in CIDR form.', field: 'range', checkedBeyondRules: true)]
#[Describes('When the block lifts by itself, where it should: a moment later than now.', field: 'endsAt', checkedBeyondRules: true)]
#[Describes('True to block a range that holds the caller\'s own address.', field: 'confirmOwnAddress')]
#[Example(['range' => '203.0.113.0/24', 'reason' => 'A burst of refused sign-ins.'])]
final class BlockAddressRequest extends ApiRequest
{
    /**
     * The formats an end is accepted in: ISO 8601 with an offset or `Z`, with no fraction of a second, with
     * milliseconds or with microseconds. Laravel's rule passes a value only when it formats back to the same
     * text, so each form is named: `p` writes `Z` for UTC, where `P` writes `+00:00`.
     */
    private const string MOMENT_FORMATS = 'Y-m-d\TH:i:sP,Y-m-d\TH:i:sp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.vp,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s.up';

    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'range' => ['required', 'string', 'min:2', 'max:49'],
            'reason' => ['required', 'string', 'min:1', 'max:500'],
            'endsAt' => ['sometimes', 'nullable', 'string', 'date_format:'.self::MOMENT_FORMATS],
            'confirmOwnAddress' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * The checks the rules cannot state.
     *
     * @param  ClockInterface  $clock  The time now.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail, in the order they are made.
     */
    public function after(ClockInterface $clock): array
    {
        return [
            'range' => function (Validator $validator): void {
                if ($validator->errors()->isEmpty() && IpRange::parse((string) $this->input('range')) === null) {
                    $validator->errors()->add('range', 'This is not an address or a range in CIDR form.');
                }
            },
            'endsAt' => function (Validator $validator) use ($clock): void {
                $endsAt = $this->input('endsAt');
                if ($validator->errors()->isEmpty() && is_string($endsAt) && CarbonImmutable::parse($endsAt)->lessThanOrEqualTo($clock->now())) {
                    $validator->errors()->add('endsAt', 'The end time must be in the future.');
                }
            },
        ];
    }

    /**
     * The range to block.
     *
     * @throws \LogicException When it is asked for before the input was checked.
     */
    public function range(): IpRange
    {
        $range = IpRange::parse((string) $this->validated('range'));
        if ($range === null) {
            throw new \LogicException('The range is read once the input has been checked.');
        }

        return $range;
    }

    /**
     * Why, as the person wrote it.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }

    /**
     * When the block lifts by itself; null to hold until it is lifted.
     */
    public function endsAt(): ?\DateTimeImmutable
    {
        $endsAt = $this->validated('endsAt');

        return is_string($endsAt) ? CarbonImmutable::parse($endsAt)->utc()->toDateTimeImmutable() : null;
    }

    /**
     * Whether the caller said a block of their own address is meant.
     */
    public function confirmsOwnAddress(): bool
    {
        return $this->validated('confirmOwnAddress', false) === true;
    }

    /**
     * Whether the range holds the caller's address now, or the connection's, so that the block would
     * shut the caller out.
     *
     * @param  IpRange  $range  The range.
     */
    public function holdsOwnAddress(IpRange $range): bool
    {
        $details = AddressDetails::of($this);
        foreach ([$details->callerAddress(), $details->connectionAddress] as $text) {
            $address = IpAddress::parse($text);
            if ($address !== null && $range->contains($address)) {
                return true;
            }
        }

        return false;
    }
}

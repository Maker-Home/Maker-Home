<?php

declare(strict_types=1);

namespace App\Http\Requests\Broadcasts;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Carbon\CarbonImmutable;

/**
 * The input of setting a broadcast's send (docs/design.md MSG-4): when it is to start, or now.
 */
#[Describes('When the send is to start; null to start it now. A time that has passed is refused.', field: 'sendAt')]
#[Example(['sendAt' => null])]
final class SendBroadcastRequest extends ApiRequest
{
    /** The forms a moment is written in. */
    private const string MOMENT_FORMATS = 'Y-m-d\TH:i:sP,Y-m-d\TH:i:sp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.vp,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s.up';

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'sendAt' => ['present', 'nullable', 'string', 'date_format:'.self::MOMENT_FORMATS],
        ];
    }

    /**
     * When it is to start; null for now.
     */
    public function sendAt(): ?CarbonImmutable
    {
        $sendAt = $this->validated('sendAt');

        return is_string($sendAt) ? CarbonImmutable::parse($sendAt)->utc() : null;
    }
}

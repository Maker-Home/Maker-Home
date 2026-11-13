<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\OpaqueBodyRequest;

/**
 * A notice from outside, whose body belongs to whoever sent it.
 */
final class SketchNoticeRequest extends ApiRequest implements OpaqueBodyRequest
{
    /**
     * No field the contract describes.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [];
    }
}

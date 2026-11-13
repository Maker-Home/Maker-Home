<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Enums\Notifications\Channel;
use App\Http\Requests\ApiRequest;
use Illuminate\Validation\Rule;

/**
 * The input of sending an admin a notification as a test (docs/design.md NTF-1): the channel.
 */
final class SendNotificationTestRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['channel' => ['required', Rule::enum(Channel::class)]];
    }

    /**
     * The channel.
     */
    public function channel(): Channel
    {
        return Channel::from((string) $this->validated('channel'));
    }
}

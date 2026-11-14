<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Enums\Notifications\Channel;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;

/**
 * The input of changing what a person chose for one notification (docs/design.md NTF-3): the channels
 * they want it on, in the order they want them tried, or none to switch it off.
 */
#[Describes('The channels the person wants the notification on, in the order they want them tried, each one the notification goes on and each named once; an empty list switches it off, which a notification that cannot be switched off refuses, and text needs the person\'s consent to texts first.', field: 'channels')]
#[Example(['channels' => ['chatDirectMessage', 'email']])]
final class ChangePersonNotificationPreferenceRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'channels' => ['present', 'list', 'max:'.count(Channel::cases())],
            'channels.*' => [Rule::enum(Channel::class)],
        ];
    }

    /**
     * The channels, in the order sent.
     *
     * @return list<Channel>
     */
    public function channels(): array
    {
        $channels = $this->validated('channels');

        return is_array($channels) ? array_values(array_map(static fn (mixed $value): Channel => Channel::from((string) (is_string($value) ? $value : '')), $channels)) : [];
    }
}

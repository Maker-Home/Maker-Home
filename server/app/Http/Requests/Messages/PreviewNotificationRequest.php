<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Enums\Notifications\Channel;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\NamedInput;
use App\Support\Notifications\Wording;
use Illuminate\Validation\Rule;

/**
 * The input of previewing a notification (docs/design.md NTF-1): the channel, and wording not yet saved
 * to preview in place of the saved wording.
 */
#[Describes('Wording not yet saved, to preview in place of the saved wording.', field: 'wording')]
#[NamedInput('wording', 'notificationWordingInput')]
#[Describes('The subject line, on a channel that has one.', field: 'wording.subject')]
final class PreviewNotificationRequest extends ApiRequest
{
    use ReadsWording;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'channel' => ['required', Rule::enum(Channel::class)],
            'wording' => ['sometimes', 'array', 'min:1'],
            ...self::wordingRules('wording', 'required_with:wording'),
        ];
    }

    /**
     * The channel.
     */
    public function channel(): Channel
    {
        return Channel::from((string) $this->validated('channel'));
    }

    /**
     * The wording sent; null to preview the saved wording.
     */
    public function wording(): ?Wording
    {
        $wording = $this->validated('wording');

        return is_array($wording) ? self::wordingOf($wording) : null;
    }
}

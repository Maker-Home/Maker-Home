<?php

declare(strict_types=1);

namespace App\Http\Requests\Broadcasts;

use App\Http\Requests\ApiRequest;
use App\Support\Broadcasts\BroadcastLongVersion;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;

/**
 * The input of previewing a broadcast (MSG-4, NTF-1): unsaved versions, to preview in place of
 * the saved ones; with neither, the broadcast as it is saved.
 */
#[Example(['shortVersion' => ['body' => 'CNC router class every Saturday in May. Sign up on the calendar.']])]
#[NamedInput('longVersion', 'broadcastLongVersionInput')]
#[NamedInput('shortVersion', 'broadcastShortVersionInput')]
#[Describes('A long version not yet saved, to preview in place of the saved one.', field: 'longVersion')]
#[Describes('The subject line, one line that is not blank.', field: 'longVersion.subject')]
#[Describes('The body, plain text.', field: 'longVersion.body')]
#[Describes('A short version not yet saved, to preview in place of the saved one.', field: 'shortVersion')]
#[Describes('The body, plain text.', field: 'shortVersion.body')]
final class PreviewBroadcastRequest extends ApiRequest
{
    use BroadcastFields;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        $rules = self::broadcastRules();

        return [
            'longVersion' => ['sometimes', 'array', 'min:1'],
            'longVersion.subject' => $rules['longVersion.subject'],
            'longVersion.body' => $rules['longVersion.body'],
            'shortVersion' => ['sometimes', 'array', 'min:1'],
            'shortVersion.body' => $rules['shortVersion.body'],
        ];
    }

    /**
     * The long version sent; null to preview the saved one.
     */
    public function longVersion(): ?BroadcastLongVersion
    {
        return $this->longVersionSent();
    }

    /**
     * The short version sent; null to preview the saved one.
     */
    public function shortBody(): ?string
    {
        return $this->shortBodySent();
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Enums\Notifications\WordingVersion;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Notifications\Wording;
use Illuminate\Validation\Rule;

/**
 * The input of previewing a notification (NTF-1): the version, and unsaved wording of that
 * version, to preview in place of the saved wording.
 */
#[Example(['version' => 'long'])]
#[Describes('The version previewed: the long one, which email carries, or the short one, which a chat message carries.', field: 'version')]
#[NamedInput('longVersion', 'notificationLongVersionInput')]
#[NamedInput('shortVersion', 'notificationShortVersionInput')]
#[Describes('A long version not yet saved, to preview in place of the saved one; sent only when the long version is previewed.', field: 'longVersion')]
#[Describes('The subject line, which is not blank.', field: 'longVersion.subject')]
#[Describes('A short version not yet saved, to preview in place of the saved one; sent only when the short version is previewed.', field: 'shortVersion')]
#[Describes('The body an email is made from.', field: 'longVersion.body')]
#[Describes('The body a chat message is made from.', field: 'shortVersion.body')]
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
            'version' => ['required', Rule::enum(WordingVersion::class)],
            ...self::versionRules(WordingVersion::Long),
            ...self::versionRules(WordingVersion::Short),
        ];
    }

    /**
     * The version previewed.
     */
    public function version(): WordingVersion
    {
        return WordingVersion::from((string) $this->validated('version'));
    }

    /**
     * The wording sent, the long first; empty to preview the saved wording.
     *
     * @return list<Wording>
     */
    public function wordings(): array
    {
        return array_values(array_filter(array_map($this->versionSent(...), WordingVersion::cases())));
    }
}

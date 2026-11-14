<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Enums\Notifications\WordingVersion;
use App\Services\Notifications\NotificationWordings;
use App\Support\Notifications\Wording;

/**
 * What a form request of the messages tag reads of a notification's wording (docs/design.md NTF-1,
 * D201): a version of it, sent under the field of that version (`longVersion`, `shortVersion`). The long
 * version is a subject and a body, the short version a body alone, so a subject sent with the short one
 * is a field the request does not declare.
 */
trait ReadsWording
{
    /**
     * The rules of one version sent under its own field, which may be left out.
     *
     * @param  WordingVersion  $version  The version.
     * @return array<string, list<mixed>>
     */
    private static function versionRules(WordingVersion $version): array
    {
        $field = NotificationWordings::fieldOf($version);
        $rules = [$field => ['sometimes', 'array', 'min:1']];
        if ($version->hasSubject()) {
            $rules[$field.'.subject'] = ['required_with:'.$field, 'string', 'min:1', 'max:200'];
        }
        $rules[$field.'.body'] = ['required_with:'.$field, 'string', 'min:1', 'max:20000'];

        return $rules;
    }

    /**
     * The version sent under its field; null when it was left out.
     *
     * @param  WordingVersion  $version  The version.
     */
    private function versionSent(WordingVersion $version): ?Wording
    {
        $sent = $this->validated(NotificationWordings::fieldOf($version));
        if (! is_array($sent)) {
            return null;
        }
        $subject = $sent['subject'] ?? null;

        return new Wording($version, $version->hasSubject() && is_string($subject) ? $subject : null, (string) $sent['body']);
    }
}

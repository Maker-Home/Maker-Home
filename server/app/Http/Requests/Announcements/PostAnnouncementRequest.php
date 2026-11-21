<?php

declare(strict_types=1);

namespace App\Http\Requests\Announcements;

use App\Enums\Blasts\BlastChannel;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Blasts\BlastFields;
use App\Http\Requests\MailingLists\MailingListFields;
use App\Support\Announcements\AnnouncementText;
use App\Support\Announcements\AnnouncementWriting;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Documents\DocumentText;
use App\Support\Documents\PlainDocumentText;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of posting an announcement (docs/design.md MSG-12): its title, its body, and the ticks of where
 * else it goes besides the homes: the website, email and text to the members in good standing, and each
 * shared place a post goes to. A text and a post carry the title and the body together, so where either is
 * ticked the two must fit in one blast's short version.
 */
#[NamedInput('sharedPlaces.*', 'sharedPlaceInput')]
#[Describes('What the announcement says in one line: the subject of its email, and the first line of a text or a post.', field: 'title')]
#[Describes(AnnouncementText::MARKS, field: 'body', checkedBeyondRules: true)]
#[Describes('Whether the visitors\' home shows it too. The homes of everyone signed in show it whatever this says.', field: 'onWebsite')]
#[Describes('The channels it is sent by to the members in good standing, each once: email to every one of them, text to those who agreed to texts. None where it is left out.', field: 'channels')]
#[Describes('The shared places it is posted to, each one its messaging plugin lists now (listSharedPlaces); none where it is left out. A place its plugin does not list, or at no plugin that is on and posts to one, is refused with unknownReference.', field: 'sharedPlaces')]
#[Describes('The message transport that reaches the place.', field: 'sharedPlaces.*.pluginId')]
#[Describes('The transport\'s own name or id for the place.', field: 'sharedPlaces.*.place')]
#[Example(['title' => 'Wood shop closed Saturday', 'body' => 'The floor is being sealed. It opens again on Sunday.', 'onWebsite' => true, 'channels' => ['email']])]
final class PostAnnouncementRequest extends ApiRequest
{
    use BlastFields;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:1', 'max:'.AnnouncementText::TITLE_MAX, PlainDocumentText::title()],
            'body' => ['required', 'string', 'min:1', 'max:'.AnnouncementText::BODY_MAX, PlainDocumentText::body()],
            'onWebsite' => ['required', 'boolean:strict'],
            'channels' => ['sometimes', 'list', 'max:2'],
            'channels.*' => ['distinct', Rule::enum(BlastChannel::class)->only([BlastChannel::Email, BlastChannel::Text])],
            'sharedPlaces' => ['sometimes', 'list', 'max:'.self::MOST_PLACES],
            'sharedPlaces.*' => ['array'],
            'sharedPlaces.*.pluginId' => ['required', 'string', MailingListFields::ID_PATTERN],
            'sharedPlaces.*.place' => ['required', 'string', 'min:1', 'max:200'],
        ];
    }

    /**
     * The check the rules cannot state: where a text or a post is ticked, the title and the body together
     * fit in the short version a text and a post carry.
     *
     * @return array<string, \Closure(Validator): void> The check by the field it can fail.
     */
    public function after(): array
    {
        $input = $this->all();
        $title = $input['title'] ?? null;
        $body = $input['body'] ?? null;
        $channels = is_array($input['channels'] ?? null) ? $input['channels'] : [];
        $short = in_array(BlastChannel::Text->value, $channels, true) || (is_array($input['sharedPlaces'] ?? null) && $input['sharedPlaces'] !== []);

        return [
            'body' => static function (Validator $validator) use ($title, $body, $short): void {
                if ($short && is_string($title) && is_string($body) && mb_strlen(AnnouncementText::short($title, DocumentText::body($body))) > self::SHORT_MAX) {
                    $validator->errors()->add('body', 'A text or a post carries the title and the body together, at most '.self::SHORT_MAX.' characters. Shorten it, or send it by email alone.');
                }
            },
        ];
    }

    /**
     * The announcement asked for, its body with every line ended by a line feed.
     */
    public function writing(): AnnouncementWriting
    {
        return new AnnouncementWriting(
            (string) $this->validated('title'),
            DocumentText::body((string) $this->validated('body')),
            $this->validated('onWebsite') === true,
            $this->channelsSent() ?? [],
            $this->placesSent() ?? [],
        );
    }
}

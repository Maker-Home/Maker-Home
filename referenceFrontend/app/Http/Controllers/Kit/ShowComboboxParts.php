<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Enums\PageReason;
use App\Support\Admin\AnswersWith;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\Combobox;
use App\Support\Search\TypedWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * `GET /components/combobox`, and the same by POST: the kit's combobox (<x-combobox>), in the admin's
 * layout, in each of its states, and the source its live sample asks. The page draws a search of a
 * sample roll that offers its rows as a person types, a value of a form picked with Clear, one drawn
 * disabled with the kit's sentence, the tablet's large one, and the rows in each state: rows with the
 * typed letters marked, no match, more than are drawn and a source that cannot be read. Under the live
 * sample it draws the rows of the words it was asked with, which the sample's script reads by POST as a
 * person types, and which a page read with script off shows under the box. It calls no API and keeps
 * nothing. It is served where the component page is, and nowhere else (routes/web/kit.php).
 */
#[AnswersWith(PageReason::ScriptCall)]
final readonly class ShowComboboxParts
{
    /** @var list<array{string, string, string}> The sample roll: each person's id, name and detail. */
    public const array ROLL = [
        ['samplePersonAdmin', 'Sample Admin', 'admin@example.org'],
        ['samplePersonMembership', 'Sample Membership', 'membership@example.org · Regular'],
        ['samplePersonPerson', 'Sample Person', 'person@example.org · In good standing'],
        ['samplePersonOther', 'Sample Other', 'No membership'],
        ['samplePersonSamara', 'Samara Sample', 'samara@example.org · Lapsed'],
        ['samplePersonFamily', 'Sample Family', 'family@example.org · Family plan'],
        ['samplePersonTeacher', 'Sample Teacher', 'teacher@example.org · Instructor'],
        ['samplePersonGuardian', 'Sample Guardian', 'guardian@example.org'],
        ['samplePersonStudent', 'Sample Student', 'student@example.org · Student plan'],
        ['samplePersonVolunteer', 'Sample Volunteer', 'volunteer@example.org · Regular'],
        ['samplePersonTreasurer', 'Sample Treasurer', 'treasurer@example.org · Regular'],
        ['samplePersonMaker', 'Alex Example', 'alex@example.org · Regular'],
    ];

    /**
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     */
    public function __construct(
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page, with the rows of the words asked.
     *
     * @param  Request  $request  The request, with the words in its query, or in its body for a POST.
     */
    public function __invoke(Request $request): View
    {
        $words = $request->isMethod('POST') ? new TypedWords(trim(FormInput::text($request, TypedWords::FIELD))) : TypedWords::from($request);
        $found = $words->askable() ? self::find($words->text) : null;

        return $this->views->make('kit.combobox', [
            'words' => $words->text,
            'found' => $found === null ? null : array_slice($found, 0, Combobox::ROWS),
            'more' => $found !== null && count($found) > Combobox::ROWS,
            'sam' => array_slice(self::find('sam'), 0, 3),
            'cannotRead' => new ShownRefusal('unavailable', 'The member system did not answer. Try again in a minute.'),
            'source' => $this->urls->route('kit.combobox', [], false),
            'components' => $this->urls->route('kit.components', ['face' => 'admin'], false),
        ]);
    }

    /**
     * The sample people whose name or detail holds every typed word, in no case.
     *
     * @param  string  $words  What was typed.
     * @return list<array{string, string, string}>
     */
    private static function find(string $words): array
    {
        $asked = preg_split('/\s+/u', mb_strtolower($words, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter(self::ROLL, static function (array $one) use ($asked): bool {
            $text = mb_strtolower($one[1].' '.$one[2], 'UTF-8');

            return array_all($asked, static fn (string $word): bool => str_contains($text, $word));
        }));
    }
}

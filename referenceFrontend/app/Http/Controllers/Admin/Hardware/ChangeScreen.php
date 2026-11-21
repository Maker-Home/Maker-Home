<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetHardwareScreenRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\HardwareWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/hardware/{hardwareId}/screen`: change what a piece of hardware shows while it waits
 * (`setHardwareScreen`, docs/design.md R519, INT-14). The form's lines are sent in their order, each
 * line whose name or words were typed, the words as typed; a screen's name left empty with no lines
 * clears it, and the hardware shows its default screen. The form of a type that states its layouts sends
 * the layout chosen and no lines, so no values. Whether the names and words are of the right shape is
 * the API's to say, and its refusal names the field.
 */
final readonly class ChangeScreen
{
    /** The form's name on its page. */
    public const string FORM = 'screen';

    /** The most lines a screen shows. */
    public const int MOST_LINES = 8;

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the form, or on to the Hardware page.
     * @param  UrlGenerator  $urls  The Hardware page and the form's.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Change it.
     *
     * @param  Request  $request  The form: `layout`, and `lineName0` to `lineName7` with `lineText0` to `lineText7`, and the tag it was drawn with.
     * @param  string  $hardwareId  The piece's id.
     */
    public function __invoke(Request $request, string $hardwareId): RedirectResponse
    {
        $values = [];
        for ($line = 0; $line < self::MOST_LINES; $line++) {
            $name = trim(FormInput::text($request, 'lineName'.$line));
            $text = FormInput::text($request, 'lineText'.$line);
            if ($name !== '' || $text !== '') {
                $values[$name] = $text;
            }
        }
        $backTo = $this->urls->route('admin.hardware.screen', ['hardwareId' => $hardwareId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setHardwareScreen', self::FORM, $backTo);
        }
        $set = $this->api->setHardwareScreen($hardwareId, new SetHardwareScreenRequest(trim(FormInput::text($request, 'layout')), $values), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setHardwareScreen', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.hardware.index'), match (true) {
            HardwareWords::layouts($set) !== null => $set->screen->layout === '' ? $set->name.' shows no screen now.' : $set->name.' shows the screen '.HardwareWords::screen($set).' now.',
            $set->screen->layout === '' => $set->name.' shows its default screen now.',
            default => $set->name.' shows the screen '.$set->screen->layout.' now.',
        });
    }
}

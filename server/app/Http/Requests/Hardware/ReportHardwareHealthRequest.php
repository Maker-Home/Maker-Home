<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Http\Requests\ApiRequest;
use App\Services\Hooks\CheckedBuildingHttp;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Hardware\HardwareSetting;
use App\Support\Hardware\ReportedFault;
use App\Support\Hardware\Screen;
use App\Support\Hardware\Showing;
use App\Support\IntegrationKeys\StatedClient;
use Carbon\CarbonImmutable;

/**
 * The input of a piece of hardware's report of its health (docs/design.md HW-15, R520, HW-7): the version it
 * runs, every fault it has now, the port it takes hooks on, as the reference reader sends it, and what it shows, as the
 * reference wall display sends it (HW-14). At most {@see MOST_FAULTS} faults, each a
 * code and a part of at most {@see ReportedFault::NAME_LENGTH} characters, and one line of text of at most
 * {@see ReportedFault::TEXT_LENGTH}.
 */
#[Describes('The report, whole: both fields are sent, and it replaces the last report.')]
#[Describes('The version the hardware runs, as its User-Agent states it. Taken and not kept: the version a piece states is the one its calls\' User-Agent gives.', field: 'version')]
#[Describes('Every fault the hardware has now, at most 16; an empty list says it is well.', field: 'faults')]
#[Describes('What is wrong, a short code of the hardware\'s own: a letter, then letters and digits. The reader\'s are latchFault, inputDown, outputDown, updateFailed and updateWentBack.', field: 'faults.*.code')]
#[Describes('The part it is wrong with: letters, digits, dots, dashes and underscores, beginning with a letter or a digit. A fault of the part update while an order to run a release stands is kept with that order.', field: 'faults.*.part')]
#[Describes('One line that says what is wrong, for a person, with no line break or control character. Words that hold what could be a card number are not kept.', field: 'faults.*.text')]
#[Describes('The port the hardware takes hooks on, from 1024 to 65535, at the address this call comes from; null, or left out, for none, which clears where its hooks go. Hardware that is a browser sends none.', field: 'hookPort')]
#[Describes('What the hardware shows now, as a wall display\'s browser was started on it; null, or left out, where it says nothing. Kept with the report.', field: 'showing')]
#[Describes('The address shown: an absolute http or https address of at most 2,048 characters, with no control character. Words that hold what could be a card number are not kept.', field: 'showing.url')]
#[Describes('When the hardware began to show it.', field: 'showing.since')]
#[Example(['version' => '0.3.0', 'faults' => [['code' => 'updateFailed', 'part' => 'update', 'text' => 'The update to 0.4.0 is refused: its signature does not match']], 'hookPort' => 8437])]
final class ReportHardwareHealthRequest extends ApiRequest
{
    /** The most faults a report holds. */
    public const int MOST_FAULTS = 16;

    /**
     * The fields, both required.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'version' => ['required', 'string', 'max:'.StatedClient::VERSION_LENGTH],
            'faults' => ['present', 'list', 'max:'.self::MOST_FAULTS],
            'faults.*' => ['array'],
            'faults.*.code' => ['required', 'string', 'max:'.ReportedFault::NAME_LENGTH, 'regex:/\A[A-Za-z][A-Za-z0-9]*\z/'],
            'faults.*.part' => ['required', 'string', 'max:'.ReportedFault::NAME_LENGTH, 'regex:/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/'],
            'faults.*.text' => ['required', 'string', 'max:'.ReportedFault::TEXT_LENGTH, 'regex:/\A[^\x00-\x1F\x7F]*\z/'],
            'hookPort' => ['nullable', 'integer', 'min:'.CheckedBuildingHttp::LOWEST_PORT, 'max:65535'],
            'showing' => ['nullable', 'array', 'min:1'],
            'showing.url' => ['required_with:showing', 'string', 'max:'.Screen::URL_LENGTH, 'regex:/\Ahttps?:\/\/[^\x00-\x20\x7F]+\z/'],
            'showing.since' => ['required_with:showing', 'string', 'date_format:'.HardwareSetting::MOMENT_FORMATS],
        ];
    }

    /**
     * What the hardware shows now; null where it said nothing.
     */
    public function showing(): ?Showing
    {
        $showing = $this->validated('showing');
        if (! is_array($showing)) {
            return null;
        }

        return new Showing((string) $showing['url'], CarbonImmutable::parse((string) $showing['since'])->utc());
    }

    /**
     * The port the hardware takes hooks on; null for none.
     */
    public function hookPort(): ?int
    {
        $port = $this->validated('hookPort');

        return is_numeric($port) ? (int) $port : null;
    }

    /**
     * Every fault, in the order sent.
     *
     * @return list<ReportedFault>
     */
    public function faults(): array
    {
        $faults = [];
        foreach ((array) $this->validated('faults') as $fault) {
            $fault = (array) $fault;
            $faults[] = new ReportedFault((string) $fault['code'], (string) $fault['part'], (string) $fault['text']);
        }

        return $faults;
    }
}

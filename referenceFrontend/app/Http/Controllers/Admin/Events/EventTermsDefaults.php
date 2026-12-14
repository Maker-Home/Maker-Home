<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Setting;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Events\TermsForm;
use Illuminate\Container\Attributes\Scoped;

/**
 * The organization's terms for registering and canceling, which a course or an event that states none
 * follows (docs/design.md EVT-7): the settings `eventRegistrationClosesHoursBefore`, `eventCancelHoursBefore`
 * and `eventCancellationFeePercent`, read together (readSetting) where the person may read the settings, so
 * the group Registration and cancellation draws each as the value of its row while the form follows them.
 * For a person who may not read them, or where a read fails, the row is drawn empty. The Event settings page
 * (App\Http\Controllers\Admin\Events\EventSettings\ShowEventSettings) sets them.
 *
 * It is bound for the request, and asking it twice asks once.
 */
#[Scoped]
final class EventTermsDefaults
{
    /** The setting of each field, by the field's name. */
    public const array SETTINGS = [
        TermsForm::CLOSES => 'eventRegistrationClosesHoursBefore',
        TermsForm::CANCEL => 'eventCancelHoursBefore',
        TermsForm::FEE => 'eventCancellationFeePercent',
    ];

    /** @var array<string, PendingCall<Setting>> Each setting asked, by its field; empty until asked, or where the person may not read them. */
    private array $asked = [];

    /** Whether the reads have been asked in this request. */
    private bool $askedOnce = false;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  Whether the person may read the settings.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly CurrentPerson $access,
    ) {}

    /**
     * Ask for the three settings in the request's pool, once, where the person may read them.
     */
    public function ask(): void
    {
        if ($this->askedOnce) {
            return;
        }
        $this->askedOnce = true;
        if ($this->access->mayCall('readSetting')) {
            foreach (self::SETTINGS as $field => $key) {
                $this->asked[$field] = $this->pool->readSetting($key);
            }
        }
    }

    /**
     * Whether the person may read the settings, so the rows can show them.
     */
    public function readable(): bool
    {
        return $this->access->mayCall('readSetting');
    }

    /**
     * Each setting's value by its field: a whole number, or null where it was not read.
     *
     * @return array<string, ?int>
     */
    public function values(): array
    {
        $this->ask();
        $values = array_fill_keys(array_keys(self::SETTINGS), null);
        foreach ($this->asked as $field => $asked) {
            try {
                $answer = $asked->answer();
            } catch (UnexpectedAnswer) {
                continue;
            }
            $values[$field] = $answer instanceof Setting && is_int($answer->value) ? $answer->value : null;
        }

        return $values;
    }
}

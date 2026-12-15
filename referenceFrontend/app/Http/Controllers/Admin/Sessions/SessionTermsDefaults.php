<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Setting;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Sessions\TermsForm;
use Illuminate\Container\Attributes\Scoped;

/**
 * The organization's terms for registering and canceling, which a program or a session that states none
 * follows (docs/design.md EVT-7, EVT-44): the settings `sessionRegistrationClosesHoursBefore`,
 * `sessionPricingLevelChangeHoursBefore`, `sessionCancelHoursBefore` and `sessionCancellationFeePercent`, in the
 * forms' order, read together (readSetting) where the person may read the settings, so the group
 * Registration and cancellation draws each as the value of its row while the form follows them. The setting
 * of switching pricing level holds -1 ({@see NO_CHANGE}) where no switching is allowed, read here as none.
 * For a person who may not read them, or where a read fails, the row is drawn empty. Beside them it reads
 * the setting `sessionKeepsMaterialsFee` ({@see KEEPS_FEE}), whether a person's cancel after the full-refund
 * deadline keeps the materials fee (EVT-7), which the tick Refund materials fee shows while the program
 * follows it, and the setting `reviewsAsked` ({@see REVIEWS}), whether a program's classes ask their attendees for a
 * review (EVT-47), which the program form's group Reviews shows while the program follows it. The Event
 * settings page (App\Http\Controllers\Admin\Sessions\SessionSettings\ShowSessionSettings) sets them all.
 *
 * It is bound for the request, and asking it twice asks once.
 */
#[Scoped]
final class SessionTermsDefaults
{
    /** The setting of each field, by the field's name. */
    public const array SETTINGS = [
        TermsForm::CLOSES => 'sessionRegistrationClosesHoursBefore',
        TermsForm::CHANGE => 'sessionPricingLevelChangeHoursBefore',
        TermsForm::CANCEL => 'sessionCancelHoursBefore',
        TermsForm::FEE => 'sessionCancellationFeePercent',
    ];

    /** The setting of whether a person's cancel after the full-refund deadline keeps the materials fee. */
    public const string KEEPS_FEE = 'sessionKeepsMaterialsFee';

    /** The setting of whether a program's classes ask their attendees for a review. */
    public const string REVIEWS = 'reviewsAsked';

    /** The value of the setting of switching pricing level that allows no switching: a setting holds no null. */
    public const int NO_CHANGE = -1;

    /** @var array<string, PendingCall<Setting>> Each setting asked, by its field; empty until asked, or where the person may not read them. */
    private array $asked = [];

    /** @var ?PendingCall<Setting> The setting of reviews asked; null until asked, or where the person may not read it. */
    private ?PendingCall $reviewsAsked = null;

    /** @var ?PendingCall<Setting> The setting of keeping the materials fee; null until asked, or where the person may not read it. */
    private ?PendingCall $keepsFee = null;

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
     * Ask for the six settings in the request's pool, once, where the person may read them.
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
            $this->keepsFee = $this->pool->readSetting(self::KEEPS_FEE);
            $this->reviewsAsked = $this->pool->readSetting(self::REVIEWS);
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
     * Each setting's value by its field: a whole number, or null where it was not read, and for switching
     * pricing level where none is allowed.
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
            $values[$field] = $answer instanceof Setting && is_int($answer->value) && $answer->value > self::NO_CHANGE ? $answer->value : null;
        }

        return $values;
    }

    /**
     * Whether a program's classes ask their attendees for a review, as the setting says; null where it was not
     * read.
     */
    public function reviews(): ?bool
    {
        $this->ask();

        return self::yesOrNo($this->reviewsAsked);
    }

    /**
     * Whether a person's cancel after the full-refund deadline keeps the materials fee, as the setting says;
     * null where it was not read.
     */
    public function keepsFee(): ?bool
    {
        $this->ask();

        return self::yesOrNo($this->keepsFee);
    }

    /**
     * A yes-or-no setting's value as it was read; null where it was not asked or not read.
     *
     * @param  ?PendingCall<Setting>  $asked  Its read.
     */
    private static function yesOrNo(?PendingCall $asked): ?bool
    {
        if ($asked === null) {
            return null;
        }
        try {
            $answer = $asked->answer();
        } catch (UnexpectedAnswer) {
            return null;
        }

        return $answer instanceof Setting && is_bool($answer->value) ? $answer->value : null;
    }
}

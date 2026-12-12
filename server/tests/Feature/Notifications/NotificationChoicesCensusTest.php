<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\People\PersonMerger;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationTextConsentEnding;
use App\Enums\WorkingTable;
use App\Models\Notifications\NotificationPreference;
use App\Models\Notifications\TextConsent;
use App\Models\People\Person;
use App\Services\Notifications\NotificationPreferenceRepository;
use App\Support\Notifications\NotificationEntry;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\Support\FakeActorContext;

/**
 * The records of what people choose about notifications pass the audit census (docs/design.md AUD-9, R51)
 * and move with a merge (MEM-14): every column and reference declared, no column the database fills, no
 * foreign key that acts, the claims of a sequence's steps a working table; and a merge moves every choice
 * and consent to the person kept, keeping the kept person's own choice of a notification and one standing
 * consent.
 */
final class NotificationChoicesCensusTest extends NotificationChoicesTestCase
{
    /** The record tables. */
    private const array TABLES = ['notification_preferences', 'text_consents'];

    public function test_every_model_declares_every_column_and_reference_and_the_step_claims_are_working_state(): void
    {
        $models = [NotificationPreference::class, TextConsent::class];

        foreach ($models as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings($models));
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
        $this->assertNotContains('notification_step_sends', AuditedModelCensus::recordTables());
        $this->assertSame('notification_step_sends', WorkingTable::NotificationStepSends->value);
    }

    public function test_a_merge_moves_every_choice_and_consent_and_keeps_the_kept_persons_own(): void
    {
        $shared = $this->declareNotification(canBeTurnedOff: true);
        $only = $this->declareNotification(canBeTurnedOff: true);
        $merged = $this->people->person();
        $kept = $this->people->person();
        $this->choose($merged, $shared, [Channel::Email]);
        $this->choose($merged, $only, []);
        $this->choose($kept, $shared, [Channel::ChatDirectMessage]);
        $mergedConsent = $this->consent($merged, $this->phone($merged));
        $keptConsent = $this->consent($kept, $this->phone($kept));

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $choice = static fn (string $key): NotificationPreference => (new NotificationPreference)->newQuery()->where('person_id', $kept->id)->where('notification_key', $key)->firstOrFail();
        $this->assertSame('chatDirectMessage', $choice($shared->key)->channels, 'The kept person\'s own choice stands.');
        $this->assertFalse($choice($only->key)->isWanted(), 'The merged person\'s other choice moved.');
        $this->assertSame(0, (new NotificationPreference)->newQuery()->where('person_id', $merged->id)->count());
        $consent = static fn (TextConsent $given): TextConsent => (new TextConsent)->newQuery()->whereKey($given->id)->where('person_id', $kept->id)->firstOrFail();
        $this->assertSame(2, (new TextConsent)->newQuery()->where('person_id', $kept->id)->count(), 'Every consent stays, as evidence.');
        $this->assertSame(NotificationTextConsentEnding::Withdrawn, $consent($mergedConsent)->ending);
        $this->assertNull($consent($keptConsent)->withdrawn_at);
    }

    /**
     * Record a person's choice for a notification, as they make it.
     *
     * @param  Person  $person  The person.
     * @param  NotificationEntry  $entry  The notification.
     * @param  list<Channel>  $channels  The channels chosen.
     */
    private function choose(Person $person, NotificationEntry $entry, array $channels): void
    {
        $book = $this->app->make(NotificationPreferenceRepository::class);
        $choice = $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $book->change($person, $entry, $channels)));
        $this->assertInstanceOf(NotificationPreference::class, $choice);
    }
}

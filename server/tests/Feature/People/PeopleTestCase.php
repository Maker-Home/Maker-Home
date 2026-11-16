<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Models\People\Person;
use App\Support\SettingDeclarations;
use Carbon\CarbonImmutable;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\RecordingHookAnnouncer;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * The base of the people part's integration tests: a person acting, hooks recorded, every setting at
 * its default as values a test can change, and the people fixture.
 */
abstract class PeopleTestCase extends TestCase
{
    protected FakeActorContext $actors;

    protected RecordingHookAnnouncer $hooks;

    protected StaticSettings $settings;

    protected PersonFixture $fixture;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->actors = new FakeActorContext(FakeActorContext::person());
        $this->app->instance(ActorContext::class, $this->actors);
        $this->hooks = new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class));
        $this->app->instance(HookAnnouncer::class, $this->hooks);
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $this->settings);
        $this->fixture = $this->app->make(PersonFixture::class);
    }

    /**
     * The hooks of one name announced so far, each with what it was about.
     *
     * @param  HookName  $name  The hook.
     * @return list<array<string, string|int|bool|null>>
     */
    protected function announced(HookName $name): array
    {
        $about = [];
        foreach ($this->hooks->announced as [$hook, $facts]) {
            if ($hook === $name) {
                $about[] = $facts;
            }
        }

        return $about;
    }

    /**
     * How many audit entries the trail holds about one record, of one action.
     *
     * @param  string  $recordType  The type, such as `contactPoint`.
     * @param  string  $publicId  The record's public id.
     * @param  string  $action  `created`, `updated` or `deleted`.
     */
    protected function entries(string $recordType, string $publicId, string $action): int
    {
        return DB::table('audit_entries')->where('record_type', $recordType)->where('record_public_id', $publicId)->where('action', $action)->count();
    }

    /**
     * A person read again from the database.
     *
     * @param  Person  $person  The person as the test holds them.
     */
    protected function fresh(Person $person): Person
    {
        return $this->stored(Person::class)->whereKey($person->id)->firstOrFail();
    }

    /**
     * The fifteenth of this month at noon UTC, by the clock before any travel: a day every month and
     * year has, so ages counted from it never land on a day that does not exist.
     */
    protected function fifteenth(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfMonth()->addDays(14)->setTime(12, 0);
    }

    /**
     * A query over one of the part's records, for reading back what a service stored.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model  The record's model.
     * @return Builder<TModel>
     */
    protected function stored(string $model): Builder
    {
        return (new $model)->newQuery();
    }
}

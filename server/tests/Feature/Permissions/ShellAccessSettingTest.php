<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\ActorContext;
use App\Contracts\SettingsReader;
use App\Services\Settings\SettingsStore;
use App\Support\Permissions\ShellAccessSettings;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\SettingDeclaration;
use App\Support\Settings\SettingView;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * The list of who may have a shell on the server (docs/design.md PRM-8, R132): a structured setting that
 * starts empty, takes only a list of person ids, each once, and is stored through the settings' one path
 * like any other.
 */
final class ShellAccessSettingTest extends TestCase
{
    public function test_the_list_starts_empty(): void
    {
        $this->assertSame([], $this->app->make(SettingsReader::class)->structured(ShellAccessSettings::PERSON_IDS));
    }

    public function test_only_a_list_of_person_ids_each_once_is_stored(): void
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $one = $ids->next()->value;
        $two = $ids->next()->value;

        $stored = $this->set([$one, $two]);
        $this->assertInstanceOf(SettingView::class, $stored);
        $this->assertSame([$one, $two], json_decode((string) DB::table('settings')->where('name', ShellAccessSettings::PERSON_IDS)->value('value'), true));
        foreach ([['not an id'], [$one, $one], ['first' => $one], [7], 'text'] as $refused) {
            $answer = $this->set($refused);
            $this->assertInstanceOf(Refusal::class, $answer, (string) json_encode($refused));
            $this->assertSame('malformed', $answer->codeText());
        }
        $this->assertSame([$one, $two], json_decode((string) DB::table('settings')->where('name', ShellAccessSettings::PERSON_IDS)->value('value'), true), 'A refused value leaves the list as it was.');
    }

    /**
     * Set the list through the settings' one path, as a person.
     *
     * @param  string|array<array-key, mixed>  $value  The value sent.
     */
    private function set(string|array $value): SettingView|Refusal
    {
        $declaration = $this->app->make(SettingsStore::class)->declared(ShellAccessSettings::PERSON_IDS);
        $this->assertInstanceOf(SettingDeclaration::class, $declaration);

        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): SettingView|Refusal => DB::transaction(
            fn (): SettingView|Refusal => $this->app->make(SettingsStore::class)->set($declaration, $value),
        ));
    }
}

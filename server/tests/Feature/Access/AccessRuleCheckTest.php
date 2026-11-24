<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\Capabilities\AccessRule;
use App\Contracts\Capabilities\AccessRuleRequest;
use App\Contracts\Capabilities\AccessRuleVerdict;
use App\Contracts\Capabilities\PluginStore;
use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventPlaceType;
use App\Enums\Hardware\HardwareLocationType;
use App\Enums\Integrations\PluginState;
use App\Models\Access\AccessRecord;
use App\Models\Access\ToolSession;
use App\Models\Areas\Area as Place;
use App\Models\Badges\BadgeEnrollment;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Access\AccessDecision;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Courses\Courses;
use App\Services\Events\EventBook;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Registrations\RegistrationAddressConfirmations;
use App\Support\Access\AccessAnswer;
use App\Support\Access\AccessQuestion;
use App\Support\Access\RuleVerdict;
use App\Support\EventGround\EventAccess;
use App\Support\Events\EventPlaceInput;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\IntegrationSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\CourseFixture;
use Database\Fixtures\EventCategoryFixture;
use Database\Fixtures\EventFixture;
use Database\Fixtures\RegistrationFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\Integrations\FakeAccessRulePlugin;
use Tests\Support\Integrations\PluginScript;
use Tests\Support\Integrations\TestPluginFolders;

/**
 * Step 8 of the access decision at a reader (docs/design.md ACC-2, ACC-3, ACC-13, INT-10, INT-11, P4, P5):
 * the rules of plugins that are on, each the fake access rule plugin in a folder of the test's own, asked
 * by the real check. An allow and no opinion change nothing; a denial refuses a member it would have let
 * in, says so in its two lines, keeps its plugin and code on the record and in the record's answer, and
 * names them with its words in the log; it never lets in a refused person; a throw, a call past its limit,
 * a transaction left open, an answer of failed, a rule whose plugin does not fit and rules past the time
 * they share each refuse as failed, logged; two rules come in the order of their plugins' names; a plugin
 * that is off is not asked; no rule is asked for an unknown credential, a suspension or a pass whose
 * registration is not found; a rule is handed public ids alone, never what was scanned; an ask about a
 * person hands it no type of credential and its denial answers as at a start; a tool's read gives the rule's
 * reason; and a check costs a fixed number of statements more for each rule.
 */
final class AccessRuleCheckTest extends ToolSessionsTestCase
{
    /** The statements of a check by a key of no hardware, once it has called in the last ten seconds, where no plugin brings a rule, as the check's own test holds them. */
    private const int STATEMENTS_WITH_NO_RULE = 49;

    /** The statements of asking the rules at all: the read of the plugins' records. */
    private const int STATEMENTS_OF_THE_RULES = 1;

    /**
     * The statements of asking one rule that reads nothing, beside the savepoints its call opens and rolls
     * back: the read of its plugin's settings, and for the making and for the check each, the one that
     * makes its savepoint read only with its time limits and the one that asks the savepoint still answers.
     */
    private const int STATEMENTS_OF_A_RULE = 5;

    private TestPluginFolders $folders;

    private PluginScript $script;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->script = new PluginScript;
        $this->app->instance(PluginScript::class, $this->script);
        $this->folders = new TestPluginFolders;
        $this->readFolders();
    }

    public function test_an_allow_and_no_opinion_change_neither_an_answer_that_allowed_nor_one_that_refused(): void
    {
        $reader = $this->readerAt($this->tool());
        $other = $this->readerAt($this->tool());
        $lenient = $this->rule();
        $quiet = $this->rule();
        $this->script->answerAccess($lenient, static fn (): AccessRuleVerdict => AccessRuleVerdict::allow());

        $allowed = $this->scan($this->states->inGoodStanding(), $reader);
        $refused = $this->scan($this->states->lapsed(), $other);

        $this->assertSame([true, ''], [$allowed->json('allowed'), $allowed->json('reason')]);
        $this->assertNotSame('', $allowed->json('sessionId'), 'An allowed check opens the tool as before.');
        $this->assertSame([false, 'membershipLapsed', 'Dues not paid'], [$refused->json('allowed'), $refused->json('reason'), $refused->json('line1')]);
        $this->assertCount(2, $this->script->accessRequests[$lenient] ?? []);
        $this->assertCount(2, $this->script->accessRequests[$quiet] ?? []);
    }

    public function test_a_denial_refuses_a_member_and_its_plugin_and_code_are_kept_and_logged_and_never_the_code_scanned(): void
    {
        $room = $this->area();
        $toolId = $this->tool(['areaId' => $room]);
        $reader = $this->readerAt($toolId);
        $strict = $this->rule();
        $this->script->answerAccess($strict, static fn (): AccessRuleVerdict => AccessRuleVerdict::deny('tooManyToday', 'Three entries today already.'));
        $person = $this->states->inGoodStanding();
        $code = $this->codeOf($person);
        $before = $this->lastRecord();

        $answer = $this->check($code, $reader['headers'])->assertStatus(200);

        $this->assertSame(['allowed' => false, 'reason' => 'ruleDenied', 'line1' => 'Not allowed now', 'line2' => 'Ask an admin', 'sessionId' => '', 'seconds' => 0, 'missingAgreements' => []], self::withoutTags($answer->json()));
        $records = $this->recordsAfter($before);
        $this->assertCount(1, $records);
        $this->assertSame([AccessReason::RuleDenied, $strict, 'tooManyToday'], [$records[0]->reason, $records[0]->rule_plugin, $records[0]->rule_code]);
        $this->assertSame([], $this->stored(ToolSession::class)->where('person_id', $person->id)->pluck('id')->all(), 'No session opens.');
        $line = $this->checkedLine();
        $this->assertSame([['plugin' => $strict, 'code' => 'tooManyToday', 'words' => 'Three entries today already.']], $line['ruleRefusals'] ?? null);
        $this->assertCount(1, $this->script->accessRequests[$strict] ?? []);
        $request = $this->script->accessRequests[$strict][0] ?? null;
        $this->assertInstanceOf(AccessRuleRequest::class, $request);
        $this->assertSame([$person->public_id, HardwareLocationType::Tool, $toolId, [$room], AccessCredentialType::Badge, 0], [$request->personId, $request->placeType, $request->placeId, $request->areaIds, $request->credentialType, $request->at->getOffset()]);
        $this->assertStringNotContainsString($code, (string) json_encode([(array) $request, $this->log->entries()]), 'What was scanned reaches no rule and no line.');
    }

    public function test_an_ask_about_a_person_hands_a_rule_no_credential_type_and_a_denial_answers_as_at_a_start(): void
    {
        $room = $this->area();
        $toolId = $this->tool(['areaId' => $room]);
        $reader = $this->readerAt($toolId);
        $strict = $this->rule();
        $this->script->answerAccess($strict, static fn (): AccessRuleVerdict => AccessRuleVerdict::deny('tooManyToday', 'Three entries today already.'));
        $person = $this->states->inGoodStanding();
        $maker = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage, Area::Members->value => Level::Manage], [Permission::ReportsReportRunExportPersonalData]);
        $asker = ['MH-Integration-Key' => (string) $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Sample booking tool '.$this->ids->next()->value,
            'permissions' => [Permission::AccessAccessCheck, Permission::AccessToolSessionEnd->value, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView->value, Permission::MembersDateOfBirthView->value],
            'expiresAt' => CarbonImmutable::now('UTC')->addDays(30)->format('Y-m-d\\TH:i:s\\Z'),
        ], $maker['headers'])->assertStatus(201)->json('key')];
        $before = $this->lastRecord();

        $asked = $this->callOperation('POST', '/api/v1/access/check', ['personId' => $person->public_id, 'action' => 'ask', 'toolId' => $toolId], $asker)->assertStatus(200);
        $started = $this->scan($person, $reader);

        $this->assertSame(self::withoutTags($started->json()), self::withoutTags($asked->json()));
        $this->assertSame('ruleDenied', $asked->json('reason'));
        $requests = $this->script->accessRequests[$strict] ?? [];
        $this->assertCount(2, $requests, 'The rule is asked at the ask as at the start.');
        $this->assertInstanceOf(AccessRuleRequest::class, $requests[0]);
        $this->assertSame([$person->public_id, HardwareLocationType::Tool, $toolId, [$room], null], [$requests[0]->personId, $requests[0]->placeType, $requests[0]->placeId, $requests[0]->areaIds, $requests[0]->credentialType]);
        $records = $this->recordsAfter($before);
        $this->assertSame([[AccessAction::Ask, null, $strict, 'tooManyToday'], [AccessAction::Start, AccessCredentialType::Badge, $strict, 'tooManyToday']], array_map(
            static fn (AccessRecord $record): array => [$record->action, $record->credential_type, $record->rule_plugin, $record->rule_code],
            $records,
        ));
    }

    public function test_the_record_answers_the_rule_that_refused_it_first_and_none_where_no_rule_did(): void
    {
        $toolId = $this->tool();
        $reader = $this->readerAt($toolId);
        $strict = $this->rule();
        $this->script->answerAccess($strict, static fn (): AccessRuleVerdict => AccessRuleVerdict::deny('closed', 'Closed tonight.'));
        $this->scan($this->states->inGoodStanding(), $reader);
        $this->enable($strict, PluginState::Off);
        $this->scan($this->states->inGoodStanding(), $reader);

        $entries = $this->callOperation('GET', '/api/v1/accessRecords?toolId='.$toolId, headers: $this->manager['headers'])->assertStatus(200)->json('items');

        $this->assertSame([null, ['plugin' => $strict, 'code' => 'closed']], self::withoutTags(array_map(static fn (array $entry): mixed => $entry['ruleRefusal'], $entries)), 'Newest first: let in once the plugin is off, refused while it was on.');
    }

    public function test_a_rule_never_lets_in_a_person_an_earlier_step_refused(): void
    {
        $reader = $this->readerAt($this->tool());
        $lenient = $this->rule();
        $this->script->answerAccess($lenient, static fn (): AccessRuleVerdict => AccessRuleVerdict::allow());
        $strict = $this->rule();
        $this->script->answerAccess($strict, static fn (): AccessRuleVerdict => AccessRuleVerdict::deny('closed', 'Closed.'));

        $pending = $this->scan($this->states->pending(), $reader);
        $nonmember = $this->scan($this->states->nonmember(), $reader);

        $this->assertSame([false, 'membershipPending'], [$pending->json('allowed'), $pending->json('reason')], 'The reader shows the first reason, the step\'s own.');
        $this->assertSame([false, 'noMembership'], [$nonmember->json('allowed'), $nonmember->json('reason')]);
        $records = $this->recordsAfter($this->lastRecord() - 2);
        $this->assertSame([[AccessReason::MembershipPending, $strict], [AccessReason::NoMembership, $strict]], array_map(static fn (AccessRecord $record): array => [$record->reason, $record->rule_plugin], $records), 'The rule that refused is kept beside the first reason.');
    }

    public function test_each_way_a_rule_fails_refuses_as_failed_rolled_back_and_logged(): void
    {
        $reader = $this->readerAt($this->tool());
        $throws = $this->rule();
        $leavesOpen = $this->rule();
        $saysFailed = $this->rule();
        $this->script->misbehave($throws, 'check', 'throw');
        $this->script->answerAccess($leavesOpen, static function (AccessRuleRequest $request, PluginStore $store): AccessRuleVerdict {
            DB::beginTransaction();
            $store->put('seen', $request->personId);

            return AccessRuleVerdict::allow();
        });
        $this->script->answerAccess($saysFailed, static fn (): AccessRuleVerdict => AccessRuleVerdict::failed('A rule saying it failed.'));
        $person = $this->states->inGoodStanding();

        $answer = $this->scan($person, $reader);

        $this->assertSame([false, 'ruleFailed', "Can't check now", 'Ask an admin'], [$answer->json('allowed'), $answer->json('reason'), $answer->json('line1'), $answer->json('line2')]);
        $expected = [$throws, $leavesOpen, $saysFailed];
        sort($expected, SORT_STRING);
        $refusals = $this->checkedLine()['ruleRefusals'] ?? [];
        $this->assertSame($expected, array_column($refusals, 'plugin'), 'Each failed, in the order of the plugins\' names.');
        $this->assertSame([null, null, null], array_column($refusals, 'code'));
        $record = $this->lastRecordOf($person);
        $this->assertSame([AccessReason::RuleFailed, $expected[0], null], [$record->reason, $record->rule_plugin, $record->rule_code]);
        foreach ($expected as $plugin) {
            $this->assertSame(1, DB::table('plugin_faults')->where('plugin_id', $this->plugin($plugin)->recordId)->count(), "The fault of {$plugin} is kept once.");
            $this->assertTrue($this->failureLogged($plugin), "The failure of {$plugin} is logged by its name.");
        }
        $this->assertSame(0, DB::table('plugin_store_entries')->where('plugin_id', $this->plugin($leavesOpen)->recordId)->count(), 'Nothing it wrote is kept.');
        $this->assertStringNotContainsString('must not reach the record', (string) json_encode($this->log->entries()), 'What a rule threw is never written.');
    }

    public function test_a_rule_that_takes_longer_than_a_call_may_has_failed_its_fault_kept(): void
    {
        $reader = $this->readerAt($this->tool());
        $slow = $this->rule();
        $this->script->misbehave($slow, 'check', 'slow');

        $answer = $this->scan($this->states->inGoodStanding(), $reader);

        $this->assertSame([false, 'ruleFailed'], [$answer->json('allowed'), $answer->json('reason')]);
        $this->assertSame(['timedOut'], DB::table('plugin_faults')->where('plugin_id', $this->plugin($slow)->recordId)->pluck('type')->all());
        $this->assertTrue($this->failureLogged($slow));
    }

    public function test_at_a_check_a_rule_that_writes_or_hides_a_refused_write_has_failed_and_the_checks_own_writes_still_go(): void
    {
        $reader = $this->readerAt($this->tool());
        [$writes, $hides] = $this->namesInOrder($this->rule(), $this->rule());
        $this->script->answerAccess($writes, static function (AccessRuleRequest $request, PluginStore $store): AccessRuleVerdict {
            $store->put('lastPerson', $request->personId);

            return AccessRuleVerdict::allow();
        });
        $this->script->answerAccess($hides, static function (AccessRuleRequest $request, PluginStore $store): AccessRuleVerdict {
            try {
                $store->put('lastPerson', $request->personId);
            } catch (\Throwable) {
                // It swallows the refusal and has no opinion all the same.
            }

            return AccessRuleVerdict::noOpinion();
        });
        $person = $this->states->inGoodStanding();
        $code = $this->codeOf($person);

        $answer = $this->check($code, $reader['headers'])->assertStatus(200);

        $this->assertSame([false, 'ruleFailed', ''], [$answer->json('allowed'), $answer->json('reason'), $answer->json('sessionId')]);
        $this->assertSame([[$writes, null], [$hides, null]], array_map(static fn (array $refusal): array => [$refusal['plugin'], $refusal['code']], $this->checkedLine()['ruleRefusals'] ?? []), 'Both failed, in the order of the plugins\' names.');
        $this->assertSame(['threw'], DB::table('plugin_faults')->where('plugin_id', $this->plugin($writes)->recordId)->pluck('type')->all(), 'The database refused its write.');
        $this->assertSame(['nonsense'], DB::table('plugin_faults')->where('plugin_id', $this->plugin($hides)->recordId)->pluck('type')->all(), 'It answered after a refused statement.');
        foreach ([$writes, $hides] as $plugin) {
            $this->assertSame(0, DB::table('plugin_store_entries')->where('plugin_id', $this->plugin($plugin)->recordId)->count(), "Nothing the rule of {$plugin} wrote is kept.");
        }
        $this->assertSame([AccessReason::RuleFailed, $writes], [$this->lastRecordOf($person)->reason, $this->lastRecordOf($person)->rule_plugin], 'The check\'s own record is written.');
        $this->assertSame('badgeReplayed', $this->check($code, $reader['headers'])->assertStatus(200)->json('reason'), 'The code\'s claim is kept.');

        $this->script->answerAccess($writes, static fn (): AccessRuleVerdict => AccessRuleVerdict::allow());
        $this->script->answerAccess($hides, static fn (): AccessRuleVerdict => AccessRuleVerdict::noOpinion());
        $opened = $this->scan($person, $reader);

        $this->assertTrue($opened->json('allowed'));
        $this->assertNull($this->storedSession((string) $opened->json('sessionId'))->ended_at, 'Once the rules only read, the tool\'s session is written after them.');
    }

    public function test_a_rule_that_waits_on_a_lock_is_stopped_within_the_rules_time_and_the_checks_own_writes_still_go(): void
    {
        $this->settings->set(IntegrationSettings::ACCESS_RULES_SECONDS, 1);
        $reader = $this->readerAt($this->tool());
        $waits = $this->rule();
        $lock = 'accessRule.'.$this->ids->next()->value;
        $this->script->answerAccess($waits, static function () use ($lock): AccessRuleVerdict {
            DB::selectOne('SELECT pg_advisory_xact_lock_shared(hashtextextended(?, 0))', [$lock]);

            return AccessRuleVerdict::allow();
        });
        $holder = $this->otherConnection();
        $holder->beginTransaction();
        $holder->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))')->execute([$lock]);
        $person = $this->states->inGoodStanding();
        $before = $this->lastRecord();
        $started = hrtime(true);

        try {
            $answer = $this->scan($person, $reader);
        } finally {
            $holder->rollBack();
        }

        $this->assertLessThan(3.0, (hrtime(true) - $started) / 1e9, 'The wait ended at the rules\' time, not at the database\'s own limits.');
        $this->assertSame([false, 'ruleFailed'], [$answer->json('allowed'), $answer->json('reason')]);
        $this->assertSame(['timedOut'], DB::table('plugin_faults')->where('plugin_id', $this->plugin($waits)->recordId)->pluck('type')->all());
        $this->assertTrue($this->failureLogged($waits));
        $this->assertCount(1, $this->recordsAfter($before), 'The check\'s own record is written.');
        $this->settings->set(IntegrationSettings::ACCESS_RULES_SECONDS, IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS);
    }

    public function test_the_rules_time_is_a_setting_of_two_seconds_at_least_one_and_a_changed_value_is_honoured(): void
    {
        $declared = $this->app->make(SettingDeclarations::class)->find(IntegrationSettings::ACCESS_RULES_SECONDS);
        $checks = $this->app->make(SettingChecks::class);
        $this->assertSame(2, $declared?->default);
        $this->assertSame([null, $checks->problem(IntegrationSettings::CALL_SECONDS, 0)], [$checks->problem(IntegrationSettings::ACCESS_RULES_SECONDS, 1), $checks->problem(IntegrationSettings::ACCESS_RULES_SECONDS, 0)], 'Below 1 is refused as the time of a plugin call is.');
        $this->assertNotNull($checks->problem(IntegrationSettings::ACCESS_RULES_SECONDS, 0));
        $slow = $this->rule();
        $this->script->answerAccess($slow, static function (): AccessRuleVerdict {
            Carbon::setTestNow(Carbon::now()->addMilliseconds(1500));

            return AccessRuleVerdict::allow();
        });
        $person = $this->states->inGoodStanding();

        $this->assertSame([], $this->ask($person)->reasons, 'Inside the two seconds of the default, it allows.');
        $this->settings->set(IntegrationSettings::ACCESS_RULES_SECONDS, 1);
        $this->assertSame([AccessReason::RuleFailed], $this->ask($person)->reasons, 'Past the one second set, it has failed.');
        $this->settings->set(IntegrationSettings::ACCESS_RULES_SECONDS, IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS);
    }

    public function test_asked_with_no_transaction_open_a_rule_that_writes_has_failed(): void
    {
        $writes = $this->rule();
        $this->script->answerAccess($writes, static function (AccessRuleRequest $request, PluginStore $store): AccessRuleVerdict {
            $store->put('lastPerson', $request->personId);

            return AccessRuleVerdict::allow();
        });
        $person = $this->states->inGoodStanding();
        $this->assertSame(0, DB::transactionLevel());

        $answer = $this->ask($person);

        $this->assertSame([AccessReason::RuleFailed], $answer->reasons);
        $this->assertSame(0, DB::table('plugin_store_entries')->where('plugin_id', $this->plugin($writes)->recordId)->count());
        $this->assertTrue($this->failureLogged($writes));
    }

    public function test_a_denial_and_a_failure_come_in_the_order_of_the_plugins_names(): void
    {
        $reader = $this->readerAt($this->tool());
        [$first, $second] = $this->namesInOrder($this->rule(), $this->rule());
        $this->script->answerAccess($first, static fn (): AccessRuleVerdict => AccessRuleVerdict::deny('first', 'The first refuses.'));
        $this->script->misbehave($second, 'check', 'throw');
        $person = $this->states->inGoodStanding();

        $this->assertSame('ruleDenied', $this->scan($person, $reader)->json('reason'));
        $this->assertSame([[$first, 'first'], [$second, null]], array_map(static fn (array $refusal): array => [$refusal['plugin'], $refusal['code']], $this->checkedLine()['ruleRefusals'] ?? []));
        $this->assertSame([$first, 'first'], [$this->lastRecordOf($person)->rule_plugin, $this->lastRecordOf($person)->rule_code], 'The record keeps the first.');

        $this->script->answerAccess($first, static fn (): AccessRuleVerdict => AccessRuleVerdict::allow());
        $this->assertSame([AccessReason::RuleFailed], $this->ask($person)->reasons, 'One that allows takes nothing away from the one that failed.');
    }

    public function test_a_plugin_that_is_off_is_not_asked_and_one_that_does_not_fit_is_not_asked_and_has_failed(): void
    {
        $reader = $this->readerAt($this->tool());
        $off = $this->rule(PluginState::Off);
        $unfit = $this->rule();
        $this->updateManifest($unfit, ['accessRuleVersion' => '0']);
        $person = $this->states->inGoodStanding();

        $answer = $this->scan($person, $reader);

        $this->assertSame('ruleFailed', $answer->json('reason'));
        $this->assertSame([[$unfit, null]], array_map(static fn (array $refusal): array => [$refusal['plugin'], $refusal['code']], $this->checkedLine()['ruleRefusals'] ?? []));
        $this->assertArrayNotHasKey($off, $this->script->accessRequests);
        $this->assertArrayNotHasKey($unfit, $this->script->accessRequests);

        $this->enable($unfit, PluginState::Off);
        $this->assertTrue($this->scan($person, $reader)->json('allowed'), 'With both off, no rule refuses.');
    }

    public function test_no_rule_is_asked_for_a_code_nobody_holds_a_suspension_or_a_pass_whose_registration_is_not_found(): void
    {
        $reader = $this->readerAt($this->tool());
        $strict = $this->rule();
        $this->script->answerAccess($strict, static fn (): AccessRuleVerdict => AccessRuleVerdict::deny('closed', 'Closed.'));

        $this->assertSame('credentialUnknown', $this->check($this->newCode(), $reader['headers'])->assertStatus(200)->json('reason'));
        $this->assertSame('suspended', $this->scan($this->states->suspended(), $reader)->json('reason'));
        $pass = $this->app->make(AccessDecision::class)->decide(new AccessQuestion($this->states->inGoodStanding(), \DateTimeImmutable::createFromInterface(now()), true, null, AccessCredentialType::ClassPass, 2147483000));

        $this->assertSame([AccessReason::CredentialUnknown], $pass->reasons);
        $this->assertArrayNotHasKey($strict, $this->script->accessRequests);
    }

    public function test_the_rules_share_their_time_and_one_past_it_and_each_after_it_has_failed(): void
    {
        [$first, $second, $third] = $this->namesInOrder($this->rule(), $this->rule(), $this->rule());
        $this->script->answerAccess($first, static fn (): AccessRuleVerdict => AccessRuleVerdict::allow());
        $this->script->answerAccess($second, static function (): AccessRuleVerdict {
            Carbon::setTestNow(Carbon::now()->addSeconds(IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS + 1));

            return AccessRuleVerdict::allow();
        });
        $person = $this->states->inGoodStanding();

        $answer = $this->ask($person);

        $this->assertSame([AccessReason::RuleFailed, AccessReason::RuleFailed], $answer->reasons);
        $this->assertSame([$second, $third], array_map(static fn (RuleVerdict $refusal): string => $refusal->plugin, $answer->ruleRefusals));
        $this->assertSame(['timedOut'], DB::table('plugin_faults')->where('plugin_id', $this->plugin($second)->recordId)->pluck('type')->all(), 'Its fault is one of time, though the guard\'s own limit was not passed.');
        $this->assertArrayNotHasKey($third, $this->script->accessRequests, 'The one after it is not asked.');
        $this->assertTrue($this->failureLogged($second));
    }

    public function test_a_rule_that_refuses_a_holders_extension_leaves_the_session_as_it_was_and_opens_no_other(): void
    {
        $toolId = $this->tool(['sessionMode' => 'onOnly', 'sessionSeconds' => 600]);
        $reader = $this->readerAt($toolId);
        $strict = $this->rule();
        $person = $this->states->inGoodStanding();
        $id = (string) $this->scan($person, $reader)->assertJsonPath('allowed', true)->json('sessionId');
        $endsBy = $this->storedSession($id)->ends_by;
        $this->travel(5)->minutes();
        $this->script->answerAccess($strict, static fn (): AccessRuleVerdict => AccessRuleVerdict::deny('closed', 'Closed.'));

        $answer = $this->scan($person, $reader);

        $this->assertSame([false, 'ruleDenied', '', 0], [$answer->json('allowed'), $answer->json('reason'), $answer->json('sessionId'), $answer->json('seconds')]);
        $this->assertCount(2, $this->script->accessRequests[$strict] ?? [], 'The extension asked the rule.');
        $session = $this->storedSession($id);
        $this->assertTrue($session->ends_by->equalTo($endsBy), 'It is not extended.');
        $this->assertNull($session->ended_at);
        $this->assertSame(1, $this->stored(ToolSession::class)->where('tool_id', $this->toolOf($toolId)->id)->count(), 'No other session opens.');
    }

    public function test_a_scan_that_ends_an_on_and_off_session_asks_no_rule(): void
    {
        $reader = $this->readerAt($this->tool());
        $strict = $this->rule();
        $person = $this->states->inGoodStanding();
        $id = (string) $this->scan($person, $reader)->assertJsonPath('allowed', true)->json('sessionId');
        $this->script->answerAccess($strict, static fn (): AccessRuleVerdict => AccessRuleVerdict::deny('closed', 'Closed.'));

        $answer = $this->scan($person, $reader);

        $this->assertSame([false, 'sessionEnded', $id], [$answer->json('allowed'), $answer->json('reason'), $answer->json('sessionId')]);
        $this->assertNotNull($this->storedSession($id)->ended_at);
        $this->assertCount(1, $this->script->accessRequests[$strict] ?? [], 'Only the scan that opened it asked the rule.');
    }

    public function test_a_person_let_in_by_a_registration_for_a_class_there_is_refused_by_a_rule_that_denies(): void
    {
        $door = $this->area();
        $reader = $this->readerAt($door, 'area');
        $start = CarbonImmutable::now()->utc()->addHours(3);
        $person = $this->states->lapsed();
        $this->classAt($door, $person, $start);
        $strict = $this->rule();
        $this->travelTo($start);
        $this->assertTrue($this->scan($person, $reader)->json('allowed'), 'Inside the class\'s window the registration lets the person in.');
        $this->script->answerAccess($strict, static fn (): AccessRuleVerdict => AccessRuleVerdict::deny('closed', 'Closed.'));

        $answer = $this->scan($person, $reader);

        $this->assertSame([false, 'ruleDenied'], [$answer->json('allowed'), $answer->json('reason')]);
        $this->assertSame([AccessReason::RuleDenied, $strict, 'closed'], [$this->lastRecordOf($person)->reason, $this->lastRecordOf($person)->rule_plugin, $this->lastRecordOf($person)->rule_code]);
    }

    public function test_a_revoked_phone_shown_at_a_reader_asks_no_rule(): void
    {
        $reader = $this->reader();
        $strict = $this->rule();
        $this->script->answerAccess($strict, static fn (): AccessRuleVerdict => AccessRuleVerdict::deny('closed', 'Closed.'));
        $person = $this->states->inGoodStanding();
        $phone = PhoneKey::make();
        $enrollments = $this->app->make(BadgeEnrollments::class);
        $enrollment = $enrollments->enroll($person, $phone->publicKey(), 'Phone '.$this->ids->next()->value);
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);
        $enrollments->revoke($enrollment);

        $answer = $this->check($phone->code($person->public_id, $enrollment->public_id, CarbonImmutable::now()->getTimestamp() - 1), $reader)->assertStatus(200);

        $this->assertSame([false, 'enrollmentRevoked'], [$answer->json('allowed'), $answer->json('reason')]);
        $this->assertArrayNotHasKey($strict, $this->script->accessRequests);
        $this->assertNull($this->lastRecordOf($person)->rule_plugin);
    }

    public function test_an_allowed_scans_record_names_no_rule_while_rules_that_allow_are_on(): void
    {
        $reader = $this->readerAt($this->tool());
        $lenient = $this->rule();
        $quiet = $this->rule();
        $this->script->answerAccess($lenient, static fn (): AccessRuleVerdict => AccessRuleVerdict::allow());
        $person = $this->states->inGoodStanding();

        $this->assertTrue($this->scan($person, $reader)->json('allowed'));

        $record = $this->lastRecordOf($person);
        $this->assertSame([true, null, null], [$record->allowed, $record->rule_plugin, $record->rule_code]);
        $this->assertCount(1, $this->script->accessRequests[$lenient] ?? []);
        $this->assertCount(1, $this->script->accessRequests[$quiet] ?? []);
    }

    public function test_a_tools_read_gives_the_rules_reason(): void
    {
        $toolId = $this->tool();
        $person = $this->states->inGoodStanding();
        $strict = $this->rule();
        $this->script->answerAccess($strict, static fn (): AccessRuleVerdict => AccessRuleVerdict::deny('closed', 'Closed.'));

        $read = $this->callOperation('GET', '/api/v1/tools/'.$toolId, headers: $this->callers->signedIn($person)['headers'])->assertStatus(200);

        $this->assertSame([false, ['ruleDenied']], [$read->json('yours.allowed'), $read->json('yours.reasons')]);
        $this->assertStringNotContainsString('Closed.', (string) $read->getContent(), 'The rule\'s words are for the log alone.');
    }

    public function test_a_check_with_one_rule_costs_a_fixed_number_of_statements_more(): void
    {
        $reader = $this->reader();
        $this->agreementAtTheTop();
        $person = $this->states->inGoodStanding();
        $one = $this->rule();

        $this->assertSame(self::STATEMENTS_WITH_NO_RULE + self::STATEMENTS_OF_THE_RULES + self::STATEMENTS_OF_A_RULE, $this->statementsOfACheck($person, $reader));
        $this->assertCount(2, $this->script->accessRequests[$one] ?? [], 'Asked once at each check.');
    }

    public function test_a_check_with_three_rules_costs_as_much_more_for_each(): void
    {
        $reader = $this->reader();
        $this->agreementAtTheTop();
        $person = $this->states->inGoodStanding();
        $this->rule();
        $this->rule();
        $this->rule();

        $this->assertSame(self::STATEMENTS_WITH_NO_RULE + self::STATEMENTS_OF_THE_RULES + 3 * self::STATEMENTS_OF_A_RULE, $this->statementsOfACheck($person, $reader));
    }

    /**
     * List an agreement of its own on an area of its own at the top, which a check by a key placed nowhere
     * asks (docs/design.md ACC-30), before the person is made current in every such agreement.
     */
    private function agreementAtTheTop(): void
    {
        $top = $this->app->make(AreaFixture::class)->area();
        $this->signedAgreements->requireOn((new Place)->newQuery()->where('public_id', $top->id)->firstOrFail(), $this->signedAgreements->agreement());
    }

    /**
     * Count the statements of a check of a person's badge by a key, after one check that is not counted, so
     * the key has called in the last ten seconds.
     *
     * @param  Person  $person  Whose badge.
     * @param  array<string, string>  $reader  The key's header.
     */
    private function statementsOfACheck(Person $person, array $reader): int
    {
        $statements = 0;
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements++;
        });
        $this->check($this->codeOf($person), $reader)->assertStatus(200);
        $code = $this->codeOf($person);
        $before = $statements;
        $this->check($code, $reader)->assertStatus(200);

        return $statements - $before;
    }

    /**
     * Place a plugin that brings only an access rule, the fake, and give it a state.
     *
     * @param  PluginState  $state  Its state.
     * @return string Its name.
     */
    private function rule(PluginState $state = PluginState::InUse): string
    {
        $name = $this->folders->place([
            'capability' => null,
            'contractVersion' => null,
            'class' => FakeAccessRulePlugin::class,
            'abilities' => ['addsAccessRule'],
            'accessRuleVersion' => AccessRule::RULE_VERSION,
            'settings' => [],
            'leastAuthority' => null,
            'services' => [],
            'webhook' => null,
        ]);
        $this->readFolders();
        $this->enable($name, $state);

        return $name;
    }

    /**
     * Give a plugin a state, as an admin would, through the service the operation uses.
     *
     * @param  string  $name  The plugin's name.
     * @param  PluginState  $state  Its state.
     */
    private function enable(string $name, PluginState $state): void
    {
        $administration = $this->app->make(PluginAdministration::class);
        $changed = DB::transaction(fn (): mixed => $administration->changeState($this->plugin($name), $state));
        $this->assertInstanceOf(InstalledPlugin::class, $changed);
    }

    /**
     * An installed plugin, by name.
     *
     * @param  string  $name  Its name.
     */
    private function plugin(string $name): InstalledPlugin
    {
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                return $plugin;
            }
        }
        $this->fail("No plugin {$name} is installed.");
    }

    /**
     * Change a plugin's manifest in its folder, as an update of the server would, and read the folders again.
     *
     * @param  string  $name  The plugin's name.
     * @param  array<string, mixed>  $changes  The fields it changes.
     */
    private function updateManifest(string $name, array $changes): void
    {
        $manifest = $this->folders->root.'/'.$name.'/manifest.json';
        $fields = (array) json_decode((string) file_get_contents($manifest), true);
        file_put_contents($manifest, (string) json_encode([...$fields, ...$changes]));
        $this->readFolders();
    }

    /**
     * Read the test's own plugin folders alone, with the registry made again, as a process starting does.
     */
    private function readFolders(): void
    {
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
    }

    /**
     * Some plugins' names, in the order the registry hands out their rules.
     *
     * @param  string  ...$names  The names.
     * @return list<string>
     */
    private function namesInOrder(string ...$names): array
    {
        $names = array_values($names);
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * Ask the decider about a person's badge at no place, now, with no transaction open.
     *
     * @param  Person  $person  The person.
     */
    private function ask(Person $person): AccessAnswer
    {
        return $this->app->make(AccessDecision::class)->decide(new AccessQuestion($person, \DateTimeImmutable::createFromInterface(now()), true, null, AccessCredentialType::Badge, 1));
    }

    /**
     * The context of the last line that logged a check.
     *
     * @return array<string, mixed>
     */
    private function checkedLine(): array
    {
        $lines = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] === 'Access checked'));
        $this->assertNotSame([], $lines, 'A check was logged.');

        return $lines[count($lines) - 1]['context'];
    }

    /**
     * Whether a plugin's rule's failure was logged at error by its name.
     *
     * @param  string  $plugin  The plugin's name.
     */
    private function failureLogged(string $plugin): bool
    {
        foreach ($this->log->entries() as $entry) {
            if ($entry['level'] === 'error' && $entry['message'] === 'An access rule failed and counts as a denial' && ($entry['context']['plugin'] ?? null) === $plugin) {
                return true;
            }
        }

        return false;
    }

    /**
     * The last access record of a person.
     *
     * @param  Person  $person  The person.
     */
    private function lastRecordOf(Person $person): AccessRecord
    {
        return $this->stored(AccessRecord::class)->where('person_id', $person->id)->orderByDesc('id')->firstOrFail();
    }

    /**
     * A free class with one meeting, whose registrations open an area with no wait for an instructor, and a
     * person registered for it by an admin, current in the agreement, with the registration's address proven.
     *
     * @param  string  $areaId  The area's id.
     * @param  Person  $person  Who is registered.
     * @param  CarbonImmutable  $start  The meeting's start.
     */
    private function classAt(string $areaId, Person $person, CarbonImmutable $start): void
    {
        $course = $this->app->make(CourseFixture::class)->withTwoPrices(0, 0, 0, 8);
        $courseId = ($this->app->make(Courses::class)->find($course->public_id) ?? throw new \LogicException('The course is on record.'))->id;
        $event = $this->app->make(EventFixture::class)->event('Class '.$this->ids->next()->value, [$this->app->make(EventCategoryFixture::class)->category()], new EventPlaceInput(EventPlaceType::Elsewhere, words: 'Bench '.$this->ids->next()->value), $start->toDateTimeImmutable(), ['courseId' => $courseId, 'agreementsAsked' => false]);
        $areaKey = $this->stored(Place::class)->where('public_id', $areaId)->firstOrFail()->id;
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->setAccess($event, new EventAccess([$areaKey], [], 900, 900, false)));
        $this->signedAgreements->current($person);
        $registration = $this->app->make(RegistrationFixture::class)->byAdmin($event, $person, $this->people->person(), withoutCharge: true);
        $this->app->make(RegistrationAddressConfirmations::class)->press($registration);
    }

    /**
     * A second connection to the run's database, on which a test holds a lock.
     */
    private function otherConnection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * Make an area through the operation.
     *
     * @return string Its id.
     */
    private function area(): string
    {
        return (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value], $this->manager['headers'])->assertStatus(201)->json('id');
    }
}

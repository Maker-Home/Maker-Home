<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Admin\Permissions\BuiltInLine;
use App\Support\Admin\Permissions\GrantCoverage;
use App\Support\Admin\Permissions\GridBox;
use App\Support\Admin\Permissions\PermissionGrid;
use App\Support\Admin\Permissions\PermissionsMode;
use App\Support\Admin\Permissions\PermissionsShown;
use App\Support\Admin\Permissions\SinglePermission;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The permissions component (<x-feature::permissions.permissions>) and the grid it draws (PermissionGrid), from a catalogue in
 * the contract's shape made here: cells ticked, half-ticked and clear, the grey dash, the extra ticks after
 * the four, the row tick, each disabled state with its words, All permissions, the counts, an opened row,
 * the built-in blocks, "Also", the card's band and its heading levels, the inputs' values and words, and
 * the page without script.
 */
final class PermissionsComponentTest extends TestCase
{
    private MemoryLogger $log;

    public function test_a_cell_is_ticked_half_ticked_or_clear_by_what_is_given(): void
    {
        $html = $this->draw(['given' => ['members.person.view', 'members.person.edit']]);

        $this->assertStringContainsString('id="p-people-edit" data-mh-perms-box data-mh-perms-state="all" checked disabled', $html);
        $this->assertStringContainsString('id="p-people-view" data-mh-perms-box data-mh-perms-state="some" disabled', $html);
        $this->assertStringContainsString('id="p-people-create" data-mh-perms-box data-mh-perms-state="none" disabled', $html);
        $this->assertStringContainsString('<small class="mh-perms__words" id="p-people-view-words" data-mh-perms-words>'.PermissionsShown::SOME.'</small>', $html);
    }

    public function test_a_cell_with_nothing_under_it_is_a_grey_dash_that_says_so(): void
    {
        $html = $this->draw();

        $this->assertStringContainsString('<span class="mh-perms__cell mh-perms__cell--dash" title="No edit in Recurring items" data-testid="p-recurringItems-edit"><span aria-hidden="true">&ndash;</span><span class="visually-hidden">No edit in Recurring items</span></span>', $html);
    }

    public function test_the_extra_ticks_stand_after_the_four_cells_in_the_catalogues_order(): void
    {
        $html = $this->draw();

        $this->assertSeeInOrderIn($html, ['data-testid="p-people-view"', 'data-testid="p-people-create"', 'data-testid="p-people-edit"', 'data-testid="p-people-delete"', 'class="mh-perms__ticks"',
            '>Set private photo</label>', '>Suspend</label>', '>Merge</label>', '>Program fields</label>', 'data-mh-perms-body']);
        $this->assertStringNotContainsString('Suspend: Stops', $html, 'No sentence is written out under the ticks.');
        $this->assertStringContainsString('<button type="button" class="form-help mh-perms__info-mark" aria-label="About Suspend" aria-describedby="p-people-tick-suspend-about" aria-expanded="false" data-mh-perms-info-mark data-testid="p-people-tick-suspend-aboutMark">i</button>', $html);
        $this->assertStringContainsString('<span class="mh-perms__hint" role="tooltip" id="p-people-tick-suspend-about" data-testid="p-people-tick-suspend-about">Stops a person&#039;s access at once, and gives it back.</span>', $html, 'The sentence is the mark\'s hint and its accessible description.');
    }

    public function test_only_all_permissions_keeps_its_sentence_written_out_and_a_cell_shows_its_sentence_by_a_mark_once_its_row_is_opened(): void
    {
        $html = $this->draw();
        $line = substr($html, (int) strpos($html, 'data-testid="pRow-people"'), (int) strpos($html, 'data-testid="pBody-people"') - (int) strpos($html, 'data-testid="pRow-people"'));

        $this->assertStringContainsString('class="mh-perms__all-sentence"', $html);
        $this->assertStringNotContainsString('Removes a guardian from a person.', $line, 'A cell draws no sentence on the row\'s line.');
        $this->assertStringContainsString('aria-label="About Delete People" aria-describedby="p-people-delete-placeAbout"', $html);
        $this->assertSame(0, preg_match('#<small[^>]*>[^<]*(Removes a guardian|Stops a person)#', $html), 'No sentence is page text.');
    }

    public function test_the_row_tick_covers_the_four_cells_and_no_extra_tick(): void
    {
        $cells = ['members.person.view', 'members.personList.view', 'members.person.create', 'members.person.edit', 'members.guardian.delete'];
        $people = $this->grid()->cards()[0]->rows[0];

        $this->assertSame(GrantCoverage::All, $this->grid()->givenOfRow($people, $cells));
        $this->assertSame(GrantCoverage::Some, $this->grid()->givenOfRow($people, ['members.person.view']));
        $this->assertSame(GrantCoverage::None, $this->grid()->givenOfRow($people, ['members.person.merge']));
        $this->assertStringContainsString('data-mh-perms-row-tick data-mh-perms-state="all" aria-label="View, Create, Edit and Delete of People" checked disabled', $this->draw(['given' => $cells]));
    }

    public function test_what_the_maker_lacks_is_disabled_with_its_words_and_what_is_given_of_it_is_still_sent(): void
    {
        $holds = array_values(array_diff($this->keys(), ['members.person.merge', 'members.person.view']));
        $html = $this->draw(['given' => ['members.person.view'], 'holds' => $holds]);

        $this->assertStringContainsString('<span class="mh-perms__tick mh-perms__tick--withheld" title="'.e(PermissionsShown::LACKS).'" data-mh-perms-box-of="p-people-tick-merge"', $html);
        $this->assertStringContainsString('id="p-people-tick-merge" data-mh-perms-box data-mh-perms-state="none" data-mh-perms-withheld', $html);
        $this->assertStringContainsString('<small class="mh-perms__words" id="p-people-view-words" data-mh-perms-words>'.e(PermissionsShown::LACKS_SOME).'</small>', $html);
        $this->assertMatchesRegularExpression('/id="p-members-person-view" name="permissions\[\]" value="members\.person\.view"[^>]*data-mh-perms-withheld[^>]*checked disabled>/', $html);
        $this->assertStringContainsString('<input type="hidden" name="permissions[]" value="members.person.view" data-mh-perms-carried>', $html);
        $this->assertDoesNotMatchRegularExpression('/value="members\.personList\.view"[^>]*disabled/', $html);
        $this->assertStringContainsString('<small class="mh-perms__withheld" id="p-system-globalAdmin-words">'.e(PermissionsShown::LACKS).'</small>', $this->draw(['holds' => array_values(array_diff($holds, ['system.globalAdmin']))]));
    }

    public function test_a_certification_within_an_area_disables_what_it_cant_carry_with_its_words(): void
    {
        $html = $this->draw(['limitedTo' => 'area']);

        $this->assertStringContainsString('id="p-people-view" data-mh-perms-box data-mh-perms-state="none" data-mh-perms-withheld', $html);
        $this->assertStringContainsString('id="p-people-view-words" data-mh-perms-words>Can&#039;t be limited to an area</small>', $html);
        $this->assertStringContainsString('id="p-recurringItems-view-words" data-mh-perms-words>Some of these can&#039;t be limited to an area.</small>', $html);
        $this->assertDoesNotMatchRegularExpression('/id="p-recurringItems-view"[^>]*data-mh-perms-withheld/', $html);
        $this->assertMatchesRegularExpression('/value="system\.globalAdmin" data-mh-perms-all\s+disabled/', $html);
        $this->assertStringContainsString(e(PermissionsShown::NOT_ON_A_CERTIFICATION), $html);
    }

    public function test_all_permissions_on_a_role_ticks_every_box_and_every_card_reads_all(): void
    {
        $html = $this->draw(['given' => ['system.globalAdmin']]);

        $this->assertMatchesRegularExpression('/value="system\.globalAdmin" data-mh-perms-all checked\s*>/', $html);
        $this->assertStringContainsString('data-testid="pCount-members">All</span>', $html);
        $this->assertStringContainsString('id="p-people-delete" data-mh-perms-box data-mh-perms-state="all" checked disabled', $html);
        $this->assertMatchesRegularExpression('/value="members\.person\.merge"[^>]*checked disabled>/', $html);
        $this->assertStringContainsString('class="mh-perms mh-perms--all"', $html);
    }

    public function test_all_permissions_neither_ticks_nor_disables_what_is_under_also(): void
    {
        $html = $this->draw(['given' => ['system.globalAdmin', 'system.signIn.pass']]);

        $this->assertMatchesRegularExpression('/value="system\.signIn\.pass" data-mh-perms-single\s+data-mh-perms-given\s+checked\s*>/', $html);
        $this->assertMatchesRegularExpression('/value="system\.callerAddress\.state" data-mh-perms-single\s*>/', $html);
        $this->assertStringContainsString('mh-perms__mark--none', $this->draw(['mode' => PermissionsMode::Held, 'given' => ['system.globalAdmin']]), 'A holder of All permissions is not drawn holding a mark it does not hold.');
    }

    public function test_what_a_certifications_reach_cant_carry_is_not_kept_by_a_hidden_field(): void
    {
        $html = $this->draw(['given' => ['members.person.view'], 'limitedTo' => 'area']);

        $this->assertStringNotContainsString('<input type="hidden" name="permissions[]" value="members.person.view"', $html);
    }

    public function test_a_key_given_all_permissions_it_cant_use_now_is_drawn_in_amber_with_its_words(): void
    {
        $html = $this->draw(['mode' => PermissionsMode::Key, 'given' => ['system.globalAdmin'], 'unusable' => ['system.globalAdmin'], 'aside' => ['system.globalAdmin' => 'Not usable now']]);

        $this->assertMatchesRegularExpression('/<div class="mh-perms__all" data-testid="pAll"> <span class="mh-perms__mark mh-perms__mark--unusable"/', $html);
        $this->assertStringContainsString('data-testid="pAllAside">Not usable now</span>', $html);
        $this->assertStringContainsString('mh-perms__mark--unusable" role="img" aria-label="View People: GrantCoverage, not usable now"', $html);
    }

    public function test_a_cards_count_is_of_single_permissions_and_nothing_built_in(): void
    {
        $grid = $this->grid();
        $members = $grid->cards()[0];

        $this->assertSame(13, $members->total());
        $this->assertSame('2 of 13', $grid->countLine($members, ['members.person.view', 'members.person.merge', 'members.person.mine.view', 'members.unknown.view']));
        $this->assertSame(['members' => '0 of 13', 'system' => '0 of 0'], $grid->counts([]));
        $this->assertStringContainsString('data-mh-perms-total="13" data-testid="pCount-members">2 of 13</span>', $this->draw(['given' => ['members.person.view', 'members.person.merge']]));
    }

    public function test_an_opened_row_lists_its_single_permissions_by_column_and_tick_with_each_verb_under_its_own_tick(): void
    {
        $html = $this->draw(['aside' => ['members.person.view' => 'From Treasurer']]);
        $body = substr($html, (int) strpos($html, 'data-testid="pBody-people"'));

        $this->assertSeeInOrderIn($body, [
            '<span class="mh-perms__place-name">View</span>', '>View the list of people</label>', '>View people</label>', 'aria-label="About View people"', 'One person&#039;s record, their legal name included.', '<code class="mh-perms__key">members.person.view</code>', 'From Treasurer',
            '<span class="mh-perms__place-name">Edit</span>', '>Edit people</label>',
            '<span class="mh-perms__place-name">Delete</span>', 'Removes a guardian from a person.', '>Remove a guardian</label>',
            '<span class="mh-perms__place-name">Suspend</span>', '>Suspend a person</label>', '>Reinstate a person</label>',
            '<span class="mh-perms__place-name">Program fields</span>', 'Can be limited to a program',
            '<span class="mh-perms__place-name">Identify</span>', '>Identify a person by a scan</label>',
        ]);
    }

    public function test_advanced_draws_each_groups_built_in_holders_together_where_they_hold_the_same_and_a_pair_as_one(): void
    {
        $html = $this->draw(['advanced' => true]);
        $people = $this->grid()->cards()[0]->rows[0]->builtIn;

        $this->assertNotNull($people);
        $this->assertSame([
            'The person themselves: View the record · Edit the record · View memberships',
            'A guardian, for their child under 18: View the record · Edit the record',
            'The payer · An adult of the household: View the record · View memberships',
        ], array_map(static fn (BuiltInLine $line): string => $line->text(), $people->lines));
        $this->assertSeeInOrderIn($html, ['data-testid="pRow-people"', 'data-testid="pBuiltIn-people"', 'Built in', 'The payer · An adult of the household:</span> View the record · View memberships', 'data-testid="pRow-recurringItems"']);
        $this->assertSeeInOrderIn($html, ['data-testid="pBuiltIn-programs"', '<h4 class="mh-perms__built-in-group">Programs</h4>', 'An instructor of the program, for their own row:</span> Mark a program instructor active or not']);
        $this->assertStringContainsString('<details class="mh-perms__advanced" data-mh-perms-advanced data-testid="pAdvanced">', $html);
        $this->assertStringNotContainsString('data-mh-perms-advanced', $this->draw());
        $this->assertStringNotContainsString('<input', substr($html, (int) strpos($html, 'data-testid="pBuiltIn-people"'), 600));
    }

    public function test_also_lists_what_has_no_cell_at_the_foot_of_its_card(): void
    {
        $html = $this->draw();

        $this->assertSeeInOrderIn($html, ['data-testid="pCard-system"', 'data-testid="pAlso-system"', 'Also', '>State a caller&#039;s address</label>', '>Pass on what a person typed to sign in</label>']);
        $this->assertSame([], $this->grid()->cards()[1]->rows);
    }

    public function test_every_input_sends_a_key_labelled_by_that_keys_words(): void
    {
        foreach ([$this->draw(['given' => ['members.person.edit'], 'holds' => ['members.person.view']]), $this->draw(['limitedTo' => 'program'])] as $html) {
            $checked = $this->assertInputsAreKeys($html, $this->catalogue()['permissions']);

            $this->assertSame(16, $checked);
        }
    }

    public function test_without_script_every_single_permission_is_a_named_input_and_every_row_and_card_is_open(): void
    {
        $html = $this->draw();

        $this->assertSame(16, preg_match_all('/<input type="checkbox"[^>]* name="permissions\[\]"/', $html));
        $this->assertSame(0, preg_match_all('/data-mh-perms-body[^>]*hidden/', $html));
        $this->assertSame(2, preg_match_all('/<div class="mh-perms__card-body" id="[^"]+" data-mh-perms-card-body>/', $html), 'No card\'s body is drawn hidden.');
        $this->assertStringContainsString('data-mh-perms-card-open hidden>Members</button> <span class="mh-perms__area-name" data-mh-perms-card-name>Members</span>', $html);
        $this->assertSame(0, preg_match_all('/data-mh-perms-box [^>]*name=/', $html), 'A cell\'s or a tick\'s box is never sent.');
        $this->assertStringContainsString('<div class="mh-perms__tools" data-mh-perms-tools hidden>', $html);
        $this->assertStringContainsString('data-mh-perms-open hidden>People</button>', $html);
    }

    public function test_a_cards_band_is_a_heading_whose_one_button_opens_the_card_with_all_none_and_the_count_beside_it(): void
    {
        $html = $this->draw();

        $this->assertSeeInOrderIn($html, ['data-testid="pCard-members"', '<div class="mh-perms__band">', '<h3 class="mh-perms__area">',
            '<button type="button" class="btn btn-link mh-perms__band-button" aria-expanded="true" aria-controls="p-members-cardBody" aria-describedby="p-members-count" data-mh-perms-card-open hidden>Members</button>',
            '</h3>', 'data-testid="pCardAll-members"', 'data-testid="pCardNone-members"', 'id="p-members-count"', '<div class="mh-perms__card-body" id="p-members-cardBody"', 'data-testid="pRow-people"']);
        $heading = substr($html, (int) strpos($html, '<h3 class="mh-perms__area">'), (int) strpos($html, '</h3>') - (int) strpos($html, '<h3 class="mh-perms__area">'));
        $this->assertSame(1, substr_count($heading, '<button'), 'The heading holds the one button and nothing else that acts.');
        $this->assertStringContainsString('<h4 class="mh-perms__also-title">Also</h4>', $html);
        $this->assertStringNotContainsString('<details class="mh-perms__card"', $html);
    }

    public function test_the_areas_take_the_level_the_screen_gives_and_what_is_under_them_the_next(): void
    {
        $html = (string) preg_replace('/\s+/', ' ', (string) $this->blade('<x-feature::permissions.permissions :grid="$grid" id="p" :mode="$mode" :advanced="true" :level="2" />', ['grid' => $this->grid(), 'mode' => PermissionsMode::Catalogue]));

        $this->assertSame(2, substr_count($html, '<h2 class="mh-perms__area">'));
        $this->assertStringContainsString('<h3 class="mh-perms__also-title">Also</h3>', $html);
        $this->assertStringContainsString('<h3 class="mh-perms__built-in-group">Programs</h3>', $html);
        $this->assertStringNotContainsString('data-mh-perms-card-set', $html, 'A screen that sets nothing has no All or None.');
    }

    public function test_the_read_only_modes_draw_marks_and_no_input(): void
    {
        $held = $this->draw(['mode' => PermissionsMode::Held, 'given' => ['members.person.view']]);
        $key = $this->draw(['mode' => PermissionsMode::Key, 'given' => ['members.person.view', 'members.personList.view'], 'unusable' => ['members.person.view']]);
        $catalogue = $this->draw(['mode' => PermissionsMode::Catalogue]);

        foreach ([$held, $key, $catalogue] as $html) {
            $this->assertStringNotContainsString('<input type="checkbox" class="form-check-input" id', $html);
        }
        $this->assertStringContainsString('mh-perms__mark--some" role="img" aria-label="View People: Some of these."', $held);
        $this->assertStringContainsString('mh-perms__mark--unusable" role="img" aria-label="View People: GrantCoverage, not usable now"', $key);
        $this->assertStringContainsString('mh-perms__mark--neutral" role="img" aria-label="View People: A permission"', $catalogue);
        $this->assertStringContainsString('>13 permissions</span>', $catalogue);
        $this->assertStringNotContainsString('data-mh-perms-given-only', $catalogue);
    }

    public function test_a_holder_answered_as_an_object_reads_as_its_name_and_a_tick_carries_the_heading_of_its_run(): void
    {
        $catalogue = $this->catalogue();
        foreach ($catalogue['permissions'] as $key => $entry) {
            if (is_array($entry['builtInFor'] ?? null)) {
                $catalogue['permissions'][$key]['builtInFor'] = array_map(static fn (mixed $holder): mixed => is_string($holder) ? ['name' => $holder] : $holder, $entry['builtInFor']);
            }
        }
        $catalogue['permissionRows'][0]['ticks'][0]['heading'] = 'Private details';
        $grid = PermissionGrid::read($catalogue['permissions'], $catalogue['permissionRows'], $catalogue['relationships'], $catalogue['tags'], $catalogue['areas'], $this->log);

        $people = $grid->cards()[0]->rows[0];
        $this->assertSame('Private details', $people->ticks[0]->heading);
        $this->assertNull($people->ticks[1]->heading);
        $this->assertNotNull($people->builtIn);
        $this->assertSame('The person themselves: View the record · Edit the record · View memberships', $people->builtIn->lines[0]->text());
        $this->assertSame([], $this->log->messages('warning'));
    }

    public function test_a_permission_the_grid_does_not_know_is_left_out_and_logged(): void
    {
        $catalogue = $this->catalogue();
        $catalogue['permissionRows'][0]['ticks'][] = ['name' => 'unknown', 'label' => 'Unknown', 'permissions' => ['members.unknown.view']];
        $catalogue['permissions']['members.stray.view'] = ['etag' => '"rc4aa3880626b7fdbafa4cece9b7c9aa4"', 'area' => 'members', 'group' => 'people', 'words' => 'View strays', 'row' => 'nowhere', 'column' => 'view'];
        $catalogue['permissions']['members.broken.view'] = ['area' => 'members'];
        $grid = PermissionGrid::read($catalogue['permissions'], $catalogue['permissionRows'], $catalogue['relationships'], $catalogue['tags'], $catalogue['areas'], $this->log);

        $this->assertSame(['setPrivatePhoto', 'suspend', 'merge', 'programFields', 'identify'], array_map(static fn (GridBox $tick): string => $tick->name, $grid->cards()[0]->rows[0]->ticks));
        $this->assertSame(13, $grid->cards()[0]->total());
        $this->assertNull($grid->permission('members.broken.view'));
        $this->assertCount(4, $this->log->messages('warning'));
    }

    public function test_the_keys_are_grouped_by_area_row_and_single_permission(): void
    {
        $grouped = $this->grid()->grouped(['members.person.merge', 'members.recurringItem.view', 'system.globalAdmin', 'members.unknown.view']);

        $this->assertSame(['members', 'system'], array_column($grouped, 'area'));
        $this->assertSame(['People', 'Recurring items'], array_map(static fn (array $row): string => $row['row']->title, $grouped[0]['rows']));
        $this->assertSame(['members.person.merge'], array_map(static fn (SinglePermission $permission): string => $permission->key, $grouped[0]['rows'][0]['permissions']));
        $this->assertSame(['system.globalAdmin'], array_map(static fn (SinglePermission $permission): string => $permission->key, $grouped[1]['apart']));
    }

    /**
     * The text of a label found; empty where none was.
     *
     * @param  \DOMNode|\DOMNameSpaceNode|null  $label  The label.
     */
    private function textOf(\DOMNode|\DOMNameSpaceNode|null $label): string
    {
        return $label instanceof \DOMElement ? $label->textContent : '';
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
    }

    /**
     * Check every input sent under the component's name: its value is a key of the catalogue, and its label,
     * for a tick box, is that key's words. Answer how many tick boxes were checked so.
     *
     * @param  string  $html  The drawn component.
     * @param  array<string, array<string, mixed>>  $permissions  The catalogue of permissions.
     */
    private function assertInputsAreKeys(string $html, array $permissions): int
    {
        $document = new \DOMDocument;
        $document->loadHTML('<!doctype html><html><body>'.$html.'</body></html>', LIBXML_NOERROR);
        $path = new \DOMXPath($document);
        $checked = 0;
        foreach ($path->query('//input[@name="permissions[]"]') ?: [] as $input) {
            $this->assertInstanceOf(\DOMElement::class, $input);
            $key = $input->getAttribute('value');
            $this->assertArrayHasKey($key, $permissions, 'An input sends a value that is no key.');
            if ($input->getAttribute('type') === 'hidden') {
                continue;
            }
            $label = $path->query('//label[@for="'.$input->getAttribute('id').'"]');
            $this->assertNotFalse($label);
            $this->assertSame(1, $label->length, $key);
            $this->assertSame($permissions[$key]['words'], trim($this->textOf($label->item(0))), $key);
            $checked++;
        }

        return $checked;
    }

    /**
     * Draw the component over the test's catalogue, each run of white space as one space.
     *
     * @param  array<string, mixed>  $with  The component's attributes beside the grid and the id.
     */
    private function draw(array $with = []): string
    {
        return (string) preg_replace('/\s+/', ' ', (string) $this->blade('<x-feature::permissions.permissions :grid="$grid" id="p" testid="p" :mode="$mode" :given="$given" :holds="$holds" :limited-to="$limitedTo" :unusable="$unusable" :aside="$aside" :advanced="$advanced" />', [
            'grid' => $this->grid(),
            'mode' => $with['mode'] ?? PermissionsMode::Form,
            'given' => $with['given'] ?? [],
            'holds' => $with['holds'] ?? null,
            'limitedTo' => $with['limitedTo'] ?? null,
            'unusable' => $with['unusable'] ?? [],
            'aside' => $with['aside'] ?? [],
            'advanced' => $with['advanced'] ?? false,
        ]));
    }

    /**
     * The grid of the test's catalogue.
     */
    private function grid(): PermissionGrid
    {
        $catalogue = $this->catalogue();

        return PermissionGrid::read($catalogue['permissions'], $catalogue['permissionRows'], $catalogue['relationships'], $catalogue['tags'], $catalogue['areas'], $this->log);
    }

    /**
     * Every key a role can be given in the test's catalogue, All permissions among them.
     *
     * @return list<string>
     */
    private function keys(): array
    {
        return array_keys(array_filter($this->catalogue()['permissions'], static fn (array $entry): bool => ! isset($entry['builtIn'])));
    }

    /**
     * A catalogue in the contract's shape: Members with People, its five ticks and its built-in block, and
     * Recurring items; a group with built-in permissions and no row; and System with All permissions and the
     * two marks of a frontend's key.
     *
     * @return array{permissions: array<string, array<string, mixed>>, permissionRows: list<array<string, mixed>>, relationships: array<string, array<string, string>>, tags: list<array<string, string>>, areas: array<string, string>}
     */
    private function catalogue(): array
    {
        $on = static fn (string $words, string $row, string $place, bool $tick = false, array $more = []): array => ['area' => 'members', 'group' => $row, 'words' => $words, 'meaning' => $words, 'row' => $row, ...($tick ? ['tick' => $place] : ['column' => $place]), ...$more];
        $builtIn = static fn (string $words, string $group, array $for): array => ['etag' => '"rc4aa3880626b7fdbafa4cece9b7c9aa4"', 'area' => 'members', 'group' => $group, 'words' => $words, 'meaning' => $words, 'builtIn' => true, 'builtInFor' => $for];

        $permissions = [
            'members.personList.view' => $on('View the list of people', 'people', 'view'),
            'members.person.view' => $on('View people', 'people', 'view', more: ['sentence' => 'One person\'s record, their legal name included.']),
            'members.person.create' => $on('Create people', 'people', 'create'),
            'members.person.edit' => $on('Edit people', 'people', 'edit'),
            'members.person.identify' => $on('Identify a person by a scan', 'people', 'identify', true, ['verb' => 'identify']),
            'members.guardian.delete' => $on('Remove a guardian', 'people', 'delete'),
            'members.privatePhoto.edit' => $on('Set a private photo', 'people', 'setPrivatePhoto', true),
            'members.person.suspend' => $on('Suspend a person', 'people', 'suspend', true),
            'members.person.reinstate' => $on('Reinstate a person', 'people', 'suspend', true),
            'members.person.merge' => $on('Merge two people', 'people', 'merge', true),
            'members.programField.edit' => $on('Edit a program\'s fields for its students', 'people', 'programFields', true, ['mayBeLimitedTo' => ['program']]),
            'members.recurringItem.view' => $on('View recurring items', 'recurringItems', 'view', more: ['mayBeLimitedTo' => ['area']]),
            'members.recurringItemHistory.view' => $on('View the history of recurring items', 'recurringItems', 'view'),
            'members.person.mine.view' => $builtIn('View the record', 'people', ['own', 'guardian', 'payer', 'householdAdult']),
            'members.person.mine.edit' => $builtIn('Edit the record', 'people', ['own', 'guardian']),
            'members.membership.mine.view' => $builtIn('View memberships', 'people', ['householdAdult', 'own', 'payer']),
            'members.programInstructor.mine.edit' => $builtIn('Mark a program instructor active or not', 'programs', [['forEach' => ['programId' => 'programInstructor', 'personId' => 'own'], 'title' => 'An instructor of the program, for their own row']]),
            'system.globalAdmin' => ['etag' => '"r72f578ae3dc59c22404cdfcfe0fd4dc4"', 'area' => 'system', 'group' => 'roles', 'words' => 'All permissions', 'meaning' => 'All permissions', 'sentence' => 'Everything, and anything added later.'],
            'system.callerAddress.state' => ['etag' => '"r72f578ae3dc59c22404cdfcfe0fd4dc4"', 'area' => 'system', 'group' => 'clients', 'resource' => 'callerAddress', 'words' => 'State a caller\'s address', 'meaning' => 'State a caller\'s address'],
            'system.signIn.pass' => ['etag' => '"r72f578ae3dc59c22404cdfcfe0fd4dc4"', 'area' => 'system', 'group' => 'clients', 'resource' => 'signIn', 'words' => 'Pass on what a person typed to sign in', 'meaning' => 'Pass on what a person typed to sign in'],
        ];
        foreach ($permissions as $key => $entry) {
            $parts = explode('.', $key);
            if (isset($entry['row']) || isset($entry['builtIn'])) {
                $permissions[$key] = ['resource' => $parts[1], 'action' => $parts[count($parts) - 1], ...$entry];
            }
        }

        return [
            'permissions' => $permissions,
            'permissionRows' => [
                ['name' => 'people', 'title' => 'People', 'area' => 'members', 'group' => 'people', 'cells' => ['delete' => 'Removes a guardian from a person.'], 'ticks' => [
                    ['name' => 'setPrivatePhoto', 'label' => 'Set private photo', 'permissions' => ['members.privatePhoto.edit']],
                    ['name' => 'suspend', 'label' => 'Suspend', 'permissions' => ['members.person.suspend', 'members.person.reinstate'], 'sentence' => 'Stops a person\'s access at once, and gives it back.'],
                    ['name' => 'merge', 'label' => 'Merge', 'permissions' => ['members.person.merge']],
                    ['name' => 'programFields', 'label' => 'Program fields', 'permissions' => ['members.programField.edit']],
                    ['name' => 'identify', 'label' => 'Identify', 'permissions' => ['members.person.identify']],
                ]],
                ['name' => 'recurringItems', 'title' => 'Recurring items', 'area' => 'members', 'group' => 'recurringItems', 'cells' => [], 'ticks' => []],
            ],
            'relationships' => [
                'own' => ['meaning' => 'The record is the caller\'s own.', 'title' => 'The person themselves'],
                'guardian' => ['meaning' => 'A guardian.', 'title' => 'A guardian, for their child under 18'],
                'payer' => ['meaning' => 'The payer.', 'title' => 'The payer'],
                'householdAdult' => ['meaning' => 'An adult of the household.', 'title' => 'An adult of the household'],
            ],
            'tags' => [
                ['name' => 'people', 'area' => 'members', 'title' => 'People'],
                ['name' => 'recurringItems', 'area' => 'members', 'title' => 'Recurring items'],
                ['name' => 'programs', 'area' => 'members', 'title' => 'Programs'],
                ['name' => 'roles', 'area' => 'system', 'title' => 'Roles'],
                ['name' => 'clients', 'area' => 'system', 'title' => 'Client apps'],
            ],
            'areas' => ['members' => 'Members', 'system' => 'System'],
        ];
    }

    /**
     * Assert the texts stand in the HTML in this order.
     *
     * @param  string  $html  The HTML.
     * @param  list<string>  $texts  The texts, in order.
     */
    private function assertSeeInOrderIn(string $html, array $texts): void
    {
        $from = 0;
        foreach ($texts as $text) {
            $at = strpos($html, $text, $from);
            $this->assertNotFalse($at, 'Not found in order: '.$text);
            $from = $at + strlen($text);
        }
    }
}

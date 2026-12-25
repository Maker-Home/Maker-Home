<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

/**
 * The comparison under {@see AdminScreenTestCase::assertControlsDisabledNotLeftOut()}: a control the page drawn for a
 * person who holds every permission names by its `data-testid` is found in the page drawn for a person who holds fewer,
 * disabled or not, but where it goes with a record the person is not shown.
 */
final class ControlsLeftOutTest extends AdminScreenTestCase
{
    /** The page drawn for a person who holds every permission. */
    private const string EVERYTHING = <<<'HTML'
        <main>
            <a href="/admin/programs/new" data-testid="newProgram">New program</a>
            <form method="post" action="/admin/programs/1/delete" data-testid="deleteProgram"><button type="submit" data-testid="deleteProgramButton">Delete</button></form>
            <section data-testid="payCard"><a href="/admin/programs/1/pay" data-testid="editPay">Edit</a></section>
            <p data-testid="summary">A program.</p>
        </main>
        HTML;

    public function test_a_page_that_draws_each_control_disabled_leaves_none_out(): void
    {
        $fewer = <<<'HTML'
            <main>
                <button type="button" disabled title="You do not have permission for this." data-testid="newProgram">New program</button>
                <form method="post" action="/admin/programs/1/delete" data-testid="deleteProgram"><button type="button" disabled data-testid="deleteProgramButton">Delete</button></form>
            </main>
            HTML;

        $this->assertSame([], self::controlsLeftOut(self::EVERYTHING, $fewer, ['editPay']), 'The pay card goes with a record the person is not shown, and the summary is no control.');
    }

    public function test_a_page_that_leaves_a_control_out_names_it(): void
    {
        $fewer = '<main><button type="button" disabled data-testid="deleteProgramButton">Delete</button></main>';

        $this->assertSame(['newProgram', 'deleteProgram', 'editPay'], self::controlsLeftOut(self::EVERYTHING, $fewer));
    }
}

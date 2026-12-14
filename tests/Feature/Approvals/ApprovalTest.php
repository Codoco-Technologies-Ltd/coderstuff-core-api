<?php

namespace Tests\Feature\Approvals;

use App\Modules\Core\Approvals\ApprovalDecided;
use App\Modules\Core\Approvals\Approvals;
use App\Modules\Core\Approvals\Conditions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tests\Feature\CompanyTestCase;

class ApprovalTest extends CompanyTestCase
{
    /** @var array{user: string, email: string, token: string} */
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->member('admin');
    }

    public function test_who_may_set_up_pipelines(): void
    {
        $hr = $this->member('hr')['token'];
        $employee = $this->member('employee')['token'];
        $new = $this->pipeline([$this->step([$this->admin])]);
        $id = $this->add($new);

        $this->as($hr, 'GET', '/pipelines')->assertOk();
        $this->as($hr, 'PUT', "/pipelines/{$id}", $new)->assertForbidden();
        $this->as($employee, 'GET', '/pipelines')->assertForbidden();
        $this->as($employee, 'POST', '/pipelines', $new)->assertForbidden();
        $this->as($employee, 'DELETE', "/pipelines/{$id}")->assertForbidden();
        $this->as($employee, 'GET', '/approvals?box=all')->assertForbidden();
        $this->as($this->admin['token'], 'POST', '/pipelines', $new)->assertJsonValidationErrors('name');

        $bad = [
            'steps' => ['steps' => []],
            'steps.0.approvers.0.id' => ['steps' => [$this->step([['user' => '0190a000-0000-7000-8000-000000000001']])]],
            'conditions.0.value' => ['conditions' => [['field' => 'days', 'op' => 'gt', 'value' => 'many']]],
            'steps.0.escalate_to' => ['steps' => [[...$this->step([$this->admin]), 'escalate_after_hours' => 1]]],
        ];
        foreach ($bad as $at => $change) {
            $this->as($this->admin['token'], 'POST', '/pipelines', [...$new, 'name' => 'Bad', ...$change])
                ->assertUnprocessable()->assertJsonValidationErrors($at);
        }
    }

    public function test_conditions_compare_numbers_exactly(): void
    {
        $over = [['field' => 'amount', 'op' => 'gt', 'value' => '100.10']];

        $this->assertTrue(Conditions::match($over, ['amount' => '100.11']));
        $this->assertFalse(Conditions::match($over, ['amount' => '100.1']));
        $this->assertFalse(Conditions::match($over, []));
        $this->assertFalse(Conditions::match($over, ['amount' => 'lots']));
        $this->assertTrue(Conditions::match([['field' => 'kind', 'op' => 'in', 'value' => ['sick', 'casual']]], ['kind' => 'sick']));
        $this->assertFalse(Conditions::match([['field' => 'kind', 'op' => 'neq', 'value' => 'sick']], []));
    }

    public function test_steps_run_in_order_on_the_route_that_matches(): void
    {
        Event::fake([ApprovalDecided::class]);
        $asker = $this->member('employee');
        [$first, $second] = [$this->member(), $this->member()];
        $this->add($this->pipeline([$this->step([$first])]));
        $long = $this->add($this->pipeline(
            [$this->step([$first]), $this->step([$second])],
            ['name' => 'Long leave', 'priority' => 1, 'conditions' => [['field' => 'days', 'op' => 'gt', 'value' => 3]]],
        ));

        $this->as($this->admin['token'], 'POST', '/pipelines/test', ['request_type' => 'leave', 'facts' => ['days' => 5], 'requested_by' => $asker['user']])
            ->assertOk()->assertJsonPath('route.pipeline_id', $long)->assertJsonPath('route.steps.1.approvers.0.id', $second['user']);

        $id = $this->submit($asker, ['days' => 5]);
        // A later version does not touch the one running.
        $this->as($this->admin['token'], 'PUT', "/pipelines/{$long}", $this->pipeline([$this->step([$this->admin])], ['name' => 'Long leave']))
            ->assertNoContent();
        $this->as($this->admin['token'], 'GET', "/pipelines/{$long}")->assertJsonPath('version', 2);

        $this->as($first['token'], 'GET', '/approvals')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->as($second['token'], 'GET', '/approvals')->assertJsonCount(0, 'data');
        $this->as($second['token'], 'GET', "/approvals/{$id}")->assertNotFound();
        $this->as($first['token'], 'GET', '/approvals?search=days&sort=title')->assertJsonPath('data.0.step_name', 'Check')
            ->assertJsonPath('data.0.step_count', 2)->assertJsonPath('data.0.escalated', false)->assertJsonPath('data.0.for_name', null);
        $this->as($first['token'], 'GET', '/approvals?search=%25')->assertJsonCount(0, 'data');
        $this->as($first['token'], 'GET', "/approvals/{$id}")->assertJsonPath('can_answer', true)
            ->assertJsonPath('steps.1.approvers.0.name', $second['email']);
        $this->as($asker['token'], 'GET', "/approvals/{$id}")->assertJsonPath('can_answer', false)->assertJsonPath('can_cancel', true);
        $this->as($this->admin['token'], 'GET', '/pipelines?search=long&sort=-name')->assertJsonCount(1, 'data')
            ->assertJsonStructure(['names' => [$this->admin['user']]]);
        $this->answer($second, $id)->assertForbidden();

        $this->answer($first, $id)->assertNoContent();
        // The step they saw is over.
        $this->answer($first, $id)->assertConflict();
        Event::assertNotDispatched(ApprovalDecided::class);
        $this->answer($second, $id, step: 1)->assertNoContent();

        $this->as($asker['token'], 'GET', "/approvals/{$id}")->assertOk()->assertJsonPath('status', 'approved')
            ->assertJsonCount(3, 'actions');
        Event::assertDispatched(ApprovalDecided::class, fn (ApprovalDecided $event) => $event->requestId === $id && $event->status === 'approved');
    }

    public function test_all_waits_for_everyone_and_nobody_answers_their_own(): void
    {
        $role = $this->role('Signers');
        [$asker, $one, $two] = [$this->member('employee'), $this->member(), $this->member()];
        foreach ([$asker, $one, $two] as $person) {
            $this->assign($person['user'], $role);
        }
        $this->add($this->pipeline([[...$this->step([['role' => $role]]), 'mode' => 'all']]));
        $id = $this->submit($asker);

        $this->as($asker['token'], 'GET', '/approvals')->assertJsonCount(0, 'data');
        $this->answer($asker, $id)->assertForbidden();
        $this->answer($one, $id)->assertNoContent();
        $this->as($asker['token'], 'GET', "/approvals/{$id}")->assertJsonPath('status', 'pending')->assertJsonCount(2, 'assignments');
        $this->answer($two, $id)->assertNoContent();
        $this->as($asker['token'], 'GET', "/approvals/{$id}")->assertJsonPath('status', 'approved');
    }

    public function test_a_role_taken_away_takes_the_answering_with_it(): void
    {
        $role = $this->role('Signers');
        [$asker, $one, $two] = [$this->member('employee'), $this->member(), $this->member()];
        $this->assign($one['user'], $role);
        $gone = $this->assign($two['user'], $role);
        $this->add($this->pipeline([[...$this->step([['role' => $role]]), 'mode' => 'all']]));
        $id = $this->submit($asker);

        $this->in(fn () => DB::table('core.role_assignments')->where('id', $gone)->delete());
        $this->answer($two, $id)->assertForbidden();
        // Nor is the step held up waiting for them.
        $this->answer($one, $id)->assertNoContent();
        $this->as($asker['token'], 'GET', "/approvals/{$id}")->assertJsonPath('status', 'approved');
    }

    public function test_turning_down_sending_back_and_cancelling(): void
    {
        [$asker, $boss, $other] = [$this->member('employee'), $this->member(), $this->member('employee')];
        $this->add($this->pipeline([$this->step([$boss])]));

        foreach (['reject' => 'rejected', 'return' => 'returned'] as $action => $status) {
            $id = $this->submit($asker);
            $this->answer($boss, $id, $action)->assertJsonValidationErrors('comment');
            $this->answer($boss, $id, $action, comment: 'Why not')->assertNoContent();
            $this->as($asker['token'], 'GET', "/approvals/{$id}")->assertJsonPath('status', $status);
        }

        $id = $this->submit($asker);
        $this->as($asker['token'], 'POST', "/approvals/{$id}/actions", ['action' => 'comment', 'comment' => 'Please'])->assertNoContent();
        $this->as($other['token'], 'POST', "/approvals/{$id}/actions", ['action' => 'comment', 'comment' => 'Hi'])->assertNotFound();
        $this->as($other['token'], 'POST', "/approvals/{$id}/cancel")->assertNotFound();
        $this->as($asker['token'], 'POST', "/approvals/{$id}/cancel")->assertNoContent();
        $this->answer($boss, $id)->assertConflict();
        $this->as($this->admin['token'], 'GET', '/approvals?box=all&status=cancelled')->assertJsonCount(1, 'data');

        // History cannot be rewritten.
        $this->expectException(QueryException::class);
        $this->in(fn () => DB::table('core.approval_actions')->delete());
    }

    public function test_one_delegate_answers_in_the_name_of_who_lent(): void
    {
        [$asker, $boss, $deputy] = [$this->member('employee'), $this->member(), $this->member()];
        $this->add($this->pipeline([$this->step([$boss])]));
        $id = $this->submit($asker);
        $this->answer($deputy, $id)->assertForbidden();

        $loan = ['permissions' => ['approvals'], 'ends_at' => now()->addWeek()->toIso8601String(), 'reason' => 'Leave'];
        $this->as($boss['token'], 'POST', '/delegations', [...$loan, 'to_user_id' => $deputy['user']])->assertCreated();
        // Lent to the one asking, it still does not let them answer themselves.
        $this->as($boss['token'], 'POST', '/delegations', [...$loan, 'to_user_id' => $asker['user']])->assertCreated();
        $this->answer($asker, $id)->assertForbidden();

        // A lender whose company account is off lends nothing.
        $membership = DB::table('memberships')->where('login_email', $boss['email']);
        (clone $membership)->update(['status' => 'suspended']);
        $this->answer($deputy, $id)->assertForbidden();
        (clone $membership)->update(['status' => 'active']);

        $this->as($deputy['token'], 'GET', '/approvals')->assertJsonCount(1, 'data');
        $this->as($deputy['token'], 'GET', "/approvals/{$id}")->assertOk();
        $old = $this->submit($asker);
        $this->answer($boss, $old)->assertNoContent();
        // What the lender settled themselves stays theirs.
        $this->as($deputy['token'], 'GET', "/approvals/{$old}")->assertNotFound();
        $this->answer($deputy, $id)->assertNoContent();
        $this->as($asker['token'], 'GET', "/approvals/{$id}")->assertJsonPath('status', 'approved')
            ->assertJsonPath('actions.1.actor_id', $deputy['user'])->assertJsonPath('actions.1.on_behalf_of', $boss['user']);
    }

    public function test_an_unanswered_step_is_passed_on(): void
    {
        [$asker, $slow, $also, $next] = [$this->member('employee'), $this->member(), $this->member(), $this->member()];
        $this->add($this->pipeline([[
            ...$this->step([$slow, $also]), 'mode' => 'all',
            'escalate_after_hours' => 24, 'escalate_to' => [['type' => 'user', 'id' => $next['user']]],
        ]]));
        $id = $this->submit($asker);

        Artisan::call('approvals:escalate');
        $this->as($next['token'], 'GET', '/approvals')->assertJsonCount(0, 'data');

        $this->travel(25)->hours();
        Artisan::call('approvals:escalate');
        Artisan::call('approvals:escalate');
        $next['token'] = $this->signIn($next['email']);
        $asker['token'] = $this->signIn($asker['email']);
        $this->as($next['token'], 'GET', '/approvals')->assertJsonCount(1, 'data');
        // Their answer alone settles the step.
        $this->answer($next, $id)->assertNoContent();
        $this->as($asker['token'], 'GET', "/approvals/{$id}")->assertJsonPath('status', 'approved')
            ->assertJsonPath('actions.1.action', 'escalate')->assertJsonCount(3, 'actions');
    }

    public function test_a_request_that_could_never_be_answered_is_refused(): void
    {
        $asker = $this->member('employee');
        $refused = function (string $field, array $facts = [], ?string $subject = null) use ($asker): void {
            try {
                $this->submit($asker, $facts, $subject);
                $this->fail('It was accepted.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors());
            }
        };

        $refused('type');
        $pipeline = $this->add($this->pipeline([$this->step([$asker])]));
        $refused('type');

        $this->as($this->admin['token'], 'PUT', "/pipelines/{$pipeline}", $this->pipeline([$this->step([$this->admin])]))->assertNoContent();
        $subject = '0190a000-0000-7000-8000-000000000009';
        $this->submit($asker, [], $subject);
        $refused('subject_id', [], $subject);
    }

    /**
     * @param  list<array<string, string>>  $approvers  members, or ['role' => id]
     * @return array<string, mixed>
     */
    private function step(array $approvers): array
    {
        return ['name' => 'Check', 'mode' => 'any', 'approvers' => array_map(
            fn (array $who): array => isset($who['role']) ? ['type' => 'role', 'id' => $who['role']] : ['type' => 'user', 'id' => $who['user']],
            $approvers,
        )];
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function pipeline(array $steps, array $extra = []): array
    {
        return ['request_type' => 'leave', 'name' => 'Leave', 'steps' => $steps, ...$extra];
    }

    /** @param  array<string, mixed>  $pipeline */
    private function add(array $pipeline): string
    {
        return (string) $this->as($this->admin['token'], 'POST', '/pipelines', $pipeline)->assertCreated()->json('id');
    }

    /**
     * @param  array{user: string}  $asker
     * @param  array<string, mixed>  $facts
     */
    private function submit(array $asker, array $facts = [], ?string $subject = null): string
    {
        return $this->in(fn () => app(Approvals::class)->submit(
            'leave', 'Days off', $asker['user'], $facts, $subject === null ? null : 'leave', $subject,
        ));
    }

    /** @param  array{token: string}  $by */
    private function answer(array $by, string $id, string $action = 'approve', int $step = 0, ?string $comment = null): mixed
    {
        return $this->as($by['token'], 'POST', "/approvals/{$id}/actions", ['action' => $action, 'step' => $step, 'comment' => $comment]);
    }
}

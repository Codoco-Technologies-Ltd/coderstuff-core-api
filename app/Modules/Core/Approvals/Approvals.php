<?php

namespace App\Modules\Core\Approvals;

use App\Modules\Core\Events\Outbox;
use App\Modules\Core\Identity\Http\Problem;
use App\Modules\Core\Identity\Identity;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The one approval engine. A module submits a request here and hears the answer as ApprovalDecided; who is asked, in
 * what order, and what happens when nobody answers come from the company's pipelines.
 *
 * People are `core.users` ids throughout.
 *
 * @phpstan-type Who array{type: string, id: string}
 * @phpstan-type Step array{name: string, mode: string, approvers: list<Who>, escalate_after_hours?: int, escalate_to?: list<Who>}
 */
class Approvals
{
    /** The entry in a delegation's permissions that lends the right to answer requests. */
    public const DELEGATION = 'approvals';

    public function __construct(private readonly Identity $identity) {}

    /**
     * Which way a request would go, and who would be asked, without making one.
     *
     * @param  array<string, mixed>  $facts
     * @return array{pipeline_id: string, name: string, version: int, steps: list<array{name: string, mode: string, approvers: list<object>}>}|null
     */
    public function preview(string $type, array $facts, string $requester): ?array
    {
        $pipeline = $this->route($type, $facts);

        if ($pipeline === null) {
            return null;
        }

        return [
            'pipeline_id' => $pipeline->id, 'name' => $pipeline->name, 'version' => $pipeline->version,
            'steps' => array_map(fn (array $step): array => [
                'name' => $step['name'], 'mode' => $step['mode'],
                'approvers' => array_values(DB::table('core.users')->whereIn('id', $this->people($step['approvers'], $requester))
                    ->orderBy('name')->get(['id', 'name'])->all()),
            ], $this->steps($pipeline->steps)),
        ];
    }

    /**
     * Starts a request on the pipeline that matches it. Refused when none does, when a step would have nobody to ask,
     * or when the same record is already waiting.
     *
     * @param  array<string, mixed>  $facts  what routes look at, such as days or amount; amounts as strings
     */
    public function submit(
        string $type,
        string $title,
        string $requester,
        array $facts = [],
        ?string $subjectType = null,
        ?string $subjectId = null,
    ): string {
        try {
            return DB::transaction(function () use ($type, $title, $requester, $facts, $subjectType, $subjectId): string {
                $pipeline = $this->route($type, $facts);

                if ($pipeline === null) {
                    throw ValidationException::withMessages(['type' => __('identity.no_route')]);
                }

                $steps = $this->steps($pipeline->steps);

                if (! array_all($steps, fn (array $step): bool => $this->people($step['approvers'], $requester) !== [])) {
                    throw ValidationException::withMessages(['type' => __('identity.no_approver')]);
                }

                $id = (string) DB::table('core.approval_requests')->insertGetId([
                    'type' => $type, 'title' => $title, 'requested_by' => $requester, 'facts' => json_encode((object) $facts),
                    'subject_type' => $subjectType, 'subject_id' => $subjectId,
                    'pipeline_id' => $pipeline->id, 'pipeline_version' => $pipeline->version, 'steps' => $pipeline->steps,
                ]);
                $this->record($id, 0, 'submit', $requester);
                $this->start($id, $type, 0, $steps[0], $requester);

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['subject_id' => __('identity.already_waiting')]);
        }
    }

    /**
     * Approve, reject, return or comment. `$step` is the step the person saw, so an answer cannot land on a later one.
     *
     * @param  'approve'|'reject'|'return'|'comment'  $action
     */
    public function act(string $requestId, string $actor, int $step, string $action, ?string $comment = null): void
    {
        DB::transaction(function () use ($requestId, $actor, $step, $action, $comment): void {
            $request = $this->lock($requestId);

            if ($action === 'comment') {
                abort_unless($this->takesPart($requestId, $request->requested_by, $actor), 404);
                $this->record($requestId, $request->current_step, 'comment', $actor, comment: $comment);

                return;
            }

            abort_if($request->status !== 'pending' || $request->current_step !== $step, Problem::response(409, 'not_pending', 'not_pending'));
            $steps = $this->steps($request->steps);
            $asked = $this->place($requestId, $step, $steps[$step], $request->requested_by, $actor);
            abort_if($asked === null, Problem::response(403, 'forbidden', 'forbidden'));

            $for = $asked->user_id === $actor ? null : $asked->user_id;
            $this->record($requestId, $step, $action, $actor, $for, $comment);
            $this->audit("approval.{$action}", $requestId, $actor, $for, ['step' => $step, 'comment' => $comment]);

            if ($action !== 'approve') {
                $this->finish($request, $action === 'reject' ? 'rejected' : 'returned');

                return;
            }

            DB::table('core.approval_assignments')->where('request_id', $requestId)->where('step', $step)
                ->where('user_id', $asked->user_id)->update(['decided_at' => now()]);

            // Whoever it was escalated to decides the step alone; "all" waits for everyone still able to answer.
            if (! $asked->escalated && $steps[$step]['mode'] === 'all'
                && $this->stillWaiting($requestId, $step, $this->eligible($steps[$step], false, $request->requested_by))) {
                return;
            }

            isset($steps[$step + 1])
                ? $this->start($requestId, $request->type, $step + 1, $steps[$step + 1], $request->requested_by)
                : $this->finish($request, 'approved');
        });
    }

    /** Whether this person could approve, reject or return it now. */
    public function mayAnswer(string $requestId, string $actor): bool
    {
        /** @var object{status: string, current_step: int, steps: string, requested_by: string}|null $request */
        $request = DB::table('core.approval_requests')->where('id', $requestId)->first(['status', 'current_step', 'steps', 'requested_by']);

        return $request !== null && $request->status === 'pending' && $this->place(
            $requestId, $request->current_step, $this->steps($request->steps)[$request->current_step], $request->requested_by, $actor,
        ) !== null;
    }

    /**
     * What these users and roles are called.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public function names(array $ids): array
    {
        return [
            ...DB::table('core.users')->whereIn('id', $ids)->pluck('name', 'id')->all(),
            ...DB::table('core.roles')->whereIn('id', $ids)->pluck('name', 'id')->all(),
        ];
    }

    /**
     * The place this person can answer from: their own, then one lent to them. Nobody answers their own request, not
     * even for someone else, and being asked when the step started is not enough if it no longer asks them.
     *
     * @param  Step  $step
     * @return object{user_id: string, escalated: bool}|null
     */
    private function place(string $requestId, int $index, array $step, string $requester, string $actor): ?object
    {
        if ($actor === $requester) {
            return null;
        }

        /** @var object{user_id: string, escalated: bool}|null $asked */
        $asked = DB::table('core.approval_assignments')->where('request_id', $requestId)->where('step', $index)
            ->whereNull('decided_at')->whereIn('user_id', [$actor, ...$this->lenders($actor)])
            ->orderByRaw('user_id = ? DESC', [$actor])->orderBy('user_id')->first(['user_id', 'escalated']);

        return $asked !== null && in_array($asked->user_id, $this->eligible($step, $asked->escalated, $requester), true) ? $asked : null;
    }

    /** Withdrawn by whoever asked, or by an administrator when it is stuck. The caller decides who may. */
    public function cancel(string $requestId, string $actor, ?string $comment = null): void
    {
        DB::transaction(function () use ($requestId, $actor, $comment): void {
            $request = $this->lock($requestId);
            abort_if($request->status !== 'pending', Problem::response(409, 'not_pending', 'not_pending'));
            $this->record($requestId, $request->current_step, 'cancel', $actor, comment: $comment);
            $this->audit('approval.cancel', $requestId, $actor, null, ['comment' => $comment]);
            $this->finish($request, 'cancelled');
        });
    }

    /** Asks the next people for every request nobody answered in time. Run inside a company. */
    public function escalate(): int
    {
        $due = DB::table('core.approval_requests')->where('status', 'pending')->where('escalate_at', '<=', now())->pluck('id');

        foreach ($due as $id) {
            DB::transaction(function () use ($id): void {
                $request = $this->lock((string) $id);

                // Answered between the list and the lock.
                if ($request->status !== 'pending' || $request->escalate_at === null) {
                    return;
                }

                $step = $request->current_step;
                $to = $this->people($this->steps($request->steps)[$step]['escalate_to'] ?? [], $request->requested_by);

                // Nobody to pass it to just now: it stays due, and the next run tries again.
                if ($to === []) {
                    return;
                }

                DB::table('core.approval_assignments')->upsert(
                    array_map(fn (string $user): array => [
                        'request_id' => $request->id, 'step' => $step, 'user_id' => $user, 'escalated' => true, 'decided_at' => null,
                    ], $to),
                    ['request_id', 'step', 'user_id'], ['escalated', 'decided_at'],
                );
                DB::table('core.approval_requests')->where('id', $request->id)->update(['escalate_at' => null, 'updated_at' => now()]);
                $this->record($request->id, $step, 'escalate', null);
                $this->assigned($request->id, $request->type, $step, $to, $request->requested_by, true);
            });
        }

        return $due->count();
    }

    /**
     * Who has lent this person the answering of their requests.
     *
     * @return list<string>
     */
    public function lenders(string $user): array
    {
        return $this->members(DB::table('core.delegations as d')->join('core.users as giver', 'giver.id', '=', 'd.from_user_id')
            ->where('d.to_user_id', $user)->where('giver.status', 'active')
            ->whereRaw('d.permissions @> ?::jsonb', [json_encode([self::DELEGATION])])
            ->whereNull('d.revoked_at')->where('d.starts_at', '<=', now())->where('d.ends_at', '>', now())
            ->distinct()->pluck('giver.account_id', 'd.from_user_id')->all());
    }

    /** Whether someone asked, asked for it, or stands in for one asked: who may see a request and speak on it. */
    public function takesPart(string $requestId, string $requester, string $user): bool
    {
        return $requester === $user
            || DB::table('core.approval_assignments')->where('request_id', $requestId)->where('user_id', $user)->exists()
            || DB::table('core.approval_actions')->where('request_id', $requestId)->where('actor_id', $user)->exists()
            || DB::table('core.approval_assignments as a')->join('core.approval_requests as r', 'r.id', '=', 'a.request_id')
                ->where('a.request_id', $requestId)->where('r.status', 'pending')->whereColumn('a.step', 'r.current_step')
                ->whereNull('a.decided_at')->whereIn('a.user_id', $this->lenders($user))->exists();
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return object{id: string, name: string, version: int, steps: string}|null
     */
    private function route(string $type, array $facts): ?object
    {
        /** @var object{id: string, name: string, version: int, steps: string}|null */
        return DB::table('core.approval_pipelines')->where('request_type', $type)->where('is_active', true)
            ->orderBy('priority')->orderBy('name')->orderBy('id')->get()
            ->first(fn (object $pipeline): bool => Conditions::match(json_decode((string) ((array) $pipeline)['conditions'], true), $facts));
    }

    /** @return list<Step> */
    private function steps(string $json): array
    {
        /** @var list<Step> */
        return json_decode($json, true);
    }

    /**
     * The people a list of approvers means right now, never the requester. A role counts only where it is held
     * company-wide: nothing yet says which unit a requester belongs to.
     *
     * @param  list<Who>  $approvers
     * @return list<string>
     */
    private function people(array $approvers, string $requester): array
    {
        $named = fn (string $type): array => array_column(array_filter($approvers, fn (array $who): bool => $who['type'] === $type), 'id');

        return $this->members(DB::table('core.users')->where('status', 'active')->where('id', '!=', $requester)
            ->where(fn (Builder $query) => $query->whereIn('id', $named('user'))->orWhereExists(
                fn (Builder $held) => $held->from('core.role_assignments')->whereColumn('core.role_assignments.user_id', 'core.users.id')
                    ->whereIn('role_id', $named('role'))->where('units', '[]')
                    ->where(fn (Builder $current) => $current->whereNull('expires_at')->orWhere('expires_at', '>', now())),
            ))->pluck('account_id', 'id')->all());
    }

    /**
     * Someone whose company account is off answers nothing and lends nothing. That is recorded centrally.
     *
     * @param  array<string, string>  $accounts  user id => account id
     * @return list<string> the user ids still members
     */
    private function members(array $accounts): array
    {
        $current = $this->identity->members()->whereIn('memberships.account_id', array_values($accounts))->pluck('memberships.account_id')->all();

        return array_keys(array_intersect($accounts, $current));
    }

    /** @param  Step  $step */
    private function start(string $requestId, string $type, int $index, array $step, string $requester): void
    {
        $people = $this->people($step['approvers'], $requester);
        DB::table('core.approval_assignments')->insert(array_map(
            fn (string $user): array => ['request_id' => $requestId, 'step' => $index, 'user_id' => $user], $people,
        ));
        DB::table('core.approval_requests')->where('id', $requestId)->update([
            'current_step' => $index, 'updated_at' => now(),
            // With nobody to ask there is nothing to wait for.
            'escalate_at' => isset($step['escalate_after_hours']) ? now()->addHours($people === [] ? 0 : $step['escalate_after_hours']) : null,
        ]);
        $this->assigned($requestId, $type, $index, $people, $requester, false);
    }

    /** @param  list<string>  $people */
    private function assigned(string $requestId, string $type, int $step, array $people, string $requester, bool $escalated): void
    {
        if ($people === []) {
            return;
        }

        Outbox::record('approval.assigned', 1, [
            'request_id' => $requestId, 'request_type' => $type, 'step' => $step, 'user_ids' => $people,
            'requested_by' => $requester, 'escalated' => $escalated,
        ]);
    }

    /**
     * @param  Step  $step
     * @return list<string> who the step asks as things stand
     */
    private function eligible(array $step, bool $escalated, string $requester): array
    {
        return $this->people([...$step['approvers'], ...($escalated ? $step['escalate_to'] ?? [] : [])], $requester);
    }

    /** @param  list<string>  $eligible */
    private function stillWaiting(string $requestId, int $step, array $eligible): bool
    {
        return DB::table('core.approval_assignments')->where('request_id', $requestId)->where('step', $step)
            ->where('escalated', false)->whereNull('decided_at')->whereIn('user_id', $eligible)->exists();
    }

    /** @param  object{id: string, type: string, requested_by: string, subject_type: ?string, subject_id: ?string}  $request */
    private function finish(object $request, string $status): void
    {
        DB::table('core.approval_requests')->where('id', $request->id)->update([
            'status' => $status, 'escalate_at' => null, 'decided_at' => now(), 'updated_at' => now(),
        ]);
        event(new ApprovalDecided($request->id, $request->type, $request->subject_type, $request->subject_id, $status));
        Outbox::record('approval.decided', 1, [
            'request_id' => $request->id, 'request_type' => $request->type,
            'subject_type' => $request->subject_type, 'subject_id' => $request->subject_id, 'status' => $status,
            'requested_by' => $request->requested_by,
        ]);
    }

    /**
     * @return object{id: string, type: string, status: string, current_step: int, steps: string, requested_by: string,
     *     subject_type: ?string, subject_id: ?string, escalate_at: ?string}
     */
    private function lock(string $requestId): object
    {
        $request = Str::isUuid($requestId) ? DB::table('core.approval_requests')->where('id', $requestId)->lockForUpdate()->first() : null;
        abort_if($request === null, 404);

        /** @var object{id: string, type: string, status: string, current_step: int, steps: string, requested_by: string, subject_type: ?string, subject_id: ?string, escalate_at: ?string} */
        return $request;
    }

    private function record(string $requestId, int $step, string $action, ?string $actor, ?string $for = null, ?string $comment = null): void
    {
        DB::table('core.approval_actions')->insert([
            'request_id' => $requestId, 'step' => $step, 'action' => $action, 'actor_id' => $actor,
            'on_behalf_of' => $for, 'comment' => $comment,
        ]);
    }

    /** @param  array<string, mixed>  $after */
    private function audit(string $action, string $requestId, string $actor, ?string $for, array $after): void
    {
        // The log speaks of accounts.
        $account = fn (?string $user): ?string => $user === null ? null : DB::table('core.users')->where('id', $user)->value('account_id');

        DB::table('core.audit_log')->insert([
            'actor_type' => 'account', 'actor_id' => $account($actor), 'on_behalf_of' => $account($for),
            'action' => $action, 'target' => $requestId, 'after' => json_encode($after), 'ip' => request()->ip(),
        ]);
    }
}

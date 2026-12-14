<?php

namespace App\Modules\Core\Approvals\Http;

use App\Modules\Core\Access\Grants;
use App\Modules\Core\Approvals\Approvals;
use App\Modules\Core\Identity\Http\Problem;
use App\Modules\Core\Identity\SignedIn;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The inbox and the requests themselves. Open to every member: what each sees and may do comes from being asked, or
 * having asked. Modules start requests in code, so none is created here.
 */
class RequestController
{
    private const COLUMNS = [
        'r.id', 'r.type', 'r.title', 'r.subject_type', 'r.subject_id', 'r.status', 'r.current_step', 'r.requested_by',
        'u.name as requested_by_name', 'r.created_at', 'r.decided_at',
    ];

    public function __construct(private readonly Approvals $approvals, private readonly Grants $grants) {}

    /** `box`: waiting for me (the default), sent by me, or everyone's for those who may see them. */
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'box' => [Rule::in(['inbox', 'sent', 'all'])],
            'status' => [Rule::in(['pending', 'approved', 'rejected', 'returned', 'cancelled'])],
            'type' => ['string', 'max:60'],
        ]);
        $box = $input['box'] ?? 'inbox';
        abort_if($box === 'all' && ! $this->may('core.approval.view'), Problem::response(403, 'forbidden', 'forbidden'));
        $me = $this->me();

        return new JsonResponse($this->requests()
            ->when($box === 'sent', fn (Builder $query) => $query->where('r.requested_by', $me))
            ->when($box === 'inbox', fn (Builder $query) => $query->where('r.status', 'pending')->where('r.requested_by', '!=', $me)
                ->whereExists(fn (Builder $asked) => $asked->from('core.approval_assignments as a')
                    ->whereColumn('a.request_id', 'r.id')->whereColumn('a.step', 'r.current_step')->whereNull('a.decided_at')
                    ->whereIn('a.user_id', [$me, ...$this->approvals->lenders($me)])))
            ->when($input['status'] ?? null, fn (Builder $query, string $status) => $query->where('r.status', $status))
            ->when($input['type'] ?? null, fn (Builder $query, string $type) => $query->where('r.type', $type))
            ->orderByDesc('r.id')->paginate(50));
    }

    public function show(string $approval): JsonResponse
    {
        abort_unless(Str::isUuid($approval), 404);
        $found = $this->requests()->where('r.id', $approval)->addSelect('r.facts', 'r.steps')->first();
        abort_if($found === null, 404);
        /** @var object{id: string, facts: string, steps: string, requested_by: string} $found */
        $me = $this->me();
        abort_unless($this->may('core.approval.view') || $this->approvals->takesPart($found->id, $found->requested_by, $me), 404);

        return new JsonResponse([
            ...(array) $found,
            'facts' => json_decode($found->facts),
            'steps' => array_column(json_decode($found->steps, true), 'name'),
            'assignments' => DB::table('core.approval_assignments as a')->join('core.users as u', 'u.id', '=', 'a.user_id')
                ->where('a.request_id', $found->id)->orderBy('a.step')->orderBy('u.name')
                ->get(['a.step', 'a.user_id', 'u.name', 'a.escalated', 'a.decided_at']),
            'actions' => DB::table('core.approval_actions as x')
                ->leftJoin('core.users as u', 'u.id', '=', 'x.actor_id')
                ->leftJoin('core.users as f', 'f.id', '=', 'x.on_behalf_of')
                ->where('x.request_id', $found->id)->orderBy('x.id')
                ->get(['x.step', 'x.action', 'x.actor_id', 'u.name as actor_name', 'x.on_behalf_of', 'f.name as on_behalf_of_name', 'x.comment', 'x.created_at']),
        ]);
    }

    public function act(Request $request, string $approval): Response
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject', 'return', 'comment'])],
            'step' => ['required_unless:action,comment', 'integer', 'min:0'],
            // Turning something down, or sending it back, says why.
            'comment' => ['required_unless:action,approve', 'nullable', 'string', 'max:2000'],
        ]);
        $this->approvals->act($approval, $this->me(), (int) ($input['step'] ?? 0), $input['action'], $input['comment'] ?? null);

        return response()->noContent();
    }

    /** Whoever asked withdraws it; someone who may cancel can clear one that is stuck. */
    public function cancel(Request $request, string $approval): Response
    {
        $comment = $request->validate(['comment' => ['nullable', 'string', 'max:2000']])['comment'] ?? null;
        abort_unless(Str::isUuid($approval), 404);
        $requester = DB::table('core.approval_requests')->where('id', $approval)->value('requested_by');
        $me = $this->me();
        abort_unless($requester === $me || $this->may('core.approval.cancel'), 404);
        $this->approvals->cancel($approval, $me, $comment);

        return response()->noContent();
    }

    private function requests(): Builder
    {
        return DB::table('core.approval_requests as r')->join('core.users as u', 'u.id', '=', 'r.requested_by')->select(self::COLUMNS);
    }

    private function me(): string
    {
        $id = DB::table('core.users')->where('account_id', SignedIn::current()->accountId)->where('status', 'active')->value('id');
        abort_unless(is_string($id), Problem::response(403, 'forbidden', 'forbidden'));

        return $id;
    }

    private function may(string $permission): bool
    {
        return $this->grants->companyWide($this->grants->of(SignedIn::current())[$permission] ?? []);
    }
}

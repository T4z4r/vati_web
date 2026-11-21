<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\LoanInstallment;
use App\Models\MemberGroup;
use App\Models\Payment;
use App\Models\User;
use App\Services\ExportService;
use App\Services\GroupDeletionService;
use App\Services\NumberGeneratorService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class GroupController extends Controller
{
    public function index(Request $request)
    {
        $groups = $this->filteredQuery($request)->withCount(['members', 'loans'])->orderByRaw("CASE WHEN meeting_day IS NULL OR meeting_day = '' THEN 2 ELSE 1 END ASC, CASE meeting_day WHEN 'Monday' THEN 1 WHEN 'Tuesday' THEN 2 WHEN 'Wednesday' THEN 3 WHEN 'Thursday' THEN 4 WHEN 'Friday' THEN 5 WHEN 'Saturday' THEN 6 WHEN 'Sunday' THEN 7 ELSE 8 END ASC, meeting_time ASC, group_name ASC")->paginate(20)->withQueryString();

        return view('admin.groups.index', ['groups' => $groups, 'stats' => $this->listingStats($request)]);
    }

    private function listingStats(Request $request): array
    {
        $query = $this->filteredQuery($request);
        $groups = (clone $query)->toBase()->get();
        $total = $groups->count();
        $active = (clone $query)->toBase()->where('status', true)->count();

        return [
            'total' => $total,
            'active' => $active,
            'activeShare' => $total > 0 ? round($active / $total * 100, 1) : 0.0,
            'members' => (int) $groups->sum('members_count'),
            'loans' => (int) $groups->sum('loans_count'),
        ];
    }

    private function filteredQuery(Request $request)
    {
        return MemberGroup::with(['branch', 'loanOfficer'])->withCount(['members', 'loans'])
            ->officerAssigned($request->user())
            ->when($this->branchId($request), fn ($q, $id) => $q->where('branch_id', $id))
            ->when($request->search, fn ($q, $value) => $q->where(fn ($q) => $q->where('group_name', 'like', "%{$value}%")->orWhere('group_code', 'like', "%{$value}%")));
    }

    public function export(Request $request, ExportService $exporter, string $format)
    {
        $rows = $this->filteredQuery($request)->latest()->get()->map(fn (MemberGroup $group) => [
            'group_code' => $group->group_code,
            'group_name' => $group->group_name,
            'branch' => $group->branch?->branch_name,
            'meeting' => $group->meeting_day ? trim($group->meeting_day.($group->meeting_time ? ' '.substr($group->meeting_time, 0, 5) : '')) : '-',
            'loan_officer' => $group->loanOfficer?->name ?? '-',
            'members_count' => $group->members_count,
            'loans_count' => $group->loans_count,
            'status' => $group->status ? 'Active' : 'Inactive',
        ])->values()->all();

        return $exporter->export(
            'Krismo Member Groups List',
            ['Group Code', 'Group Name', 'Branch', 'Meeting', 'Loan Officer', 'Members', 'Loans', 'Status'],
            $rows,
            'KRISMO-groups-'.now()->format('Ymd-His'),
            $format
        );
    }

    public function create(Request $request)
    {
        return view('admin.groups.create', $this->formData($request, new MemberGroup));
    }

    public function store(Request $request, NumberGeneratorService $numbers)
    {
        $data = $this->data($request);
        $group = MemberGroup::create([...$data, 'group_code' => $numbers->group()]);

        return redirect()->route('admin.groups.show', $group)->with('success', 'Group created successfully.');
    }

    public function show(Request $request, MemberGroup $group)
    {
        abort_unless($group->isOfficerAssigned($request->user()), 404);

        $group->load(['branch', 'loanOfficer'])->loadCount(['members', 'loans', 'loanApplications', 'visits', 'collections']);
        $nextCollection = LoanInstallment::query()
            ->join('loans', 'loans.id', '=', 'loan_installments.loan_id')
            ->whereIn('loans.member_id', $group->members()->select('members.id'))
            ->whereIn('loans.status', ['active', 'overdue'])
            ->whereNotIn('loan_installments.status', ['paid', 'waived'])
            ->whereRaw('total_due - total_paid - interest_exemption > 0')
            ->selectRaw('loans.member_id, due_date, SUM(total_due - total_paid - interest_exemption) as amount')
            ->groupBy('loans.member_id', 'due_date')
            ->orderBy('due_date')
            ->get()
            ->groupBy('member_id')
            ->sum(fn ($dates) => (float) $dates->first()->amount);
        $members = $group->members()
            ->withCount([
                'loans as current_loans_count' => fn ($query) => $query->whereIn('status', ['pending_disbursement', 'active', 'overdue']),
            ])
            ->withSum([
                'loans as outstanding_loan_balance' => fn ($query) => $query->whereIn('status', ['pending_disbursement', 'active', 'overdue']),
            ], 'total_balance')
            ->addSelect(['next_repayment_date' => LoanInstallment::query()
                ->selectRaw('MIN(due_date)')
                ->whereNotIn('status', ['paid', 'waived'])
                ->whereRaw('total_due - total_paid - interest_exemption > 0')
                ->whereHas('loan', fn ($query) => $query
                    ->whereColumn('loans.member_id', 'members.id')
                    ->whereIn('status', ['active', 'overdue']))])
            ->latest()
            ->limit(20)
            ->get();

        $loans = $group->loans()
            ->with(['member', 'product'])
            ->withOverdueStatus()
            ->latest()
            ->limit(10)
            ->get();
        $overdueLoans = $group->loans()
            ->overdue()
            ->with(['member', 'product'])
            ->latest()
            ->get();
        $todayRepaymentQuery = LoanInstallment::query()
            ->whereDate('due_date', today())
            ->whereHas('loan', fn ($query) => $query
                ->where('group_id', $group->id)
                ->whereIn('status', ['active', 'overdue']));
        $todayRepayments = (clone $todayRepaymentQuery)
            ->with(['loan.member'])
            ->orderBy('loan_id')
            ->orderBy('installment_number')
            ->get();
        $todayExpected = (float) (clone $todayRepaymentQuery)->sum('total_due');
        $todayInstallmentPaid = (float) (clone $todayRepaymentQuery)->sum('total_paid');
        $todayOutstanding = (float) (clone $todayRepaymentQuery)
            ->selectRaw('COALESCE(SUM(CASE WHEN total_due - total_paid - interest_exemption > 0
                THEN total_due - total_paid - interest_exemption ELSE 0 END), 0) as total')
            ->value('total');
        $todayCollected = (float) Payment::query()
            ->whereIn('loan_id', $group->loans()->select('id'))
            ->where('status', 'posted')
            ->whereBetween('paid_at', [today()->startOfDay(), today()->endOfDay()])
            ->sum('amount');

        return view('admin.groups.show', [
            'group' => $group,
            'members' => $members,
            'nextCollection' => $nextCollection,
            'loans' => $loans,
            'overdueLoans' => $overdueLoans,
            'applications' => $group->loanApplications()->with(['member', 'product'])->latest()->limit(10)->get(),
            'visits' => $group->visits()->with('user')->latest('visit_date')->limit(10)->get(),
            'collections' => $group->collections()->with('meeting')->latest('collection_date')->limit(10)->get(),
            'todayRepayments' => $todayRepayments,
            'todayExpected' => $todayExpected,
            'todayInstallmentPaid' => $todayInstallmentPaid,
            'todayOutstanding' => $todayOutstanding,
            'todayCollected' => $todayCollected,
        ]);
    }

    public function edit(Request $request, MemberGroup $group)
    {
        return view('admin.groups.create', $this->formData($request, $group));
    }

    public function update(Request $request, MemberGroup $group)
    {
        $group->update($this->data($request, true));

        return redirect()->route('admin.groups.show', $group)->with('success', 'Group updated successfully.');
    }

    public function destroy(Request $request, MemberGroup $group, GroupDeletionService $service)
    {
        abort_unless($group->isOfficerAssigned($request->user()), 404);

        try {
            $service->forceDelete($group);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.groups.index')->with('success', 'Group deleted.');
    }

    private function branchId(Request $request): ?int
    {
        $user = $request->user();

        return $user->hasAnyRole(['super_admin', 'head_office_admin']) ? ($request->integer('branch_id') ?: null) : $user->branch_id;
    }

    private function data(Request $request, bool $editing = false): array
    {
        return $request->validate([
            'branch_id' => ['required', 'exists:branches,id'],
            'group_name' => ['required', 'max:150'],
            'meeting_day' => ['nullable', Rule::in(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'])],
            'meeting_time' => ['nullable'],
            'location' => ['nullable', 'max:255'],
            'ward' => ['nullable', 'max:100'],
            'district' => ['nullable', 'max:100'],
            'region' => ['nullable', 'max:100'],
            'loan_officer_id' => ['nullable', 'exists:users,id'],
            'status' => [$editing ? 'required' : 'nullable', 'boolean'],
        ]);
    }

    private function formData(Request $request, MemberGroup $group): array
    {
        return [
            'group' => $group,
            'branches' => Branch::where('status', true)->when($this->branchId($request), fn ($q, $id) => $q->whereKey($id))->get(),
            'officers' => User::role('loan_officer')->where('status', true)->orderBy('name')->get(),
        ];
    }
}

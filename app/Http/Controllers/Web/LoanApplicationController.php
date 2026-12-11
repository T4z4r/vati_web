<?php

namespace App\Http\Controllers\Web;

use App\Enums\ApplicationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\OnboardLoanApplicationRequest;
use App\Http\Requests\UpdateLoanApplicationRequest;
use App\Models\LoanApplication;
use App\Models\LoanProduct;
use App\Models\Member;
use App\Services\ApplicationComplianceService;
use App\Services\ApplicationDetailService;
use App\Services\ExportService;
use App\Services\LoanApprovalService;
use App\Services\LoanCalculatorService;
use App\Services\HolidayScheduleService;
use App\Services\MemberLoanSequenceService;
use App\Services\MissingLoanService;
use App\Services\OnboardingService;
use App\Services\SecurityDeductionCorrectionService;
use App\Services\VatCorrectionService;
use Barryvdh\DomPDF\Facade\Pdf;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LoanApplicationController extends Controller
{
    private const REVIEW_STATUSES = ['submitted', 'lo_review', 'abm_review', 'bm_review', 'credit_review'];

    private const STATUS_TABS = [
        'draft' => 'Draft',
        'submitted' => 'Submitted',
        'lo_review' => 'Lo Review',
        'abm_review' => 'Abm Review',
        'bm_review' => 'Bm Review',
        'credit_review' => 'Credit Review',
        'recommended' => 'Recommended',
        'approved' => 'Approved',
        'disbursement_pending' => 'Disbursement Pending',
        'disbursed' => 'Disbursed',
        'returned' => 'Returned',
        'reverted' => 'Reverted',
        'rejected' => 'Rejected',
        'cancelled' => 'Cancelled',
    ];

    public function index(Request $request)
    {
        $activeStatus = $this->activeStatus($request);
        $applications = $this->filteredQuery($request)->latest()->paginate(20)->withQueryString();

        return view('admin.loan-applications.index', [
            'applications' => $applications,
            'statusTabs' => $this->statusTabs($request),
            'activeStatus' => $activeStatus ?? '',
            'stats' => $this->listingStats($request),
            'missingLoanReport' => null,
        ]);
    }

    /**
     * List applications that reached an approved status without a loan account.
     */
    public function checkMissingLoans(Request $request, MissingLoanService $service)
    {
        return $this->missingLoanReport($request, $service->run($this->branchId($request)));
    }

    /**
     * Open the loan accounts those applications should have been given.
     */
    public function createMissingLoans(Request $request, MissingLoanService $service)
    {
        $branchId = $this->branchId($request);
        $result = $service->run($branchId, true);

        activity()
            ->causedBy($request->user())
            ->withProperties([
                'branch_id' => $branchId,
                'missing' => $result['missing'],
                'created' => $result['created'],
                'failed' => $result['failed'],
            ])
            ->log('Loan accounts opened for loan applications missing one');

        return $this->missingLoanReport($request, $result);
    }

    private function missingLoanReport(Request $request, array $report)
    {
        $applications = $this->filteredQuery($request)->latest()->paginate(20)->withQueryString();

        return view('admin.loan-applications.index', [
            'applications' => $applications,
            'statusTabs' => $this->statusTabs($request),
            'activeStatus' => $this->activeStatus($request) ?? '',
            'stats' => $this->listingStats($request),
            'missingLoanReport' => $report,
        ]);
    }

    private function listingStats(Request $request): array
    {
        $query = $this->baseQuery($request);
        $total = (clone $query)->toBase()->count();

        return [
            'total' => $total,
            'inReview' => (clone $query)->whereIn('status', self::REVIEW_STATUSES)->toBase()->count(),
            'approved' => (clone $query)->where('status', ApplicationStatus::APPROVED->value)->toBase()->count(),
            'requested' => (float) ((clone $query)->toBase()->sum('requested_amount') ?? 0),
        ];
    }

    private function filteredQuery(Request $request, bool $applyStatus = true)
    {
        return $this->baseQuery($request)->when($applyStatus ? $this->activeStatus($request) : null, fn ($q, $v) => $q->where('status', $v))->when($request->search, fn ($q, $v) => $q->where(fn ($q) => $q->where('application_number', 'like', "%{$v}%")->orWhereHas('member', fn ($m) => $m->where('first_name', 'like', "%{$v}%")->orWhere('last_name', 'like', "%{$v}%"))));
    }

    private function baseQuery(Request $request)
    {
        return LoanApplication::with(['member', 'product', 'group', 'loan'])->when($this->branchId($request), fn ($q, $id) => $q->where('branch_id', $id));
    }

    private function activeStatus(Request $request): ?string
    {
        $status = (string) $request->query('status', '');

        return ApplicationStatus::tryFrom($status) ? $status : null;
    }

    private function statusTabs(Request $request): array
    {
        $counts = $this->filteredQuery($request, false)
            ->toBase()
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $tabs = [['key' => '', 'label' => 'All', 'count' => (int) $counts->sum()]];

        foreach (self::STATUS_TABS as $key => $label) {
            $tabs[] = ['key' => $key, 'label' => $label, 'count' => (int) $counts->get($key, 0)];
        }

        return $tabs;
    }

    public function exportList(Request $request, ExportService $exporter, string $format)
    {
        $rows = $this->filteredQuery($request)->latest()->get()->map(fn (LoanApplication $application) => [
            'application_number' => $application->application_number,
            'member' => trim("{$application->member?->first_name} {$application->member?->last_name}"),
            'group' => $application->group?->group_name,
            'product' => $application->product?->name,
            'requested_amount' => 'TZS '.number_format((float) $application->requested_amount),
            'duration' => $application->duration_months.' months',
            'created' => $application->created_at->format('d M Y'),
            'status' => str_replace('_', ' ', $application->status->value ?? $application->status),
        ])->values()->all();

        return $exporter->export(
            'VATI Loan Applications List',
            ['Application No', 'Member', 'Group', 'Product', 'Requested Amount', 'Duration', 'Created', 'Status'],
            $rows,
            'VATI-loan-applications-'.now()->format('Ymd-His'),
            $format
        );
    }

    public function correctRepayments(Request $request, VatCorrectionService $service)
    {
        $branchId = $this->branchId($request);

        try {
            $result = $service->correct($branchId, true);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        activity()
            ->causedBy($request->user())
            ->withProperties([
                'branch_id' => $branchId,
                'applications' => $result['applications'],
                'loans' => $result['loans'],
                'repayment' => $result['repayment'],
                'schedule' => $result['schedule'],
            ])
            ->log('Loan application repayment values autocorrected');

        return back()->with('success', $result['message']);
    }

    public function correctSecurityCredit(Request $request, LoanApplication $loanApplication, SecurityDeductionCorrectionService $service)
    {
        try {
            $result = $service->correct($loanApplication);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        activity()
            ->causedBy($request->user())
            ->performedOn($loanApplication)
            ->withProperties([
                'security_credit_applied' => $result['security_credit_applied'],
                'application_receivable' => $result['application']['new_amount_receivable'],
                'loan_receivable' => $result['loan']['new_amount_receivable'] ?? null,
            ])
            ->log('Security credit applied to loan application');

        return redirect()->route('admin.loan-applications.show', $loanApplication)
            ->with('success', 'Available security credit was applied to this loan application.');
    }

    public function create(Request $request)
    {
        return view('admin.loan-applications.form', $this->formData($request, new LoanApplication, $request->integer('member_id')));
    }

    public function store(OnboardLoanApplicationRequest $request, OnboardingService $service)
    {
        try {
            $application = $service->loanApplication($request->validated(), $request->user());
        } catch (DomainException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.loan-applications.show', $application)->with('success', 'Loan application created.');
    }

    public function edit(Request $request, LoanApplication $loanApplication)
    {
        abort_unless(in_array($loanApplication->status, [ApplicationStatus::DRAFT, ApplicationStatus::SUBMITTED, ApplicationStatus::REVERTED], true), 409, 'Only draft, submitted, or reverted applications can be edited.');
        $loanApplication->load('assessment', 'utilizations', 'guarantors', 'groupWitnesses');

        return view('admin.loan-applications.form', $this->formData($request, $loanApplication, $loanApplication->member_id));
    }

    public function update(UpdateLoanApplicationRequest $request, LoanApplication $loanApplication, OnboardingService $service)
    {
        try {
            $service->updateLoanApplication($loanApplication, $request->validated(), $request->user());
        } catch (DomainException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.loan-applications.show', $loanApplication)->with('success', 'Draft loan application updated.');
    }

    public function show(LoanApplication $loanApplication, LoanCalculatorService $calculator, SecurityDeductionCorrectionService $securityCorrection, HolidayScheduleService $holidaySchedules, MemberLoanSequenceService $loanSequences)
    {
        $loanApplication->load([
            'member.kyc', 'member.nominees', 'member.familyMembers', 'member.securityAccount', 'member.assets.assetType',
            'member.branch.area.region', 'member.group.loanOfficer', 'member.activeGroupMembership',
            'product', 'group.loanOfficer', 'branch.area.region', 'assessment', 'utilizations',
            'approvals.user', 'groupWitnesses.member', 'loan.disbursement', 'loan.holidayRepaymentAdjustments', 'loan.installments', 'term', 'guarantors',
            'documents.uploader', 'documents.verifier', 'cancellation', 'assignedCreditOfficer', 'latestCreditReview.reviewer',
        ]);
        if ($loanApplication->loan && $loanApplication->loan->installments->isNotEmpty()) {
            $holidaySchedules->correct($loanApplication->loan, false, true);
            $holidaySchedules->ensureHolidayInterestOnFinalUnpaidInstallment($loanApplication->loan);
            $holidaySchedules->normalizeHolidayInterestAllocation($loanApplication->loan);
            $loanApplication->load(['loan.holidayRepaymentAdjustments', 'loan.installments']);
        }
        $used = $loanApplication->groupWitnesses->pluck('member_id')->push($loanApplication->member_id);
        $eligible = $loanApplication->group->members()->where('status', 'active')->whereNotIn('id', $used)->whereHas('activeGroupMembership', fn ($q) => $q->where('group_id', $loanApplication->group_id))->orderBy('first_name')->get();
        $securityCredit = (float) ($loanApplication->member?->securityAccount?->balance ?? 0);
        $figures = $calculator->calculate($loanApplication->product, (float) $loanApplication->requested_amount, (int) $loanApplication->duration_months, $securityCredit);
        if ($loanApplication->loan) {
            $figures['security_amount'] = (float) ($loanApplication->loan->calc_security_amount ?? $loanApplication->calc_security_amount ?? $figures['security_amount']);
            $figures['security_deduction'] = (float) $loanApplication->loan->security_deduction;
            $figures['security_credit_applied'] = max(0, $figures['security_amount'] - $figures['security_deduction']);
            $figures['amount_receivable'] = (float) ($loanApplication->loan->calc_amount_receivable ?? $loanApplication->calc_amount_receivable ?? $figures['amount_receivable']);
        }
        $securityCreditCorrection = $securityCorrection->estimate($loanApplication);
        $previousLoanQuery = $loanApplication->member->loans()
            ->whereHas('disbursement')
            ->when($loanApplication->loan, fn ($query, $loan) => $query->where('id', '!=', $loan->id))
            ->orderByDesc('disbursement_date')
            ->orderByDesc('id');
        $previousLoan = $previousLoanQuery->first();
        $installmentCount = $figures['installment_count'];
        $repaymentDuration = (int) ($loanApplication->recommended_duration_months ?: $loanApplication->duration_months);
        $expectedRepaymentWeeks = $loanApplication->loan
            ? (int) $loanApplication->loan->number_of_installments
            : ($loanApplication->product->repayment_frequency === 'weekly'
                ? $calculator->installmentCount($loanApplication->product, $repaymentDuration)
                : $repaymentDuration * 4);

        return view('admin.loan-applications.show', [
            'application' => $loanApplication,
            'eligibleWitnesses' => $eligible,
            'figures' => $figures,
            'installmentCount' => $installmentCount,
            'expectedRepaymentWeeks' => $expectedRepaymentWeeks,
            'securityCreditCorrection' => $securityCreditCorrection,
            'previousLoan' => $previousLoan,
            'loanSequenceLabel' => $loanSequences->label($loanSequences->number($loanApplication->member, $loanApplication->loan)),
        ]);
    }

    public function export(LoanApplication $loanApplication, ApplicationDetailService $details)
    {
        $data = $details->build($loanApplication);

        return Pdf::loadView('pdf.loan-application', compact('data'))
            ->setPaper('a4')
            ->download('VATI-loan-application-'.$loanApplication->application_number.'.pdf');
    }

    public function submit(Request $request, LoanApplication $loanApplication, ApplicationComplianceService $compliance, LoanApprovalService $approvals)
    {
        if (! in_array($loanApplication->status, [ApplicationStatus::DRAFT, ApplicationStatus::REVERTED], true)) {
            return back()->with('error', 'Only draft or reverted applications can be submitted.');
        }
        try {
            $compliance->assertReadyForSubmission($loanApplication);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
        $loanApplication->update(['status' => ApplicationStatus::SUBMITTED, 'submitted_at' => now()]);

        if ($approvals->autoApproveIfEnabled($loanApplication, $request->user())) {
            return back()->with('success', 'Application submitted and automatically approved. The loan account is waiting to be issued.');
        }

        return back()->with('success', 'Application submitted for review.');
    }

    public function witness(Request $request, LoanApplication $loanApplication)
    {
        $data = $request->validate(['member_id' => ['required', 'exists:members,id'], 'signature_path' => ['nullable', 'max:2048']]);
        try {
            DB::transaction(function () use ($loanApplication, $data, $request) {
                $app = LoanApplication::lockForUpdate()->findOrFail($loanApplication->id);
                if ($app->groupWitnesses()->where('member_id', $data['member_id'])->exists()) {
                    throw new DomainException('This member has already confirmed the application.');
                }$member = Member::with('activeGroupMembership')->findOrFail($data['member_id']);
                if ($member->id === $app->member_id) {
                    throw new DomainException('The borrower cannot witness their own application.');
                }if ($member->status !== 'active' || $member->group_id !== $app->group_id || $member->activeGroupMembership?->group_id !== $app->group_id) {
                    throw new DomainException('Witness must be an active member of the same group.');
                }$app->groupWitnesses()->create(['group_id' => $app->group_id, 'member_id' => $member->id, 'signature_path' => $data['signature_path'] ?? null, 'confirmed_at' => now(), 'recorded_by' => $request->user()->id]);
            });
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Group witness confirmed.');
    }

    public function approve(Request $request, LoanApplication $loanApplication, LoanApprovalService $service)
    {
        try {
            $service->decide($loanApplication, $request->user(), 'approved', $request->input('remarks'));
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Application approved and loan account created.');
    }

    public function reject(Request $request, LoanApplication $loanApplication, LoanApprovalService $service)
    {
        $request->validate(['remarks' => ['required', 'min:5']]);
        try {
            $service->decide($loanApplication, $request->user(), 'rejected', $request->remarks);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Application rejected.');
    }

    public function destroy(Request $request, LoanApplication $loanApplication)
    {
        if ($loanApplication->loan()->exists()) {
            return back()->with('error', 'This application already has a loan account and cannot be deleted.');
        }

        if (! in_array($loanApplication->status, [ApplicationStatus::DRAFT, ApplicationStatus::SUBMITTED, ApplicationStatus::REVERTED, ApplicationStatus::REJECTED, ApplicationStatus::CANCELLED], true)) {
            return back()->with('error', 'Only draft, submitted, reverted, rejected, or cancelled applications can be deleted.');
        }

        $force = $request->boolean('_force');
        $force ? $loanApplication->forceDelete() : $loanApplication->delete();

        activity()->causedBy($request->user())->performedOn($loanApplication)->withProperties(['forced' => $force])->log($force ? 'Loan application permanently deleted' : 'Loan application deleted');

        return redirect()->route('admin.loan-applications.index')->with('success', $force ? 'Loan application permanently deleted.' : 'Loan application deleted.');
    }

    private function branchId(Request $request): ?int
    {
        $user = $request->user();

        return $user->hasAnyRole(['super_admin', 'head_office_admin']) ? ($request->integer('branch_id') ?: null) : $user->branch_id;
    }

    private function formData(Request $request, LoanApplication $application, int $selectedMember): array
    {
        $members = Member::with([
            'branch.area.region', 'group.loanOfficer', 'kyc', 'activeGroupMembership', 'securityAccount',
            'familyMembers', 'assets.assetType', 'nominees',
            'loans' => fn ($query) => $query->whereIn('status', ['pending_disbursement', 'active', 'overdue'])->latest(),
        ])->where('status', 'active')->whereHas('activeGroupMembership')->when($this->branchId($request), fn ($q, $id) => $q->where('branch_id', $id))->orderBy('first_name')->get();

        return [
            'application' => $application,
            'members' => $members,
            'memberProfiles' => $members->mapWithKeys(fn (Member $member) => [$member->id => [
                'membership_number' => $member->membership_number,
                'full_name' => trim("{$member->first_name} {$member->middle_name} {$member->last_name}"),
                'initials' => strtoupper(substr($member->first_name, 0, 1).substr($member->last_name, 0, 1)),
                'photo_url' => $member->photo_path ? asset('storage/'.$member->photo_path) : null,
                'guardian_name' => $member->guardian_name,
                'occupation' => $member->occupation,
                'date_of_birth' => $member->date_of_birth?->toDateString(),
                'age' => $member->date_of_birth?->age,
                'gender' => $member->gender,
                'religion' => $member->religion,
                'marital_status' => $member->marital_status,
                'nationality' => $member->nationality,
                'phone' => $member->phone,
                'alternate_phone' => $member->alternate_phone,
                'national_id' => $member->national_id,
                'voter_id' => $member->voter_id,
                'physical_address' => $member->physical_address,
                'permanent_house_number' => $member->permanent_house_number,
                'permanent_area' => $member->permanent_area,
                'permanent_street' => $member->permanent_street,
                'permanent_postal_address' => $member->permanent_postal_address,
                'permanent_police_station' => $member->permanent_police_station,
                'permanent_district' => $member->permanent_district,
                'permanent_region' => $member->permanent_region,
                'region' => $member->region,
                'district' => $member->district,
                'ward' => $member->ward,
                'street' => $member->street,
                'business_work_area' => $member->business_work_area,
                'has_vati_family_member' => (bool) $member->has_vati_family_member,
                'vati_family_member_name' => $member->vati_family_member_name,
                'family_member_is_group_member' => (bool) $member->family_member_is_group_member,
                'group_family_member_name' => $member->group_family_member_name,
                'branch' => $member->branch?->branch_name,
                'area' => $member->branch?->area?->name,
                'organization_region' => $member->branch?->area?->region?->name,
                'group' => $member->group?->group_name,
                'group_id' => $member->group_id,
                'meeting_day' => $member->group?->meeting_day,
                'group_location' => $member->group?->location,
                'loan_officer' => $member->group?->loanOfficer?->name,
                'mpesa_phone' => $member->kyc?->mpesa_phone,
                'bank_account_number' => $member->kyc?->bank_account_number,
                'bank_account_name' => $member->kyc?->bank_account_name,
                'bank_name' => $member->kyc?->bank_name,
                'house_number' => $member->kyc?->house_number,
                'police_station' => $member->kyc?->police_station,
                'current_house_number' => $member->kyc?->current_house_number,
                'current_area' => $member->kyc?->current_area,
                'current_street' => $member->kyc?->current_street,
                'current_postal_address' => $member->kyc?->current_postal_address,
                'current_police_station' => $member->kyc?->current_police_station,
                'current_district' => $member->kyc?->current_district,
                'current_region' => $member->kyc?->current_region,
                'business_name' => $member->kyc?->business_name,
                'business_type' => $member->kyc?->business_type,
                'business_address' => $member->kyc?->business_address,
                'household_monthly_income' => $member->kyc?->household_monthly_income,
                'household_monthly_expenses' => $member->kyc?->household_monthly_expenses,
                'number_of_dependants' => $member->kyc?->number_of_dependants,
                'head_of_household' => $member->kyc?->head_of_household,
                'house_ownership_status' => $member->kyc?->house_ownership_status,
                'house_roof_type' => $member->kyc?->house_roof_type,
                'house_fence_type' => $member->kyc?->house_fence_type,
                'current_loan_balance' => $member->loans->sum('total_balance'),
                'security_balance' => (float) ($member->securityAccount?->balance ?? 0),
                'family_members_count' => $member->familyMembers->count(),
                'assets_count' => $member->assets->count(),
                'nominees_count' => $member->nominees->count(),
            ]]),
            'products' => LoanProduct::where('status', true)->orderBy('name')->get(),
            'selectedMember' => $selectedMember,
        ];
    }
}

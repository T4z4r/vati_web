<?php

namespace App\Http\Controllers\Web;

use App\Enums\LoanStatus;
use App\Http\Controllers\Controller;
use App\Models\Loan;
use App\Models\LoanCycle;
use App\Models\LoanInstallmentRecord;
use App\Services\DisbursementService;
use App\Services\ExportService;
use App\Services\LoanRevertService;
use App\Services\SettlementService;
use App\Services\VatCorrectionService;
use App\Services\HolidayScheduleService;
use App\Services\MemberLoanSequenceService;
use Carbon\Carbon;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LoanController extends Controller
{
    private const STATUS_TABS = [
        'pending_disbursement' => 'Pending Disbursement',
        'active' => 'Active',
        'overdue' => 'Overdue',
        'settled' => 'Settled',
        'refinanced' => 'Refinanced',
        'written_off' => 'Written Off',
        'cancelled' => 'Cancelled',
    ];

    public function index(Request $request)
    {
        $loans = $this->filteredQuery($request)->latest()->paginate(20)->withQueryString();

        return view('admin.loans.index', [
            'loans' => $loans,
            'statusTabs' => $this->statusTabs($request),
            'activeStatus' => $this->activeStatus($request) ?? '',
            'stats' => $this->listingStats($request),
        ]);
    }

    public function overdue(Request $request)
    {
        $request->query->set('status', 'overdue');

        return view('admin.loans.index', [
            'loans' => $this->filteredQuery($request)->latest()->paginate(20)->withQueryString(),
            'statusTabs' => [],
            'activeStatus' => 'overdue',
            'overduePage' => true,
            'stats' => $this->listingStats($request, true),
        ]);
    }

    private function listingStats(Request $request, bool $overdueOnly = false): array
    {
        $query = $this->baseQuery($request)->when($overdueOnly, fn ($query) => $query->overdue());
        $disbursed = (float) ((clone $query)
            ->join('loan_disbursements', 'loan_disbursements.loan_id', '=', 'loans.id')
            ->where('loan_disbursements.status', 'completed')
            ->toBase()
            ->sum('loan_disbursements.amount') ?? 0);
        $balance = (float) ((clone $query)->toBase()->sum('principal_balance') ?? 0);

        return [
            'total' => (clone $query)->toBase()->count(),
            'disbursed' => $disbursed,
            'outstanding' => (float) ((clone $query)->toBase()->sum('total_balance') ?? 0),
            'repaidShare' => $disbursed > 0 ? round(($disbursed - $balance) / $disbursed * 100, 1) : 0.0,
        ];
    }

    private function filteredQuery(Request $request, bool $applyStatus = true)
    {
        return $this->baseQuery($request)
            ->when($applyStatus ? $this->activeStatus($request) : null, function ($query, $status) {
                if ($status === LoanStatus::OVERDUE->value) {
                    return $query->overdue();
                }

                $query->where('status', $status);
                if ($status === LoanStatus::ACTIVE->value) {
                    $query->whereDoesntHave('installments', fn ($installments) => $installments->unpaidPastDue());
                }

                return $query;
            })
            ->when($request->search, fn ($query, $value) => $query->where(fn ($query) => $query->where('loan_number', 'like', "%{$value}%")->orWhereHas('member', fn ($member) => $member->where('first_name', 'like', "%{$value}%")->orWhere('last_name', 'like', "%{$value}%"))));
    }

    private function baseQuery(Request $request)
    {
        return Loan::with(['member', 'product', 'group'])
            ->withOverdueStatus()
            ->when($this->branchId($request), fn ($query, $id) => $query->where('loans.branch_id', $id));
    }

    private function activeStatus(Request $request): ?string
    {
        $status = (string) $request->query('status', '');

        return LoanStatus::tryFrom($status) ? $status : null;
    }

    private function statusTabs(Request $request): array
    {
        $query = $this->filteredQuery($request, false);
        $tabs = [['key' => '', 'label' => 'All', 'count' => (int) (clone $query)->count()]];

        foreach (self::STATUS_TABS as $key => $label) {
            $statusQuery = clone $query;
            if ($key === LoanStatus::OVERDUE->value) {
                $statusQuery->overdue();
            } else {
                $statusQuery->where('status', $key);
                $statusQuery->whereDoesntHave('installments', fn ($installments) => $installments->unpaidPastDue());
            }
            $tabs[] = ['key' => $key, 'label' => $label, 'count' => (int) $statusQuery->count()];
        }

        return $tabs;
    }

    public function export(Request $request, ExportService $exporter, string $format)
    {
        $rows = $this->filteredQuery($request)->latest()->get()->map(fn (Loan $loan) => [
            'loan_number' => $loan->loan_number,
            'product' => $loan->product?->name,
            'member' => trim("{$loan->member?->first_name} {$loan->member?->last_name}"),
            'group' => $loan->group?->group_name,
            'principal' => 'TZS '.number_format((float) $loan->principal_amount),
            'outstanding' => 'TZS '.number_format((float) $loan->total_balance),
            'installment' => 'TZS '.number_format((float) $loan->installment_amount),
            'maturity' => $loan->maturity_date?->format('d M Y') ?? '-',
            'status' => str_replace('_', ' ', $loan->effective_status->value),
        ])->values()->all();

        return $exporter->export(
            'VATI Loans List',
            ['Loan No', 'Product', 'Member', 'Group', 'Principal', 'Outstanding', 'Installment', 'Maturity', 'Status'],
            $rows,
            'VATI-loans-'.now()->format('Ymd-His'),
            $format
        );
    }

    public function show(Loan $loan, HolidayScheduleService $holidaySchedules, MemberLoanSequenceService $loanSequences)
    {
        if ($loan->installments()->exists()) {
            $holidaySchedules->correct($loan, false, true);
        }
        $holidaySchedules->ensureHolidayInterestOnFinalUnpaidInstallment($loan);
        $holidaySchedules->normalizeHolidayInterestAllocation($loan);

        $loanSequence = $loanSequences->number($loan->member, $loan);

        return view('admin.loans.show', [
            'loan' => $loan->refresh()->load(['member', 'product', 'group', 'application', 'installments', 'holidayRepaymentAdjustments', 'payments.allocations', 'disbursement', 'settlement', 'defaultNotices', 'clearance']),
            'loanSequenceLabel' => $loanSequences->label($loanSequence),
        ]);
    }

    public function correctHolidaySchedule(Request $request, Loan $loan, HolidayScheduleService $holidaySchedules)
    {
        abort_unless($loan->installments()->exists(), 422, 'This loan does not have a repayment schedule to correct.');

        $changedInstallments = $holidaySchedules->correct($loan, false, true);
        $holidaySchedules->ensureHolidayInterestOnFinalUnpaidInstallment($loan);
        $allocation = $holidaySchedules->normalizeHolidayInterestAllocation($loan);
        $loan->refresh();

        activity()->causedBy($request->user())->performedOn($loan)->withProperties([
            'changed_installments' => $changedInstallments,
            'holiday_interest_allocation_changed' => $allocation['changed'],
            'holiday_interest_allocation_skipped' => $allocation['skipped'],
            'holiday_interest_amount' => (float) $loan->holiday_interest_amount,
        ])->log('Loan holiday repayment schedule corrected');

        return redirect()->route('admin.loans.show', $loan)->with(
            'success',
            "Holiday schedule corrected for this loan. {$changedInstallments} repayment dates changed; holiday interest consolidation ".($allocation['skipped'] ? 'was skipped because payment history exists' : ($allocation['changed'] ? 'was applied to the final repayment' : 'was already correct')).'.'
        );
    }

    public function disburse(Request $request, Loan $loan, DisbursementService $service)
    {
        $data = $request->validate(['method' => ['required', 'in:cash,mpesa,airtel_money,mixx,halopesa,bank_transfer'], 'recipient_number' => ['nullable', 'max:30'], 'reference_number' => ['nullable', 'max:100'], 'issued_date' => ['nullable', 'date']]);
        try {
            $service->disburse($loan, $request->user(), $data);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Loan disbursed and repayment schedule generated.');
    }

    public function settle(Request $request, Loan $loan, SettlementService $service)
    {
        $data = $request->validate(['interest_waived' => ['nullable', 'numeric', 'min:0'], 'security_offset' => ['nullable', 'numeric', 'min:0'], 'cash_payment' => ['nullable', 'numeric', 'min:0'], 'security_refund' => ['nullable', 'numeric', 'min:0']]);
        try {
            $service->settle($loan, $request->user(), $data);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Loan settled successfully.');
    }

    public function correct(Request $request, Loan $loan, VatCorrectionService $service)
    {
        $includeSchedule = $request->boolean('include_schedule', true);

        try {
            $result = $service->correctLoan($loan, $includeSchedule);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        activity()
            ->performedOn($loan)
            ->withProperties(['loan_id' => $loan->id, 'autocorrect' => $result])
            ->log('Loan figures autocorrected from the loan page');

        return back()->with('success', $result['message']);
    }

    public function revert(Request $request, Loan $loan, LoanRevertService $service)
    {
        try {
            $result = $service->revert($loan, $request->user(), $request->boolean('_force'));
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('admin.loan-applications.show', $result['application_id'])
            ->with('success', $result['message']);
    }

    private function branchId(Request $request): ?int
    {
        $user = $request->user();

        return $user->hasAnyRole(['super_admin', 'head_office_admin']) ? ($request->integer('branch_id') ?: null) : $user->branch_id;
    }

    /**
     * Record a new loan cycle
     */
    public function storeCycle(Request $request, Loan $loan)
    {
        $this->authorize('update', $loan);

        $validated = $request->validate([
            'business_name' => 'required|string|max:255',
            'cycle_type' => 'required|in:main,refinancing',
            'principal_amount' => 'required|numeric|min:0',
            'adjusted_principal_amount' => 'nullable|numeric|min:0',
            'interest_rate' => 'required|numeric|min:0',
            'disbursement_date' => 'required|date',
            'first_payment_date' => 'required|date|after_or_equal:disbursement_date',
            'admission_fee' => 'required|numeric|min:0',
            'processing_fee' => 'required|numeric|min:0',
            'transaction_charges' => 'required|numeric|min:0',
            'weekly_installment' => 'required|numeric|min:0',
            'total_installments' => 'required|integer|min:1',
            'notes' => 'nullable|string',
        ]);

        $validated['is_main_cycle'] = $validated['cycle_type'] === 'main';
        $validated['is_refinancing_cycle'] = $validated['cycle_type'] === 'refinancing';
        $validated['status'] = 'active';
        $validated['adjusted_principal_amount'] = $validated['adjusted_principal_amount'] ?? $validated['principal_amount'];

        // Calculate totals
        $validated['total_fees_and_vat'] = $validated['admission_fee'] + $validated['processing_fee'] + $validated['transaction_charges'];
        $validated['total_with_interest'] = $validated['adjusted_principal_amount'] + ($validated['weekly_installment'] * $validated['total_installments']);

        $cycle = $loan->cycles()->create($validated);

        // Generate installment records
        $this->generateInstallmentRecords($loan, $cycle);

        activity()
            ->performedOn($cycle)
            ->withProperties(['loan_id' => $loan->id])
            ->log('Loan cycle created');

        return redirect()->back()->with('success', 'Loan cycle recorded successfully');
    }

    /**
     * Record installment payment
     */
    public function recordInstallment(Request $request, Loan $loan)
    {
        $this->authorize('update', $loan);

        $validated = $request->validate([
            'loan_cycle_id' => 'required|exists:loan_cycles,id',
            'installment_number' => 'required|integer|min:1',
            'payment_date' => 'required|date',
            'principal_amount' => 'required|numeric|min:0',
            'interest_amount' => 'required|numeric|min:0',
            'interest_exemption' => 'nullable|numeric|min:0',
            'outstanding_balance' => 'required|numeric|min:0',
            'remarks' => 'nullable|string',
        ]);

        $validated['loan_id'] = $loan->id;
        $validated['is_paid'] = true;
        $validated['actual_payment_date'] = now();
        $validated['collector_id'] = auth()->id();
        $validated['total_amount'] = $validated['principal_amount'] + $validated['interest_amount'];

        $record = LoanInstallmentRecord::updateOrCreate(
            [
                'loan_id' => $loan->id,
                'loan_cycle_id' => $validated['loan_cycle_id'],
                'installment_number' => $validated['installment_number'],
            ],
            $validated
        );

        activity()
            ->performedOn($record)
            ->withProperties(['loan_id' => $loan->id])
            ->log('Installment payment recorded');

        return redirect()->back()->with('success', 'Installment recorded successfully');
    }

    /**
     * Record security transaction
     */
    public function recordSecurityTransaction(Request $request, Loan $loan)
    {
        $this->authorize('update', $loan);

        $validated = $request->validate([
            'transaction_date' => 'required|date',
            'security_amount' => 'nullable|numeric|min:0',
            'withdrawal_amount' => 'nullable|numeric|min:0',
            'collector_signature' => 'nullable|string',
            'branch_manager_signature' => 'nullable|string',
        ]);

        // Ensure at least one of security_amount or withdrawal_amount is provided
        if (($validated['security_amount'] ?? 0) == 0 && ($validated['withdrawal_amount'] ?? 0) == 0) {
            return redirect()->back()->withErrors(['message' => 'Either security amount or withdrawal amount must be provided']);
        }

        $validated['loan_id'] = $loan->id;
        $validated['collected_by'] = auth()->id();

        // Get the last balance or start with 0
        $lastTransaction = $loan->securityTransactions()->latest('transaction_date')->first();
        $lastBalance = $lastTransaction?->balance ?? 0;

        // Calculate new balance
        $security = $validated['security_amount'] ?? 0;
        $withdrawal = $validated['withdrawal_amount'] ?? 0;
        $validated['balance'] = $lastBalance + $security - $withdrawal;

        $transaction = $loan->securityTransactions()->create($validated);

        activity()
            ->performedOn($transaction)
            ->withProperties(['loan_id' => $loan->id])
            ->log('Security transaction recorded');

        return redirect()->back()->with('success', 'Security transaction recorded successfully');
    }

    /**
     * Generate installment records for a loan cycle
     */
    private function generateInstallmentRecords(Loan $loan, LoanCycle $cycle)
    {
        $paymentDate = Carbon::parse($cycle->first_payment_date ?? $cycle->disbursement_date);
        $totalInstallments = $cycle->total_installments;
        $weeklyAmount = $cycle->weekly_installment;
        $totalPrincipal = $cycle->adjusted_principal_amount ?? $cycle->principal_amount;

        // Calculate principal per installment
        $principalPerInstallment = $totalPrincipal / $totalInstallments;

        for ($i = 1; $i <= $totalInstallments; $i++) {
            $calculatedPaymentDate = $paymentDate->copy()->addWeeks($i - 1);
            $outstandingBalance = $totalPrincipal - ($principalPerInstallment * $i);

            LoanInstallmentRecord::updateOrCreate(
                [
                    'loan_id' => $loan->id,
                    'loan_cycle_id' => $cycle->id,
                    'installment_number' => $i,
                ],
                [
                    'payment_date' => $calculatedPaymentDate,
                    'principal_amount' => $principalPerInstallment,
                    'interest_amount' => $weeklyAmount - $principalPerInstallment,
                    'total_amount' => $weeklyAmount,
                    'outstanding_balance' => $outstandingBalance,
                    'is_paid' => false,
                ]
            );
        }
    }
}

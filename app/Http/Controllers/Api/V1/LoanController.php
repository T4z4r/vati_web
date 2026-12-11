<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\LoanResource;
use App\Models\Loan;
use App\Services\HolidayScheduleService;
use Illuminate\Http\Request;

class LoanController extends ApiController
{
    public function index(Request $request)
    {
        $query = Loan::with('member', 'product')
            ->orderByRaw(
                'CASE WHEN EXISTS (SELECT 1 FROM member_groups WHERE member_groups.id = loans.group_id AND LOWER(member_groups.meeting_day) = ?) THEN 0 ELSE 1 END',
                [strtolower(today()->format('l'))]
            )
            ->withOverdueStatus()
            ->when($request->status, function ($query, $status) {
                if ($status === 'overdue') {
                    return $query->overdue();
                }

                $query->where('status', $status);
                $query->whereDoesntHave('installments', fn ($installments) => $installments->unpaidPastDue());

                return $query;
            })
            ->when($request->member_id, fn ($query, $memberId) => $query->where('member_id', $memberId));

        return LoanResource::collection($query->latest()->paginate($this->perPage($request)));
    }

    public function show(Loan $loan, HolidayScheduleService $holidaySchedules)
    {
        $this->synchronizeSchedule($loan, $holidaySchedules);

        return response()->json(['success' => true, 'data' => new LoanResource($loan->load([
            'member.branch.manager', 'member.group.loanOfficer', 'member.kyc', 'product', 'group',
            'application.guarantors', 'application.groupWitnesses.member', 'cycles', 'installments', 'holidayRepaymentAdjustments',
            'installmentRecords.collector', 'payments.allocations', 'securityTransactions.collectedBy',
            'securityTransactions.approvedBy', 'disbursement', 'settlement', 'clearance', 'defaultNotices',
        ]))]);
    }

    public function schedule(Loan $loan, HolidayScheduleService $holidaySchedules)
    {
        $this->synchronizeSchedule($loan, $holidaySchedules);
        $loan->refresh();
        $installments = $loan->installments()->with('allocations.payment')->orderBy('installment_number')->get();
        $holidayInterest = (float) $loan->holidayRepaymentAdjustments()->sum('interest_added');
        if ($holidayInterest <= 0) {
            $holidayInterest = (float) ($loan->holiday_interest_amount ?? 0);
        }
        $holidayInterestInstallment = $installments->filter(fn ($installment) =>
            ! in_array($installment->status, ['paid', 'waived'])
            && (float) $installment->total_due - (float) $installment->total_paid - (float) $installment->interest_exemption > 0.009
        )->last() ?? $installments->last();
        $installmentData = $installments->map(fn ($installment) => [
            'id' => $installment->id,
            'installment_number' => $installment->installment_number,
            'original_due_date' => $installment->original_due_date?->toDateString(),
            'due_date' => $installment->due_date?->toDateString(),
            'principal_due' => number_format((float) $installment->principal_due, 2, '.', ''),
            'interest_due' => number_format((float) $installment->interest_due, 2, '.', ''),
            'total_due' => number_format((float) $installment->total_due, 2, '.', ''),
            'total_paid' => number_format((float) $installment->total_paid, 2, '.', ''),
            'interest_exemption' => number_format((float) $installment->interest_exemption, 2, '.', ''),
            'balance' => number_format(max(0, (float) $installment->total_due - (float) $installment->total_paid - (float) $installment->interest_exemption), 2, '.', ''),
            'holiday_interest_added' => number_format($holidayInterestInstallment && $installment->id === $holidayInterestInstallment->id ? $holidayInterest : 0, 2, '.', ''),
            'status' => $installment->status,
            'allocations' => $installment->allocations,
        ])->values();
        $holidayAdjustments = $loan->holidayRepaymentAdjustments()->with('installment')->orderBy('holiday_date')->get()
            ->map(fn ($adjustment) => [
                'holiday_name' => $adjustment->holiday_name,
                'holiday_date' => $adjustment->holiday_date?->toDateString(),
                'affected_installment_number' => $adjustment->installment?->installment_number,
                'original_due_date' => $adjustment->original_due_date?->toDateString(),
                'rescheduled_due_date' => $adjustment->rescheduled_due_date?->toDateString(),
                'interest_added' => number_format((float) $adjustment->interest_added, 2, '.', ''),
                'charged_on_installment_number' => $holidayInterestInstallment?->installment_number,
            ])->values();

        return response()->json(['success' => true, 'data' => $installmentData, 'holiday_adjustments' => $holidayAdjustments, 'summary' => [
            'loan_id' => $loan->id,
            'loan_number' => $loan->loan_number,
            'status' => $loan->effective_status->value,
            'total_repayment' => (string) $loan->total_repayment,
            'holiday_interest_amount' => number_format($holidayInterest > 0 ? $holidayInterest : (float) $loan->holiday_interest_amount, 2, '.', ''),
            'total_paid' => number_format($installments->sum('total_paid'), 2, '.', ''),
            'outstanding_balance' => (string) $loan->total_balance,
            'paid_installments' => $installments->where('status', 'paid')->count(),
            'total_installments' => $installments->count(),
        ]]);
    }

    private function synchronizeSchedule(Loan $loan, HolidayScheduleService $holidaySchedules): void
    {
        if (! $loan->installments()->exists()) {
            return;
        }

        $holidaySchedules->correct($loan, false, true);
        $holidaySchedules->ensureHolidayInterestOnFinalUnpaidInstallment($loan);
        $holidaySchedules->normalizeHolidayInterestAllocation($loan);
        $loan->refresh();
    }
}

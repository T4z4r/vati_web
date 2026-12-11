<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Holiday;
use App\Models\HolidayRepaymentAdjustment;
use App\Models\LoanInstallment;
use App\Models\Loan;
use App\Services\HolidayScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class HolidayController extends Controller
{
    public function index()
    {
        $selectedDate = request()->query('date');
        if ($selectedDate) {
            request()->validate(['date' => 'required|date_format:Y-m-d']);
        }
        $adjustments = $selectedDate
            ? HolidayRepaymentAdjustment::with(['loan.member', 'installment'])
                ->whereDate('holiday_date', $selectedDate)
                ->orderBy('loan_id')->orderBy('loan_installment_id')->get()
            : collect();
        $scheduledInstallments = $selectedDate
            ? LoanInstallment::with(['loan.member'])
                ->whereDate('due_date', $selectedDate)
                ->whereNotIn('status', ['paid', 'waived'])
                ->whereRaw('total_due - total_paid - interest_exemption > 0')
                ->orderBy('loan_id')->orderBy('installment_number')->get()
            : collect();

        return view('admin.system.holidays', [
            'holidays' => Holiday::orderBy('date')->get(),
            'selectedDate' => $selectedDate,
            'selectedHoliday' => $selectedDate ? Holiday::whereDate('date', $selectedDate)->first() : null,
            'adjustments' => $adjustments,
            'scheduledInstallments' => $scheduledInstallments,
        ]);
    }

    public function store(Request $request, HolidayScheduleService $service)
    {
        $data = $request->validate(['date' => 'required|date_format:Y-m-d', 'name' => 'required|string|max:255']);
        Holiday::updateOrCreate(['date' => $data['date']], ['name' => $data['name']]);
        $count = $this->correctSchedules($data['date'], $data['date'], $service);

        return back()->with('success', "Holiday saved. {$count} repayment dates corrected; holiday interest was applied where needed.");
    }

    public function update(Request $request, Holiday $holiday, HolidayScheduleService $service)
    {
        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d|unique:holidays,date,' . $holiday->id,
            'name' => 'required|string|max:255',
        ]);

        $oldDate = $holiday->date->toDateString();
        $holiday->update($data);
        $reversed = 0;
        $skipped = 0;
        if ($oldDate !== $data['date']) {
            [$reversed, $skipped] = $this->removeOldHolidayEffects($oldDate);
        }
        $corrected = $this->correctAllDisbursedSchedules($service);
        activity()->causedBy($request->user())->withProperties([
            'holiday_id' => $holiday->id,
            'old_date' => $oldDate,
            'new_date' => $data['date'],
            'changed_installments' => $corrected,
            'reversed_loans' => $reversed,
            'skipped_loans' => $skipped,
        ])->log('Holiday calendar entry updated and disbursed schedules reconciled');

        $message = "Holiday updated. {$reversed} loans were corrected for the old date, and {$corrected} installment dates were updated using the corrected calendar.";
        if ($skipped > 0) {
            $message .= " {$skipped} loans had repayment history that prevents a safe automatic reversal, so their previous adjustments were left for review.";
        }

        return back()->with('success', $message);
    }

    public function destroy(Holiday $holiday)
    {
        $holiday->delete();

        return back()->with('success', 'Holiday removed. Existing schedule dates are unchanged.');
    }

    public function import(Request $request, HolidayScheduleService $service)
    {
        $data = $request->validate(['year' => 'required|integer|min:2000|max:2100']);
        $service->importTanzania($data['year']);
        $count = $this->correctSchedules("{$data['year']}-01-01", "{$data['year']}-12-31", $service);

        return back()->with('success', "Tanzania holidays added. {$count} repayment dates corrected; holiday interest was applied where needed. Enter confirmed Eid and Maulid dates separately.");
    }

    public function confirmAll(Request $request, HolidayScheduleService $service)
    {
        $unpaidDisbursedInstallments = LoanInstallment::query()
            ->whereHas('loan.disbursement')
            ->whereNotIn('status', ['paid', 'waived'])
            ->whereRaw('total_due - total_paid - interest_exemption > 0');
        $firstDueDate = (clone $unpaidDisbursedInstallments)->min('due_date');
        $lastDueDate = (clone $unpaidDisbursedInstallments)->max('due_date');

        if (! $firstDueDate || ! $lastDueDate) {
            return back()->with('success', 'There are no unpaid disbursed-loan installments to update.');
        }

        $firstDueDate = CarbonImmutable::parse($firstDueDate)->toDateString();
        $lastDueDate = CarbonImmutable::parse($lastDueDate)->toDateString();
        $firstYear = CarbonImmutable::parse($firstDueDate)->year;
        $lastYear = CarbonImmutable::parse($lastDueDate)->year;
        foreach (range($firstYear, $lastYear + 1) as $year) {
            $service->importTanzania($year);
        }

        $count = $this->correctSchedules($firstDueDate, $lastDueDate, $service, false, true);
        activity()->causedBy($request->user())->withProperties([
            'from' => $firstDueDate,
            'to' => $lastDueDate,
            'holiday_years' => range($firstYear, $lastYear + 1),
            'changed_installments' => $count,
        ])->log('All fixed holidays confirmed and disbursed repayment schedules corrected');

        return back()->with('success', "Fixed public holidays and Easter were confirmed for disbursed-loan schedules. {$count} installment dates corrected; TZS 2,500 interest was applied per affected holiday date.");
    }

    public function rebuildAll(Request $request, HolidayScheduleService $service)
    {
        $baselineDates = LoanInstallment::query()
            ->whereHas('loan.disbursement')
            ->whereNotNull('original_due_date');
        $firstDate = (clone $baselineDates)->min('original_due_date');
        $lastDate = (clone $baselineDates)->max('original_due_date');

        if (! $firstDate || ! $lastDate) {
            return back()->with('success', 'There are no disbursed-loan schedules with saved original dates to rebuild.');
        }

        $firstYear = CarbonImmutable::parse($firstDate)->year;
        $lastYear = CarbonImmutable::parse($lastDate)->year;
        foreach (range($firstYear, $lastYear + 1) as $year) {
            $service->importTanzania($year);
        }

        $processed = 0;
        $reconciled = 0;
        $skipped = 0;
        $changedInstallments = 0;
        Loan::whereHas('disbursement')->whereHas('installments')->chunkById(100, function ($loans) use ($service, &$processed, &$reconciled, &$skipped, &$changedInstallments) {
            foreach ($loans as $loan) {
                $changed = $service->rebuild($loan);
                if ($changed === null) {
                    // Preserve posted payments, but still reconstruct missing
                    // holiday rows and reuse any already accrued holiday interest.
                    $service->correct($loan, false, true);
                    $recordedInterest = round((float) HolidayRepaymentAdjustment::where('loan_id', $loan->id)->sum('interest_added'), 2);
                    $accruedInterest = round((float) ($loan->fresh()->holiday_interest_amount ?? 0), 2);
                    if ($accruedInterest - $recordedInterest > 0.009) {
                        $skipped++;
                    } else {
                        $reconciled++;
                    }
                    continue;
                }

                $processed++;
                $changedInstallments += $changed;
            }
        });

        activity()->causedBy($request->user())->withProperties([
            'from' => CarbonImmutable::parse($firstDate)->toDateString(),
            'to' => CarbonImmutable::parse($lastDate)->toDateString(),
            'rebuilt_loans' => $processed,
            'payment_history_loans_reconciled' => $reconciled,
            'skipped_loans' => $skipped,
            'changed_installments' => $changedInstallments,
        ])->log('All eligible disbursed-loan holiday schedules rebuilt from original due dates');

        return back()->with('success', "{$processed} loan schedules rebuilt using the current holiday calendar; {$changedInstallments} repayment dates changed. {$reconciled} loans with payment history were reconciled without changing posted payments. {$skipped} loans were skipped because their holiday interest could not be matched safely.");
    }

    public function normalizeHolidayInterestAll(Request $request, HolidayScheduleService $service)
    {
        $normalized = 0;
        $unchanged = 0;
        $skipped = 0;

        Loan::whereHas('disbursement')->whereHas('installments')->chunkById(100, function ($loans) use ($service, &$normalized, &$unchanged, &$skipped) {
            foreach ($loans as $loan) {
                $result = $service->normalizeHolidayInterestAllocation($loan);
                if ($result['skipped']) {
                    $skipped++;
                } elseif ($result['changed']) {
                    $normalized++;
                } else {
                    $unchanged++;
                }
            }
        });

        activity()->causedBy($request->user())->withProperties([
            'normalized_loans' => $normalized,
            'unchanged_loans' => $unchanged,
            'skipped_loans' => $skipped,
        ])->log('Holiday interest consolidated onto final repayments');

        return back()->with('success', "Holiday interest was consolidated onto the final repayment for {$normalized} loans. {$unchanged} loans already had the correct allocation; {$skipped} loans with payment history or no schedule were skipped to preserve posted repayments.");
    }

    public function correct(Request $request, HolidayScheduleService $service)
    {
        $data = $request->validate([
            'from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'include_paid' => 'nullable|boolean',
        ]);
        $count = $this->correctSchedules($data['from'], $data['to'], $service, $request->boolean('include_paid'));
        activity()->causedBy($request->user())->withProperties($data + ['changed_installments' => $count])->log('Holiday repayment dates corrected');

        return back()->with('success', "$count installment dates corrected. Payment records preserved.");
    }

    private function correctAllDisbursedSchedules(HolidayScheduleService $service): int
    {
        $count = 0;
        Loan::whereHas('disbursement')->chunkById(100, function ($loans) use ($service, &$count) {
            foreach ($loans as $loan) {
                $count += $service->correct($loan);
            }
        });

        return $count;
    }

    private function removeOldHolidayEffects(string $oldDate): array
    {
        $reversed = 0;
        $skipped = 0;
        $loanIds = HolidayRepaymentAdjustment::query()
            ->whereDate('holiday_date', $oldDate)
            ->whereHas('loan.disbursement')
            ->distinct()
            ->pluck('loan_id');

        foreach ($loanIds as $loanId) {
            $didReverse = DB::transaction(function () use ($loanId, $oldDate) {
                $loan = Loan::whereKey($loanId)->lockForUpdate()->first();
                if (! $loan) {
                    return null;
                }

                $adjustments = HolidayRepaymentAdjustment::where('loan_id', $loan->id)
                    ->whereDate('holiday_date', $oldDate)
                    ->lockForUpdate()->get();
                if ($adjustments->isEmpty()) {
                    return null;
                }

                $affectedInstallments = LoanInstallment::whereIn('id', $adjustments->pluck('loan_installment_id'))
                    ->lockForUpdate()->get()->keyBy('id');
                foreach ($adjustments as $adjustment) {
                    $installment = $affectedInstallments->get($adjustment->loan_installment_id);
                    if (! $installment || in_array($installment->status, ['paid', 'waived']) || (float) $installment->total_paid > 0.009) {
                        return false;
                    }
                }

                $interestToReverse = (float) $adjustments->sum('interest_added');
                $lastUnpaid = null;
                if ($interestToReverse > 0) {
                    // The historical charge is stored against a holiday adjustment, not
                    // the installment that received it. Do not guess after repayments exist.
                    if ($loan->payments()->exists()) {
                        return false;
                    }
                    $lastUnpaid = LoanInstallment::where('loan_id', $loan->id)
                        ->whereNotIn('status', ['paid', 'waived'])
                        ->whereRaw('total_due - total_paid - interest_exemption > 0')
                        ->orderByDesc('installment_number')->lockForUpdate()->first();
                    if (! $lastUnpaid || (float) $lastUnpaid->total_paid > 0.009) {
                        return false;
                    }
                }

                foreach ($adjustments as $adjustment) {
                    $installment = $affectedInstallments->get($adjustment->loan_installment_id);
                    $installment->due_date = $adjustment->original_due_date;
                    $installment->save();
                }

                if ($interestToReverse > 0 && $lastUnpaid) {
                    $loan->interest_amount = max(0, round((float) $loan->interest_amount - $interestToReverse, 2));
                    $loan->interest_balance = max(0, round((float) $loan->interest_balance - $interestToReverse, 2));
                    $loan->total_repayment = max(0, round((float) $loan->total_repayment - $interestToReverse, 2));
                    $loan->total_balance = max(0, round((float) $loan->total_balance - $interestToReverse, 2));
                    $loan->holiday_interest_amount = max(0, round((float) $loan->holiday_interest_amount - $interestToReverse, 2));
                    $loan->save();

                    $lastUnpaid->interest_due = max(0, round((float) $lastUnpaid->interest_due - $interestToReverse, 2));
                    $lastUnpaid->total_due = max(0, round((float) $lastUnpaid->total_due - $interestToReverse, 2));
                    $lastUnpaid->save();
                    LoanInstallment::where('loan_id', $loan->id)
                        ->where('installment_number', '<', $lastUnpaid->installment_number)
                        ->lockForUpdate()->get()->each(function ($installment) use ($interestToReverse) {
                            $installment->outstanding_balance = max(0, round((float) $installment->outstanding_balance - $interestToReverse, 2));
                            $installment->save();
                        });
                }

                $adjustments->each->delete();
                $loan->first_payment_date = $loan->installments()->orderBy('installment_number')->value('due_date');
                $loan->maturity_date = $loan->installments()->orderByDesc('installment_number')->value('due_date');
                $loan->save();

                return true;
            });

            if ($didReverse === true) {
                $reversed++;
            } elseif ($didReverse === false) {
                $skipped++;
            }
        }

        return [$reversed, $skipped];
    }

    private function correctSchedules(string $from, string $to, HolidayScheduleService $service, bool $includePaid = false, bool $disbursedOnly = false): int
    {
        $count = 0;
        $loans = Loan::whereHas('installments', fn ($q) => $q->whereDate('due_date', '>=', $from)->whereDate('due_date', '<=', $to)
            ->whereIn(DB::raw('DATE(due_date)'), Holiday::select('date')));
        if ($disbursedOnly) {
            $loans->whereHas('disbursement');
        }
        $loans
            ->chunkById(100, function ($loans) use ($service, $includePaid, &$count) {
                foreach ($loans as $loan) {
                    $count += $service->correct($loan, $includePaid);
                }
            });

        return $count;
    }
}

<?php

namespace App\Services;

use App\Models\Holiday;
use App\Models\HolidayRepaymentAdjustment;
use App\Models\Loan;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class HolidayScheduleService
{
    private const INTEREST_PER_HOLIDAY = 2500.00;

    public function forward(CarbonInterface $date, array $holidays): CarbonImmutable
    {
        $date = CarbonImmutable::parse($date->toDateString());
        while (isset($holidays[$date->toDateString()])) {
            $date = $date->addWeek();
        }

        return $date;
    }

    public function correct(Loan $loan, bool $includePaid = false, bool $capturePaidHistory = false): int
    {
        return DB::transaction(function () use ($loan, $includePaid, $capturePaidHistory) {
            $loan = Loan::whereKey($loan->id)->lockForUpdate()->firstOrFail();
            $holidays = Holiday::pluck('name', 'date')->all();
            $previous = null;
            $changed = 0;
            $holidayImpacts = [];
            $unprocessedInstallmentIds = [];
            foreach ($loan->installments()->orderBy('installment_number')->lockForUpdate()->get() as $installment) {
                $currentDueDate = CarbonImmutable::parse($installment->due_date);
                $originalDueDate = CarbonImmutable::parse($installment->original_due_date ?? $installment->due_date);
                $unpaid = (float) $installment->total_due - (float) $installment->total_paid - (float) $installment->interest_exemption > 0.009
                    && ! in_array($installment->status, ['paid', 'waived']);
                $processSchedule = $includePaid || $unpaid || $capturePaidHistory;
                $reschedule = $includePaid || $unpaid;
                if (! $processSchedule) {
                    $unprocessedInstallmentIds[] = $installment->id;
                }
                $date = $processSchedule ? $originalDueDate : $currentDueDate;
                $impactedHolidayDates = $processSchedule && isset($holidays[$originalDueDate->toDateString()])
                    ? [$originalDueDate->toDateString()]
                    : [];
                if ($processSchedule) {
                    while ($previous && $date->lte($previous)) {
                        $date = $date->addWeek();
                    }
                    while (isset($holidays[$date->toDateString()])) {
                        $holidayDate = $date->toDateString();
                        if (isset($holidays[$originalDueDate->toDateString()])
                            && $holidayDate !== $originalDueDate->toDateString()) {
                            $impactedHolidayDates[] = $holidayDate;
                        }
                        $date = $date->addWeek();
                    }
                    if ($reschedule && ! $date->isSameDay($currentDueDate)) {
                        $installment->update(['due_date' => $date]);
                        $changed++;
                    }
                }
                foreach ($impactedHolidayDates as $holidayDate) {
                    $holidayImpacts[$holidayDate][] = [
                        'installment' => $installment,
                        'original_due_date' => $originalDueDate->toDateString(),
                        'rescheduled_due_date' => $date->toDateString(),
                        'expected_amount' => max(0, round((float) $installment->total_due - (float) $installment->total_paid - (float) $installment->interest_exemption, 2)),
                        'chargeable' => $unpaid,
                    ];
                }
                $previous = $date;
            }
            $validImpactKeys = collect($holidayImpacts)
                ->flatMap(fn ($impacts, $holidayDate) => collect($impacts)->map(
                    fn ($impact) => $impact['installment']->id.'|'.$holidayDate
                ))
                ->all();
            HolidayRepaymentAdjustment::where('loan_id', $loan->id)
                ->lockForUpdate()
                ->get()
                ->each(function (HolidayRepaymentAdjustment $adjustment) use ($validImpactKeys, $unprocessedInstallmentIds) {
                    if (! in_array($adjustment->loan_installment_id, $unprocessedInstallmentIds, true)
                        && ! in_array($adjustment->loan_installment_id.'|'.$adjustment->holiday_date->toDateString(), $validImpactKeys, true)) {
                        $adjustment->delete();
                    }
                });
            // Older production rows may retain the holiday-interest total after
            // their per-date adjustment records were removed. Reuse that accrued
            // amount when recreating history instead of charging it a second time.
            $recordedInterest = round((float) HolidayRepaymentAdjustment::where('loan_id', $loan->id)->sum('interest_added'), 2);
            $unallocatedInterest = max(0, round((float) ($loan->holiday_interest_amount ?? 0) - $recordedInterest, 2));
            $interestToAdd = 0;
            foreach ($holidayImpacts as $holidayDate => $impacts) {
                $chargeable = collect($impacts)->contains(fn ($impact) => $impact['chargeable']);
                $alreadyCharged = HolidayRepaymentAdjustment::where('loan_id', $loan->id)
                    ->whereDate('holiday_date', $holidayDate)
                    ->where('interest_added', '>', 0)
                    ->exists();
                $feeAssigned = false;
                foreach ($impacts as $impact) {
                    $record = HolidayRepaymentAdjustment::where('loan_installment_id', $impact['installment']->id)
                        ->whereDate('holiday_date', $holidayDate)
                        ->first();
                    if (! $record) {
                        $record = new HolidayRepaymentAdjustment([
                            'loan_installment_id' => $impact['installment']->id,
                            'holiday_date' => $holidayDate,
                            'interest_added' => 0,
                        ]);
                    }

                    if (! $alreadyCharged && ! $feeAssigned) {
                        if ($unallocatedInterest >= self::INTEREST_PER_HOLIDAY) {
                            $record->interest_added = self::INTEREST_PER_HOLIDAY;
                            $unallocatedInterest -= self::INTEREST_PER_HOLIDAY;
                            $feeAssigned = true;
                        } elseif ($chargeable) {
                            $record->interest_added = self::INTEREST_PER_HOLIDAY;
                            $interestToAdd += self::INTEREST_PER_HOLIDAY;
                            $feeAssigned = true;
                        }
                    }
                    $record->fill([
                        'loan_id' => $loan->id,
                        'holiday_name' => $holidays[$holidayDate],
                        'original_due_date' => $impact['original_due_date'],
                        'rescheduled_due_date' => $impact['rescheduled_due_date'],
                        'expected_amount' => $impact['expected_amount'],
                    ]);
                    $record->save();
                }
            }
            if ($interestToAdd > 0) {
                $this->addHolidayInterest($loan, $interestToAdd);
            }
            $this->ensureHolidayInterestOnFinalUnpaidInstallment($loan);
            if ($changed) {
                $loan->update([
                    'first_payment_date' => $loan->installments()->orderBy('installment_number')->value('due_date'),
                    'maturity_date' => $loan->installments()->orderByDesc('installment_number')->value('due_date'),
                ]);
            }

            return $changed;
        });
    }

    /**
     * Clear and rebuild a loan's holiday adjustments from its saved baseline dates.
     * Returns null when payment history means the accrued charges cannot be safely reset.
     */
    public function rebuild(Loan $loan): ?int
    {
        return DB::transaction(function () use ($loan) {
            $loan = Loan::whereKey($loan->id)->lockForUpdate()->firstOrFail();
            $installments = $loan->installments()->orderBy('installment_number')->lockForUpdate()->get();
            if ($installments->isEmpty()) {
                return null;
            }

            if ($loan->payments()->exists() || $installments->contains(fn ($installment) =>
                in_array($installment->status, ['paid', 'waived']) || (float) $installment->total_paid > 0.009
            )) {
                return null;
            }

            $adjustments = HolidayRepaymentAdjustment::where('loan_id', $loan->id)->lockForUpdate()->get();
            $interestToReverse = round((float) $adjustments->sum('interest_added'), 2);
            if (round((float) ($loan->holiday_interest_amount ?? 0), 2) - $interestToReverse > 0.009) {
                // An unattributed legacy amount cannot be safely removed automatically.
                return null;
            }

            $lastInstallment = $installments->last();
            if ($interestToReverse > 0) {
                $loan->interest_amount = max(0, round((float) $loan->interest_amount - $interestToReverse, 2));
                $loan->interest_balance = max(0, round((float) $loan->interest_balance - $interestToReverse, 2));
                $loan->total_repayment = max(0, round((float) $loan->total_repayment - $interestToReverse, 2));
                $loan->total_balance = max(0, round((float) $loan->total_balance - $interestToReverse, 2));
                $loan->holiday_interest_amount = max(0, round((float) ($loan->holiday_interest_amount ?? 0) - $interestToReverse, 2));
                $lastInstallment->interest_due = max(0, round((float) $lastInstallment->interest_due - $interestToReverse, 2));
                $lastInstallment->total_due = max(0, round((float) $lastInstallment->total_due - $interestToReverse, 2));
                $lastInstallment->save();

                foreach ($installments as $installment) {
                    if ((int) $installment->installment_number < (int) $lastInstallment->installment_number) {
                        $installment->outstanding_balance = max(0, round((float) $installment->outstanding_balance - $interestToReverse, 2));
                        $installment->save();
                    }
                }
            }

            foreach ($installments as $installment) {
                $baselineDate = $installment->original_due_date ?? $installment->due_date;
                $installment->original_due_date = $baselineDate;
                $installment->due_date = $baselineDate;
                $installment->save();
            }

            $adjustments->each->delete();
            $loan->holiday_interest_amount = 0;
            $loan->first_payment_date = $installments->first()->original_due_date;
            $loan->maturity_date = $installments->last()->original_due_date;
            $loan->save();

            return $this->correct($loan);
        });
    }

    private function addHolidayInterest(Loan $loan, float $amount): void
    {
        $installments = $loan->installments()->orderBy('installment_number')->lockForUpdate()->get();
        $unpaid = $installments->filter(fn ($installment) =>
            ! in_array($installment->status, ['paid', 'waived'])
            && (float) $installment->total_due - (float) $installment->total_paid - (float) $installment->interest_exemption > 0.009
        )->values();

        if ($unpaid->isEmpty()) {
            return;
        }

        $loan->interest_amount = round((float) $loan->interest_amount + $amount, 2);
        $loan->interest_balance = round((float) $loan->interest_balance + $amount, 2);
        $loan->total_repayment = round((float) $loan->total_repayment + $amount, 2);
        $loan->total_balance = round((float) $loan->total_balance + $amount, 2);
        $loan->holiday_interest_amount = round((float) ($loan->holiday_interest_amount ?? 0) + $amount, 2);
        $loan->save();

        // Put the whole holiday-interest amount on the final unpaid installment.
        // Earlier balances must include the future amount, but earlier due amounts stay unchanged.
        $lastUnpaid = $unpaid->last();
        $lastUnpaid->interest_due = round((float) $lastUnpaid->interest_due + $amount, 2);
        $lastUnpaid->total_due = round((float) $lastUnpaid->total_due + $amount, 2);
        $lastUnpaid->save();

        foreach ($installments as $installment) {
            if ((int) $installment->installment_number < (int) $lastUnpaid->installment_number) {
                $installment->outstanding_balance = max(0, round((float) $installment->outstanding_balance + $amount, 2));
                $installment->save();
            }
        }
    }

    /**
     * Move any holiday interest spread across scheduled repayments onto the
     * final repayment. Loans with posted payments are left untouched because
     * moving amounts from a paid installment would rewrite payment history.
     */
    public function normalizeHolidayInterestAllocation(Loan $loan): array
    {
        return DB::transaction(function () use ($loan) {
            $loan = Loan::whereKey($loan->id)->lockForUpdate()->firstOrFail();
            $installments = $loan->installments()->orderBy('installment_number')->lockForUpdate()->get();
            if ($installments->isEmpty()) {
                return ['changed' => false, 'skipped' => true];
            }

            if ($loan->payments()->exists() || $installments->contains(fn ($installment) =>
                in_array($installment->status, ['paid', 'waived']) || (float) $installment->total_paid > 0.009
            )) {
                return ['changed' => false, 'skipped' => true];
            }

            $holidayInterest = max(
                round((float) HolidayRepaymentAdjustment::where('loan_id', $loan->id)->sum('interest_added'), 2),
                round((float) ($loan->holiday_interest_amount ?? 0), 2)
            );
            if ($holidayInterest <= 0) {
                return ['changed' => false, 'skipped' => false];
            }

            $normalInterest = max(0, round((float) $loan->interest_amount - $holidayInterest, 2));
            $baseRows = $normalInterest > 0.009
                ? app(RepaymentScheduleService::class)->rows($loan)
                : [];
            $baseInterestTotal = round((float) collect($baseRows)->sum('interest_due'), 2);
            $baseInterestByNumber = [];
            $allocatedInterest = 0;
            foreach ($installments as $index => $installment) {
                $row = collect($baseRows)->firstWhere('installment_number', (int) $installment->installment_number);
                if ($index === $installments->count() - 1) {
                    $baseInterest = round($normalInterest - $allocatedInterest, 2);
                } elseif ($normalInterest <= 0.009) {
                    $baseInterest = 0;
                } elseif ($baseInterestTotal > 0.009 && $row) {
                    $baseInterest = round((float) $row['interest_due'] * $normalInterest / $baseInterestTotal, 2);
                } else {
                    $baseInterest = round($normalInterest / $installments->count(), 2);
                }
                $baseInterestByNumber[$installment->installment_number] = $baseInterest;
                $allocatedInterest = round($allocatedInterest + $baseInterest, 2);
            }

            $finalInstallment = $installments->last();
            $changed = false;
            foreach ($installments as $installment) {
                $baseInterest = (float) ($baseInterestByNumber[$installment->installment_number] ?? 0);
                $targetInterest = round($baseInterest + ($installment->id === $finalInstallment->id ? $holidayInterest : 0), 2);
                $interestDelta = round($targetInterest - (float) $installment->interest_due, 2);
                $targetTotalDue = max(
                    0,
                    round((float) $installment->total_due + $interestDelta, 2),
                    round((float) $installment->principal_due + $targetInterest, 2)
                );

                if (abs($interestDelta) > 0.009 || abs($targetTotalDue - (float) $installment->total_due) > 0.009) {
                    $installment->interest_due = $targetInterest;
                    $installment->total_due = $targetTotalDue;
                    $installment->save();
                    $changed = true;
                }
            }

            return ['changed' => $changed, 'skipped' => false];
        });
    }

    public function ensureHolidayInterestOnFinalUnpaidInstallment(Loan $loan): void
    {
        DB::transaction(function () use ($loan) {
            $loan = Loan::whereKey($loan->id)->lockForUpdate()->firstOrFail();
            $holidayInterest = round((float) HolidayRepaymentAdjustment::where('loan_id', $loan->id)->sum('interest_added'), 2);
            if ($holidayInterest <= 0) {
                return;
            }

            $loanHolidayInterest = round((float) ($loan->holiday_interest_amount ?? 0), 2);
            $unrecordedLoanCharge = max(0, round($holidayInterest - $loanHolidayInterest, 2));
            if ($unrecordedLoanCharge > 0.009) {
                $loan->interest_amount = round((float) $loan->interest_amount + $unrecordedLoanCharge, 2);
                $loan->interest_balance = round((float) $loan->interest_balance + $unrecordedLoanCharge, 2);
                $loan->total_repayment = round((float) $loan->total_repayment + $unrecordedLoanCharge, 2);
                $loan->total_balance = round((float) $loan->total_balance + $unrecordedLoanCharge, 2);
                $loan->holiday_interest_amount = $holidayInterest;
                $loan->save();
            }

            $installments = $loan->installments()->orderBy('installment_number')->lockForUpdate()->get();
            $normalInterest = max(0, round((float) $loan->interest_amount - $holidayInterest, 2));
            $scheduledInterest = (float) $installments->sum('interest_due');
            $expectedScheduledInterest = round($normalInterest + $holidayInterest, 2);
            $missingInterest = max(0, round($expectedScheduledInterest - $scheduledInterest, 2));
            $missingScheduleTotal = max(0, round((float) $loan->total_repayment - (float) $installments->sum('total_due'), 2));

            $lastUnpaid = $installments->filter(fn ($installment) =>
                ! in_array($installment->status, ['paid', 'waived'])
                && (float) $installment->total_due - (float) $installment->total_paid - (float) $installment->interest_exemption > 0.009
            )->last();
            if (! $lastUnpaid) {
                return;
            }

            if ($missingInterest > 0.009) {
                $lastUnpaid->interest_due = round((float) $lastUnpaid->interest_due + $missingInterest, 2);
            }
            $dueFromComponents = round((float) $lastUnpaid->principal_due + (float) $lastUnpaid->interest_due, 2);
            $baseFinalDue = max(
                (float) $loan->installment_amount,
                round((float) $lastUnpaid->total_due - $holidayInterest, 2)
            );
            $targetFinalDue = max(
                round($baseFinalDue + $holidayInterest, 2),
                $dueFromComponents,
                (float) $lastUnpaid->total_due
            );
            $missingDue = max(
                $missingScheduleTotal,
                round($targetFinalDue - (float) $lastUnpaid->total_due, 2)
            );
            if ($missingDue > 0.009) {
                $lastUnpaid->total_due = round((float) $lastUnpaid->total_due + $missingDue, 2);
            }
            if ($missingInterest > 0.009 || $missingDue > 0.009) {
                $lastUnpaid->save();
            }
            if ($missingDue > 0.009) {
                foreach ($installments as $installment) {
                    if ((int) $installment->installment_number < (int) $lastUnpaid->installment_number) {
                        $installment->outstanding_balance = round((float) $installment->outstanding_balance + $missingDue, 2);
                        $installment->save();
                    }
                }
            }
        });
    }

    public function importTanzania(int $year): void
    {
        // Fixed URT public-holiday dates. Lunar holidays and presidential
        // proclamations must be entered after official confirmation.
        $dates = [
            '01-01' => "New Year's Day", '01-12' => 'Zanzibar Revolution Day',
            '04-07' => 'Karume Day', '04-26' => 'Union Day', '05-01' => "Workers' Day",
            '07-07' => 'Saba Saba', '08-08' => 'Nane Nane', '10-14' => 'Nyerere Day',
            '12-09' => 'Independence Day', '12-25' => 'Christmas Day', '12-26' => 'Boxing Day',
        ];
        foreach ($dates as $day => $name) {
            Holiday::firstOrCreate(['date' => "$year-$day"], ['name' => $name]);
        }
        $easter = CarbonImmutable::create($year, 3, 21)->addDays(easter_days($year, CAL_EASTER_ALWAYS_GREGORIAN));
        foreach ([-2 => 'Good Friday', 1 => 'Easter Monday'] as $offset => $name) {
            Holiday::firstOrCreate(['date' => $easter->addDays($offset)->toDateString()], ['name' => $name]);
        }
    }
}

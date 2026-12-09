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

    public function correct(Loan $loan, bool $includePaid = false): int
    {
        return DB::transaction(function () use ($loan, $includePaid) {
            $loan = Loan::whereKey($loan->id)->lockForUpdate()->firstOrFail();
            $holidays = Holiday::pluck('name', 'date')->all();
            $previous = null;
            $changed = 0;
            $holidayImpacts = [];
            foreach ($loan->installments()->orderBy('installment_number')->lockForUpdate()->get() as $installment) {
                $originalDueDate = CarbonImmutable::parse($installment->due_date);
                $date = $originalDueDate;
                $unpaid = (float) $installment->total_due - (float) $installment->total_paid - (float) $installment->interest_exemption > 0.009
                    && ! in_array($installment->status, ['paid', 'waived']);
                $impactedHolidayDates = [];
                if ($includePaid || $unpaid) {
                    while ($previous && $date->lte($previous)) {
                        if (isset($holidays[$date->toDateString()])) {
                            $impactedHolidayDates[] = $date->toDateString();
                        }
                        $date = $date->addWeek();
                    }
                    while (isset($holidays[$date->toDateString()])) {
                        $impactedHolidayDates[] = $date->toDateString();
                        $date = $date->addWeek();
                    }
                    if (! $date->isSameDay($installment->due_date)) {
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
            $interestToAdd = 0;
            foreach ($holidayImpacts as $holidayDate => $impacts) {
                $chargeable = collect($impacts)->contains(fn ($impact) => $impact['chargeable']);
                $alreadyCharged = HolidayRepaymentAdjustment::where('loan_id', $loan->id)
                    ->whereDate('holiday_date', $holidayDate)
                    ->where('interest_added', '>', 0)
                    ->exists();
                $interestAdded = $chargeable && ! $alreadyCharged ? self::INTEREST_PER_HOLIDAY : 0;
                $feeAssigned = false;
                foreach ($impacts as $impact) {
                    $record = HolidayRepaymentAdjustment::firstOrCreate(
                        ['loan_installment_id' => $impact['installment']->id, 'holiday_date' => $holidayDate],
                        [
                            'loan_id' => $loan->id,
                            'holiday_name' => $holidays[$holidayDate],
                            'original_due_date' => $impact['original_due_date'],
                            'rescheduled_due_date' => $impact['rescheduled_due_date'],
                            'expected_amount' => $impact['expected_amount'],
                            'interest_added' => $feeAssigned ? 0 : $interestAdded,
                        ]
                    );
                    if ($record->wasRecentlyCreated && (float) $record->interest_added > 0) {
                        $interestToAdd += (float) $record->interest_added;
                        $feeAssigned = true;
                    }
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

            $lastUnpaid = $installments->filter(fn ($installment) =>
                ! in_array($installment->status, ['paid', 'waived'])
                && (float) $installment->total_due - (float) $installment->total_paid - (float) $installment->interest_exemption > 0.009
            )->last();
            if (! $lastUnpaid) {
                return;
            }

            $dueFromComponents = round((float) $lastUnpaid->principal_due + (float) $lastUnpaid->interest_due, 2);
            $missingDue = max($missingInterest, round($dueFromComponents - (float) $lastUnpaid->total_due, 2));
            if ($missingInterest > 0.009) {
                $lastUnpaid->interest_due = round((float) $lastUnpaid->interest_due + $missingInterest, 2);
            }
            if ($missingDue > 0.009) {
                $lastUnpaid->total_due = round((float) $lastUnpaid->total_due + $missingDue, 2);
                $lastUnpaid->save();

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

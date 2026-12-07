<?php

namespace App\Services;

use App\Models\Holiday;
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
            $chargeableHolidays = [];
            foreach ($loan->installments()->orderBy('installment_number')->lockForUpdate()->get() as $installment) {
                $date = CarbonImmutable::parse($installment->due_date);
                $unpaid = (float) $installment->total_due - (float) $installment->total_paid - (float) $installment->interest_exemption > 0.009
                    && ! in_array($installment->status, ['paid', 'waived']);
                if ($includePaid || $unpaid) {
                    while ($previous && $date->lte($previous)) {
                        $date = $date->addWeek();
                    }
                    while (isset($holidays[$date->toDateString()])) {
                        if ($unpaid) {
                            $chargeableHolidays[$date->toDateString()] = true;
                        }
                        $date = $date->addWeek();
                    }
                    if (! $date->isSameDay($installment->due_date)) {
                        $installment->update(['due_date' => $date]);
                        $changed++;
                    }
                }
                $previous = $date;
            }
            if ($chargeableHolidays) {
                $this->addHolidayInterest($loan, count($chargeableHolidays) * self::INTEREST_PER_HOLIDAY);
            }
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
        if ((int) $loan->number_of_installments > 0) {
            $loan->installment_amount = round((float) $loan->total_repayment / (int) $loan->number_of_installments, 2);
        }
        $loan->save();

        $remainingCents = (int) round($amount * 100);
        $baseShare = intdiv($remainingCents, $unpaid->count());
        $extraCents = $remainingCents % $unpaid->count();
        $sharesById = [];
        foreach ($unpaid as $index => $installment) {
            $shareCents = $baseShare + ($index < $extraCents ? 1 : 0);
            $share = $shareCents / 100;
            $sharesById[$installment->id] = $share;
            $installment->interest_due = round((float) $installment->interest_due + $share, 2);
            $installment->total_due = round((float) $installment->total_due + $share, 2);
            $installment->save();
        }

        $remainingInterest = round($amount, 2);
        foreach ($installments as $installment) {
            $remainingInterest = max(0, round($remainingInterest - ($sharesById[$installment->id] ?? 0), 2));
            $installment->outstanding_balance = max(0, round((float) $installment->outstanding_balance + $remainingInterest, 2));
            $installment->save();
        }
    }

    public function importTanzania(int $year): void
    {
        // Fixed dates: Bank of Tanzania public holiday calendar.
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

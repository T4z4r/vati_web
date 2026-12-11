<?php

namespace App\Services;

use App\Models\Loan;
use App\Models\Member;

class MemberLoanSequenceService
{
    public function number(Member $member, ?Loan $currentLoan = null): int
    {
        $disbursedLoans = $member->loans()
            ->whereHas('disbursement')
            ->with('disbursement')
            ->get()
            ->sortBy(fn (Loan $loan) => [
                $loan->disbursement?->disbursed_at?->getTimestamp() ?? PHP_INT_MAX,
                (int) $loan->id,
            ])
            ->values();

        if ($currentLoan) {
            $index = $disbursedLoans->search(fn (Loan $loan) => (int) $loan->id === (int) $currentLoan->id);
            if ($index !== false) {
                return $index + 1;
            }
        }

        return $disbursedLoans->count() + 1;
    }

    public function label(int $number): string
    {
        $lastTwo = $number % 100;
        $suffix = in_array($lastTwo, [11, 12, 13], true)
            ? 'th'
            : match ($number % 10) {
                1 => 'st',
                2 => 'nd',
                3 => 'rd',
                default => 'th',
            };

        return "{$number}{$suffix} loan";
    }
}

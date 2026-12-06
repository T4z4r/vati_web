<?php

namespace App\Services;

use App\Models\Loan;
use App\Models\LoanApplication;
use App\Models\Member;
use App\Models\MemberSecurityAccount;
use Illuminate\Support\Facades\DB;

class SecurityDeductionCorrectionService
{
    public function estimate(?int $branchId = null): array
    {
        return $this->process($branchId, false);
    }

    public function correct(?int $branchId = null): array
    {
        $result = DB::transaction(fn () => $this->process($branchId, true));
        $result['message'] = sprintf(
            'Security credits applied to %d existing application(s) and %d pending loan(s). Disbursed loans were left unchanged.',
            $result['applications'],
            $result['loans']
        );

        return $result;
    }

    private function process(?int $branchId, bool $apply): array
    {
        $result = [
            'applications' => 0,
            'loans' => 0,
            'security_credit_applied' => 0.0,
            'application_samples' => [],
            'loan_samples' => [],
        ];
        $availableByMember = [];

        $ids = $this->eligibleApplications($branchId)
            ->orderBy('member_id')
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            $application = LoanApplication::query()->with(['product', 'loan'])
                ->when($apply, fn ($query) => $query->lockForUpdate())
                ->find($id);

            if (! $application || ! $this->isEligible($application)) {
                continue;
            }

            $member = Member::query()
                ->when($apply, fn ($query) => $query->lockForUpdate())
                ->find($application->member_id);

            if (! $member) {
                continue;
            }

            if (! array_key_exists($member->id, $availableByMember)) {
                $accountQuery = MemberSecurityAccount::query()->where('member_id', $member->id);
                if ($apply) {
                    $accountQuery->lockForUpdate();
                }
                $availableByMember[$member->id] = max(0, (float) ($accountQuery->value('balance') ?? 0));
            }

            $product = $application->product;
            if (! $product) {
                continue;
            }

            $loan = $application->loan;
            $loanIsPending = $loan && $loan->status->value === 'pending_disbursement' && ! $loan->disbursement()->exists();
            $appPrincipal = (float) $application->requested_amount;
            $appSecurity = (float) ($application->calc_security_amount
                ?? round($appPrincipal * ((float) $product->security_percentage / 100), 2));
            $loanPrincipal = $loanIsPending ? (float) $loan->principal_amount : null;
            $loanSecurity = $loanIsPending
                ? (float) ($loan->calc_security_amount ?? round($loanPrincipal * ((float) $product->security_percentage / 100), 2))
                : null;

            // The credit is assigned once per member, to the next outstanding application.
            $securityRequiredForCredit = $loanIsPending ? $loanSecurity : $appSecurity;
            $creditApplied = min($availableByMember[$member->id], max(0, $securityRequiredForCredit));
            $availableByMember[$member->id] = max(0, $availableByMember[$member->id] - $creditApplied);
            $appCharges = (float) ($application->calc_charges
                ?? ((float) ($application->calc_processing_fee ?? 0)
                    + (float) ($application->calc_insurance_fee ?? 0)
                    + (float) ($application->calc_vat ?? 0)));
            $appDeduction = max(0, round($appSecurity - min($appSecurity, $creditApplied), 2));
            $newAppReceivable = round($appPrincipal - $appDeduction - $appCharges, 2);
            $oldAppReceivable = (float) ($application->calc_amount_receivable
                ?? ($appPrincipal - $appSecurity - $appCharges));
            $oldAppDeduction = max(0, round($appPrincipal - $appCharges - $oldAppReceivable, 2));
            $applicationNeedsUpdate = abs($newAppReceivable - $oldAppReceivable) > 0.009
                || $application->calc_security_amount === null;

            if ($applicationNeedsUpdate) {
                $result['applications']++;
                if (count($result['application_samples']) < 10) {
                    $result['application_samples'][] = [
                        'application_number' => $application->application_number,
                        'old_receivable' => number_format($oldAppReceivable, 2, '.', ''),
                        'new_receivable' => number_format($newAppReceivable, 2, '.', ''),
                    ];
                }
                if ($apply) {
                    $application->update([
                        'calc_security_amount' => $appSecurity,
                        'calc_amount_receivable' => $newAppReceivable,
                    ]);
                }
            }

            if (! $loanIsPending) {
                $result['security_credit_applied'] += max(0, round($oldAppDeduction - $appDeduction, 2));
                continue;
            }

            $loanCharges = (float) ($loan->calc_charges
                ?? $loan->total_fees_and_vat
                ?? ((float) ($loan->processing_fee ?? 0)
                    + (float) ($loan->calc_insurance_fee ?? 0)
                    + (float) ($loan->calc_vat ?? 0)));
            $loanDeduction = max(0, round($loanSecurity - min($loanSecurity, $creditApplied), 2));
            $newLoanReceivable = round($loanPrincipal - $loanDeduction - $loanCharges, 2);
            $oldLoanReceivable = (float) ($loan->calc_amount_receivable
                ?? ($loanPrincipal - $loanSecurity - $loanCharges));
            $oldLoanDeduction = max(0, round($loanPrincipal - $loanCharges - $oldLoanReceivable, 2));
            $loanNeedsUpdate = abs($newLoanReceivable - $oldLoanReceivable) > 0.009
                || $loan->calc_security_amount === null;

            if (! $loanNeedsUpdate) {
                $result['security_credit_applied'] += max(0, round($oldLoanDeduction - $loanDeduction, 2));

                continue;
            }

            $result['loans']++;
            if (count($result['loan_samples']) < 10) {
                $result['loan_samples'][] = [
                    'loan_number' => $loan->loan_number,
                    'old_receivable' => number_format($oldLoanReceivable, 2, '.', ''),
                    'new_receivable' => number_format($newLoanReceivable, 2, '.', ''),
                ];
            }
            if ($apply) {
                $loan->update([
                    'calc_security_amount' => $loanSecurity,
                    'calc_amount_receivable' => $newLoanReceivable,
                ]);
            }
            $result['security_credit_applied'] += max(0, round($oldLoanDeduction - $loanDeduction, 2));
        }

        $result['security_credit_applied'] = round($result['security_credit_applied'], 2);

        return $result;
    }

    private function eligibleApplications(?int $branchId)
    {
        return LoanApplication::query()
            ->whereNotIn('status', ['draft', 'rejected', 'cancelled', 'disbursed'])
            ->when($branchId, fn ($query, $id) => $query->where('branch_id', $id))
            ->whereHas('member.securityAccount', fn ($query) => $query->where('balance', '>', 0))
            ->where(function ($query) {
                $query->whereDoesntHave('loan')
                    ->orWhereHas('loan', fn ($loan) => $loan
                        ->where('status', 'pending_disbursement')
                        ->whereDoesntHave('disbursement'));
            });
    }

    private function isEligible(LoanApplication $application): bool
    {
        if (in_array($application->status->value, ['draft', 'rejected', 'cancelled', 'disbursed'], true)) {
            return false;
        }

        $loan = $application->loan;

        return ! $loan || ($loan->status->value === 'pending_disbursement' && ! $loan->disbursement()->exists());
    }
}

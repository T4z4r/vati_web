<?php

namespace App\Services;

use App\Models\LoanApplication;
use App\Models\Loan;
use App\Models\Member;
use App\Models\MemberSecurityAccount;
use DomainException;
use Illuminate\Support\Facades\DB;

class SecurityDeductionCorrectionService
{
    public function estimate(LoanApplication $application): array
    {
        $application->loadMissing(['member.securityAccount', 'product', 'loan.disbursement']);

        if (! $this->isCorrectable($application)) {
            return ['eligible' => false, 'message' => 'Only applications not yet disbursed can be corrected.'];
        }

        $balance = (float) ($application->member?->securityAccount?->balance ?? 0);
        if ($balance <= 0) {
            return ['eligible' => false, 'message' => 'This member has no available security balance to apply.'];
        }

        return $this->figures($application, $balance);
    }

    public function correct(LoanApplication $application): array
    {
        return DB::transaction(function () use ($application) {
            $application = LoanApplication::query()
                ->lockForUpdate()
                ->findOrFail($application->id);

            $loan = Loan::query()
                ->where('loan_application_id', $application->id)
                ->lockForUpdate()
                ->first();
            $loan?->load('disbursement');
            $application->setRelation('loan', $loan);

            if (! $this->isCorrectable($application)) {
                throw new DomainException('Only applications not yet disbursed can be corrected.');
            }

            $member = Member::query()->lockForUpdate()->findOrFail($application->member_id);
            $account = MemberSecurityAccount::query()
                ->where('member_id', $member->id)
                ->lockForUpdate()
                ->first();
            $balance = max(0, (float) ($account?->balance ?? 0));
            if ($balance <= 0) {
                throw new DomainException('This member has no available security balance to apply.');
            }

            $application->load('product');
            $figures = $this->figures($application, $balance);
            if (! $figures['changed']) {
                throw new DomainException('This application already reflects the member’s available security credit.');
            }

            if ($figures['application_changed']) {
                $applicationValues = ['calc_amount_receivable' => $figures['application']['new_amount_receivable']];
                if ($application->calc_security_amount === null) {
                    $applicationValues['calc_security_amount'] = $figures['application']['security_required'];
                }
                $application->update($applicationValues);
            }

            if ($figures['loan_changed']) {
                $loanValues = ['calc_amount_receivable' => $figures['loan']['new_amount_receivable']];
                if ($application->loan->calc_security_amount === null) {
                    $loanValues['calc_security_amount'] = $figures['loan']['security_required'];
                }
                $application->loan->update($loanValues);
            }

            return $figures;
        });
    }

    private function figures(LoanApplication $application, float $balance): array
    {
        $product = $application->product;
        if (! $product) {
            throw new DomainException('The application has no loan product to calculate security.');
        }

        $loan = $application->loan;
        $loanIsPending = $loan
            && $loan->status->value === 'pending_disbursement'
            && ! $loan->disbursement;

        $applicationPrincipal = (float) $application->requested_amount;
        $applicationSecurity = (float) ($application->calc_security_amount
            ?? round($applicationPrincipal * ((float) $product->security_percentage / 100), 2));
        $loanPrincipal = $loanIsPending ? (float) $loan->principal_amount : null;
        $loanSecurity = $loanIsPending
            ? (float) ($loan->calc_security_amount
                ?? round($loanPrincipal * ((float) $product->security_percentage / 100), 2))
            : null;

        // An application with a pending loan represents the same request, so its
        // balance may be credited to that request only once.
        $securityRequiredForCredit = $loanIsPending ? $loanSecurity : $applicationSecurity;
        $creditApplied = min($balance, max(0, $securityRequiredForCredit));

        $applicationCharges = (float) ($application->calc_charges
            ?? ((float) ($application->calc_processing_fee ?? 0)
                + (float) ($application->calc_insurance_fee ?? 0)
                + (float) ($application->calc_vat ?? 0)));
        $applicationDeduction = max(0, round($applicationSecurity - min($applicationSecurity, $creditApplied), 2));
        $applicationNewReceivable = round($applicationPrincipal - $applicationDeduction - $applicationCharges, 2);
        $applicationOldReceivable = (float) ($application->calc_amount_receivable
            ?? ($applicationPrincipal - $applicationSecurity - $applicationCharges));
        $applicationChanged = abs($applicationNewReceivable - $applicationOldReceivable) > 0.009
            || $application->calc_security_amount === null;

        $loanFigures = null;
        $loanChanged = false;
        if ($loanIsPending) {
            $loanCharges = (float) ($loan->calc_charges
                ?? $loan->total_fees_and_vat
                ?? ((float) ($loan->processing_fee ?? 0)
                    + (float) ($loan->calc_insurance_fee ?? 0)
                    + (float) ($loan->calc_vat ?? 0)));
            $loanDeduction = max(0, round($loanSecurity - min($loanSecurity, $creditApplied), 2));
            $loanNewReceivable = round($loanPrincipal - $loanDeduction - $loanCharges, 2);
            $loanOldReceivable = (float) ($loan->calc_amount_receivable
                ?? ($loanPrincipal - $loanSecurity - $loanCharges));
            $loanChanged = abs($loanNewReceivable - $loanOldReceivable) > 0.009
                || $loan->calc_security_amount === null;
            $loanFigures = [
                'security_required' => $loanSecurity,
                'security_deduction' => $loanDeduction,
                'old_amount_receivable' => $loanOldReceivable,
                'new_amount_receivable' => $loanNewReceivable,
                'changed' => $loanChanged,
            ];
        }

        return [
            'eligible' => $applicationChanged || $loanChanged,
            'changed' => $applicationChanged || $loanChanged,
            'application_changed' => $applicationChanged,
            'loan_changed' => $loanChanged,
            'security_balance' => round($balance, 2),
            'security_credit_applied' => round($creditApplied, 2),
            'application' => [
                'security_required' => $applicationSecurity,
                'security_deduction' => $applicationDeduction,
                'old_amount_receivable' => $applicationOldReceivable,
                'new_amount_receivable' => $applicationNewReceivable,
                'changed' => $applicationChanged,
            ],
            'loan' => $loanFigures,
        ];
    }

    private function isCorrectable(LoanApplication $application): bool
    {
        if (in_array($application->status->value, ['draft', 'rejected', 'cancelled', 'disbursed'], true)) {
            return false;
        }

        $loan = $application->loan;

        return ! $loan || ($loan->status->value === 'pending_disbursement' && ! $loan->disbursement);
    }
}

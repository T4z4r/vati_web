<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Models\Loan;
use App\Models\LoanApplication;
use App\Models\LoanApproval;
use App\Models\Member;
use App\Models\SystemSetting;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class LoanApprovalService
{
    /**
     * When this setting is on, an application is approved the moment it enters
     * the review pipeline and a loan account awaiting disbursement is created.
     */
    public const AUTO_APPROVAL_SETTING = 'auto_approve_loan_applications';

    public const AUTO_APPROVAL_REMARKS = 'Automatically approved: automatic loan application approval is enabled in system settings.';

    public function __construct(private LoanCalculatorService $calculator, private NumberGeneratorService $numbers, private ApplicationComplianceService $compliance, private NotificationService $notifications) {}

    /**
     * Approve the application without a human decision when the setting is on.
     * Returns null when the setting is off or the automatic approval could not
     * be completed, leaving the application in the queue for manual review.
     */
    public function autoApproveIfEnabled(LoanApplication $application, User $actor): ?LoanApplication
    {
        if (! (bool) SystemSetting::get(self::AUTO_APPROVAL_SETTING, false)) {
            return null;
        }

        try {
            return $this->decide($application, $actor, 'approved', self::AUTO_APPROVAL_REMARKS);
        } catch (\Throwable $e) {
            // Automatic approval is a convenience, never a gate: a failure here
            // must not lose the submitted application, so it stays in the queue.
            report($e);

            return null;
        }
    }

    /**
     * Open the loan account an approved application is owed, priced on the
     * approved principal and term. Idempotent: an application that already
     * owns a loan keeps it, so a backfill run never double-issues.
     *
     * @throws DomainException when the application cannot be priced.
     */
    public function issueLoan(LoanApplication $application): Loan
    {
        if ($loan = $application->loan()->first()) {
            return $loan;
        }

        if (! $application->product) {
            throw new DomainException('This application has no linked loan product; a loan account cannot be opened.');
        }

        $approvedAmount = (float) ($application->recommended_amount ?: $application->requested_amount);
        if ($approvedAmount <= 0 || $approvedAmount > (float) $application->requested_amount) {
            throw new DomainException('Approved principal must be positive and cannot exceed the requested amount.');
        }
        $approvedDuration = (int) ($application->recommended_duration_months ?: $application->duration_months);
        $member = Member::query()->lockForUpdate()->findOrFail($application->member_id);
        $securityCredit = (float) ($member->securityAccount()->lockForUpdate()->value('balance') ?? 0);
        $figures = $this->calculator->calculate($application->product, $approvedAmount, $approvedDuration, $securityCredit);
        $installments = $this->calculator->installmentCount($application->product, $approvedDuration);
        // The starting debt is principal plus reducing-balance interest,
        // with the principal and interest balances tracked separately.
        $totalRepayment = round((float) $figures['total_repayment'], 2);
        // interest_amount is the per-installment interest; the balance
        // keeps the full interest owed over the whole tenure.
        $totalInterest = round((float) $figures['total_interest'], 2);

        return Loan::create([
            'loan_number' => $this->numbers->loan(),
            'loan_application_id' => $application->id,
            'member_id' => $application->member_id,
            'group_id' => $application->group_id,
            'loan_product_id' => $application->loan_product_id,
            'branch_id' => $application->branch_id,
            'principal_amount' => $figures['principal'],
            'interest_amount' => $figures['interest'],
            'interest_rate' => $figures['interest_rate'],
            'total_repayment' => $totalRepayment,
            'principal_balance' => $figures['principal'],
            'interest_balance' => $totalInterest,
            'total_balance' => $totalRepayment,
            'number_of_installments' => $installments,
            'installment_amount' => $figures['installment_amount'],
            'processing_fee' => $figures['processing_fee'],
            'transaction_charges' => 0,
            'other_charges' => 0,
            'total_fees_and_vat' => $figures['charges'],
            'calc_insurance_fee' => $figures['insurance_fee'],
            'calc_vat' => $figures['vat'],
            'calc_security_amount' => $figures['security_amount'],
            'calc_amount_receivable' => $figures['amount_receivable'],
            'calc_charges' => $figures['charges'],
        ]);
    }

    public function decide(LoanApplication $application, User $user, string $decision, ?string $remarks = null): LoanApplication
    {
        return DB::transaction(function () use ($application, $user, $decision, $remarks) {
            $application = LoanApplication::query()->lockForUpdate()->findOrFail($application->id);
            $from = $application->status->value;

            if (! in_array($from, ['submitted', 'lo_review', 'abm_review', 'bm_review', 'credit_review', 'recommended'], true)) {
                throw new DomainException('This application cannot be decided in its current state.');
            }

            $to = $decision === 'approved' ? ApplicationStatus::APPROVED : ApplicationStatus::REJECTED;
            LoanApproval::create([
                'loan_application_id' => $application->id,
                'user_id' => $user->id,
                'role' => $user->getRoleNames()->first() ?? 'user',
                'decision' => $decision,
                'from_status' => $from,
                'to_status' => $to->value,
                'remarks' => $remarks,
                'acted_at' => now(),
            ]);
            $application->update(['status' => $to]);

            if ($to === ApplicationStatus::APPROVED) {
                $this->issueLoan($application);
            }

            activity()->causedBy($user)->performedOn($application)->withProperties(['from' => $from, 'to' => $to->value])->log("Loan application {$decision}");
            $this->notifications->send(
                $this->notifications->applicationOriginators($application),
                'loan_application_'.$decision,
                'Loan application '.ucfirst($decision),
                "Application {$application->application_number} was {$decision}.",
                'loan_application',
                $application->id
            );

            return $application->refresh()->load('loan');
        });
    }
}

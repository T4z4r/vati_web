<?php

namespace App\Http\Resources;

use App\Services\LoanCalculatorService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LoanApplicationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $breakdown = null;
        if ($this->calc_total_repayment !== null) {
            $charges = (float) ($this->calc_charges ?? 0);
            $securityAmount = (float) ($this->calc_security_amount ?? 0);
            $amountReceivable = (float) ($this->calc_amount_receivable ?? ((float) $this->requested_amount - $securityAmount - $charges));
            $securityDeduction = max(0, round((float) $this->requested_amount - $charges - $amountReceivable, 2));
            $breakdown = [
                'principal' => number_format((float) $this->requested_amount, 2, '.', ''),
                'interest' => number_format((float) $this->calc_interest, 2, '.', ''),
                'processing_fee' => number_format((float) $this->calc_processing_fee, 2, '.', ''),
                'insurance_fee' => number_format((float) ($this->calc_insurance_fee ?? 0), 2, '.', ''),
                'vat' => number_format((float) ($this->calc_vat ?? 0), 2, '.', ''),
                'security_amount' => number_format($securityAmount, 2, '.', ''),
                'security_deduction' => number_format($securityDeduction, 2, '.', ''),
                'security_credit_applied' => number_format(max(0, $securityAmount - $securityDeduction), 2, '.', ''),
                'charges' => number_format($charges, 2, '.', ''),
                'amount_receivable' => number_format($amountReceivable, 2, '.', ''),
                'total_repayment' => number_format((float) $this->calc_total_repayment, 2, '.', ''),
            ];
        } elseif ($this->relationLoaded('product') && $this->product && $this->requested_amount && $this->duration_months) {
            try {
                $breakdown = collect(app(LoanCalculatorService::class)->calculate($this->product, (float) $this->requested_amount, (int) $this->duration_months))
                    ->map(fn ($v) => number_format($v, 2, '.', ''))->all();
            } catch (\Throwable) {}
        }

        return [
            'id' => $this->id,
            'application_number' => $this->application_number,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'application_date' => $this->application_date?->toDateString(),
            'expected_disbursement_date' => $this->expected_disbursement_date?->toDateString(),
            'member' => new MemberResource($this->whenLoaded('member')),
            'product' => $this->whenLoaded('product'),
            'group' => $this->whenLoaded('group'),
            'branch' => $this->whenLoaded('branch'),
            'application_type' => $this->application_type,
            'requested_amount' => $this->requested_amount,
            'principal_plus_interest' => $breakdown !== null
                ? number_format((float) $this->requested_amount + (float) $breakdown['interest'], 2, '.', '')
                : null,
            'amount_receivable' => $breakdown['amount_receivable'] ?? null,
            'security_amount' => $breakdown['security_amount'] ?? null,
            'security_deduction' => $breakdown['security_deduction'] ?? null,
            'security_credit_applied' => $breakdown['security_credit_applied'] ?? null,
            'recommended_amount' => $this->recommended_amount,
            'duration_months' => $this->duration_months,
            'recommended_duration_months' => $this->recommended_duration_months,
            'risk_level' => $this->risk_level,
            'assigned_credit_officer_id' => $this->assigned_credit_officer_id,
            'assigned_by' => $this->whenLoaded('assignedBy', fn () => ['id' => $this->assignedBy->id, 'name' => $this->assignedBy->name]),
            'created_by' => $this->whenLoaded('creator', fn () => ['id' => $this->creator->id, 'name' => $this->creator->name]),
            'existing_loan_balance' => $this->existing_loan_balance,
            'refinancing_amount' => $this->refinancing_amount,
            'increment_amount' => $this->increment_amount,
            'loan_purpose' => $this->loan_purpose,
            'business_summary' => $this->business_summary,
            'status' => $this->status?->value,
            'calculator_breakdown' => $breakdown,
            'assessment' => $this->whenLoaded('assessment'),
            'utilizations' => $this->whenLoaded('utilizations'),
            'approvals' => $this->whenLoaded('approvals'),
            'group_witnesses' => $this->whenLoaded('groupWitnesses'),
            'loan_term' => $this->whenLoaded('term'),
            'consented_at' => $this->consented_at,
            'cancellation_deadline' => $this->cancellation_deadline,
            'applicant_signature_path' => $this->applicant_signature_path,
            'applicant_thumbprint_path' => $this->applicant_thumbprint_path,
            'guarantors' => $this->whenLoaded('guarantors'),
            'documents' => $this->whenLoaded('documents'),
            'requirements' => [
                'submission' => [
                    'attachments_required' => false,
                    'applicant_evidence_required' => false,
                    'guarantor_evidence_required' => false,
                ],
                'approval' => [
                    'attachments_required' => false,
                    'applicant_evidence_required' => true,
                    'complete_guarantors_required' => 0,
                    'confirmed_group_witnesses_required' => $this->relationLoaded('product') ? $this->product->required_group_witnesses : null,
                ],
            ],
            'nominees' => $this->when($this->relationLoaded('member') && $this->member->relationLoaded('nominees'), fn () => $this->member->nominees),
            'cancellation' => $this->whenLoaded('cancellation'),
            'witness_progress' => $this->when($this->relationLoaded('product'), fn () => [
                'required' => $this->product->required_group_witnesses,
                'confirmed' => $this->relationLoaded('groupWitnesses') ? $this->groupWitnesses->whereNotNull('confirmed_at')->count() : null,
            ]),
            'loan' => $this->whenLoaded('loan'),
            'submitted_at' => $this->submitted_at,
            'credit_review_attempt' => $this->credit_review_attempt,
        ];
    }
}

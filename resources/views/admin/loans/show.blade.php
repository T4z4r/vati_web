@extends('layouts.admin')
@section('title', $loan->loan_number)
@section('content')
    @php($status = $loan->effective_status->value)
    @php($disbursedDate = $loan->disbursement_date ?? $loan->disbursement?->disbursed_at)
    @php($paymentMethods = ['cash' => __('Cash'), 'mpesa' => 'M-Pesa', 'airtel_money' => 'Airtel Money', 'mixx' => 'Mixx', 'halopesa' => 'HaloPesa', 'bank_transfer' => __('Bank transfer')])
    <div class="page-head">
        <div style="display:flex;align-items:center;gap:16px">@include('admin.partials.member-photo', ['member' => $loan->member, 'size' => 88])<div>
                <p class="eyebrow">{{ $loan->loan_number }}</p>
                <h1>{{ $loan->member->first_name }} {{ $loan->member->last_name }}</h1>
                <p>{{ $loan->product->name }} · {{ $loan->group->group_name }}</p>
                <p><strong>{{ $loanSequenceLabel }}</strong></p>
                <p>{{ __('Disbursement date') }}: {{ $disbursedDate?->format('d M Y') ?? '—' }}</p>
            </div>
        </div>
        <div class="head-actions">
            <a class="btn btn-secondary" href="{{ route('admin.loans.index') }}"><span class="ph ph-arrow-left" aria-hidden="true"></span> {{ __('Back') }}</a>
            <span class="badge {{ $status }}">{{ __(ucwords(str_replace('_', ' ', $status))) }}</span>
            @hasanyrole('super_admin|head_office_admin')
                @if($loan->installments->isNotEmpty())
                    <button class="btn btn-secondary" type="button" data-bs-toggle="modal" data-bs-target="#correctLoanHolidayScheduleModal">{{ __('Correct holiday schedule') }}</button>
                @endif
            @endhasanyrole
        </div>
    </div>
    @hasanyrole('super_admin|head_office_admin')
        @if($loan->installments->isNotEmpty())
            <div class="modal fade" id="correctLoanHolidayScheduleModal" tabindex="-1" aria-labelledby="correctLoanHolidayScheduleTitle" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
                    <form method="POST" action="{{ route('admin.loans.holiday-correction', $loan) }}">
                        @csrf
                        <div class="modal-header">
                            <h2 class="modal-title" id="correctLoanHolidayScheduleTitle">{{ __('Correct holiday schedule') }}</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p>{{ __('Recalculate holiday dates and charges for this loan using the current Tanzania holiday calendar. Holiday interest remains on the final unpaid repayment.') }}</p>
                            <p class="muted">{{ __('Posted payments are preserved. Confirm that the holiday calendar is correct before proceeding.') }}</p>
                        </div>
                        <div class="modal-footer">
                            <button class="btn btn-secondary" type="button" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                            <button class="btn btn-primary">{{ __('Correct this loan') }}</button>
                        </div>
                    </form>
                </div></div>
            </div>
        @endif
    @endhasanyrole
    <div class="stats">
        <div class="stat gold"><small>{{ __('Principal') }}</small><strong>TZS
                {{ number_format($loan->principal_amount) }}</strong></div>
        <div class="stat"><small>{{ __('Total repayment') }}</small><strong>TZS
                {{ number_format($loan->total_repayment) }}</strong></div>
        <div class="stat"><small>{{ __('Outstanding') }}</small><strong>TZS
                {{ number_format($loan->total_balance) }}</strong>
            <div class="progress"><span
                    style="width:{{ $loan->total_repayment ? max(0, 100 - ($loan->total_balance / $loan->total_repayment) * 100) : 0 }}%"></span>
            </div>
        </div>
        <div class="stat"><small>{{ __('Installment') }}</small><strong>TZS
                {{ number_format($loan->installment_amount) }}</strong><em>{{ $loan->number_of_installments }}
                {{ __('installments') }}</em></div>
    </div>
    <h2 class="section-title">{{ __('Interest') }}</h2>
    <table class="detail-table">
        <tbody>
            <tr><th>{{ __('Total interest') }}</th><td class="money">TZS {{ number_format((float) $loan->interest_amount, 2) }}</td></tr>
        </tbody>
    </table>
    <h2 class="section-title">{{ __('Fees and charges') }}</h2>
    <table class="detail-table">
        <tbody>
            <tr><th>{{ __('Processing fee') }}</th><td class="money">TZS {{ number_format((float) $loan->processing_fee, 2) }}</td></tr>
            <tr><th>{{ __('Insurance fee') }}</th><td class="money">TZS {{ number_format((float) $loan->calc_insurance_fee, 2) }}</td></tr>
            <tr><th>{{ __('VAT') }}</th><td class="money">TZS {{ number_format((float) $loan->calc_vat, 2) }}</td></tr>
            <tr><th>{{ __('Security amount') }}</th><td class="money">TZS {{ number_format((float) $loan->calc_security_amount, 2) }}</td></tr>
            <tr><th>{{ __('Security deduction on this loan') }}</th><td class="money">TZS {{ number_format((float) $loan->security_deduction, 2) }}</td></tr>
            <tr><th>{{ __('Amount receivable after deductions') }}</th><td class="money">TZS {{ number_format((float) $loan->amount_receivable, 2) }}</td></tr>
        </tbody>
    </table>
    @if ($status === 'pending_disbursement')
        <div class="card">
            <div class="card-head">
                <h2>{{ __('Disburse approved loan') }}</h2>
            </div>
            <form class="card-body" method="POST" action="{{ route('admin.loans.disburse', $loan) }}">@csrf<div
                    class="form-grid"><label>{{ __('Method') }}<select name="method">
                            <option value="cash">{{ __('Cash') }}</option>
                            <option value="mpesa">M-Pesa</option>
                            <option value="airtel_money">Airtel Money</option>
                            <option value="mixx">Mixx</option>
                            <option value="bank_transfer">{{ __('Bank transfer') }}</option>
                        </select></label><label>{{ __('Recipient number') }}<input
                            name="recipient_number"></label><label>{{ __('Reference') }}<input
                            name="reference_number"></label><label>{{ __('Issued date') }}<input type="date"
                            name="issued_date"
                            max="{{ today()->format('Y-m-d') }}"
                            value="{{ old('issued_date', today()->format('Y-m-d')) }}"></label></div>
                <div class="form-actions"><button class="btn btn-primary"
                        data-confirm="{{ __('Disburse this loan and generate its repayment schedule?') }}">{{ __('Confirm disbursement') }}</button>
                </div>
            </form>
        </div><br>
    @endif
    <div class="grid-2">
        @php($holidayAdjustmentsByDate = $loan->holidayRepaymentAdjustments->groupBy(fn ($adjustment) => $adjustment->holiday_date->toDateString()))
        @php($ledgerHolidayInterest = (float) $loan->holidayRepaymentAdjustments->sum('interest_added'))
        @php($holidayInterestTotal = $ledgerHolidayInterest > 0 ? $ledgerHolidayInterest : (float) ($loan->holiday_interest_amount ?? 0))
        <div>
            <div class="card">
                <div class="card-head">
                    <h2>{{ __('Repayment schedule') }}</h2>
                    <span>{{ $loan->installments->where('status', 'paid')->count() }} / {{ $loan->number_of_installments }}
                        {{ __('paid') }}</span>
                    @if($holidayInterestTotal > 0 || $holidayAdjustmentsByDate->isNotEmpty())
                        <button class="btn btn-sm btn-secondary" type="button" data-bs-toggle="modal" data-bs-target="#holidayInterestBreakdown">{{ __('Holiday interest breakdown') }}</button>
                    @endif
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>{{ __('Due date') }}</th>
                                <th>{{ __('Due') }}</th>
                                <th>{{ __('Holiday interest added') }}</th>
                                <th>{{ __('Paid') }}</th>
                                <th>{{ __('Balance') }}</th>
                                <th>{{ __('Status') }}</th>
                                <th>{{ __('Repayment') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @php($lastUnpaidInstallment = $loan->installments->filter(fn ($installment) => !in_array($installment->status, ['paid', 'waived']) && (float) $installment->total_due - (float) $installment->total_paid - (float) $installment->interest_exemption > 0.009)->sortByDesc('installment_number')->first())
                            @php($normalLoanInterest = max(0, (float) $loan->interest_amount - $holidayInterestTotal))
                            @php($scheduledHolidayInterest = max(0, (float) $loan->installments->sum('interest_due') - $normalLoanInterest))
                            @php($unallocatedHolidayInterest = max(0, round($holidayInterestTotal - $scheduledHolidayInterest, 2)))
                            @forelse($loan->installments as $item)
                                @php($isFinalUnpaidInstallment = $lastUnpaidInstallment && $item->id === $lastUnpaidInstallment->id)
                                @php($installmentDue = max((float) $item->total_due, (float) $item->principal_due + (float) $item->interest_due) + ($isFinalUnpaidInstallment ? $unallocatedHolidayInterest : 0))
                                @php($installmentBalance = max(0, $installmentDue - (float) $item->total_paid - (float) $item->interest_exemption))
                                <tr>
                                    <td>{{ $item->installment_number }}</td>
                                    <td>{{ $item->due_date->format('d M Y') }}</td>
                                    <td class="money">{{ number_format($installmentDue, 2) }}</td>
                                    <td class="money">
                                        @if($isFinalUnpaidInstallment && $holidayInterestTotal > 0)
                                            {{ number_format($holidayInterestTotal, 2) }}
                                            <button class="btn btn-sm btn-secondary" type="button" data-bs-toggle="modal" data-bs-target="#holidayInterestBreakdown">{{ __('View holidays') }}</button>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="money">{{ number_format($item->total_paid, 2) }}</td>
                                    <td class="money">{{ number_format($installmentBalance, 2) }}</td>
                                    <td><span
                                            class="badge {{ $item->status }}">{{ __(ucwords(str_replace('_', ' ', $item->status))) }}</span>
                                    </td>
                                    <td>
                                        @if (in_array($status, ['active', 'overdue']) && $installmentBalance > 0)
                                            @can('collect-payments')
                                                <form method="POST" action="{{ route('admin.payments.store', $loan) }}"
                                                    class="repayment-form">@csrf<input
                                                        type="hidden" name="loan_installment_id"
                                                        value="{{ $item->id }}"><label
                                                        style="margin:0;min-width:115px"><small>{{ __('Amount') }}</small><input
                                                            type="number" name="amount" min="0.01"
                                                            max="{{ number_format($installmentBalance, 2, '.', '') }}"
                                                            step="0.01"
                                                            value="{{ number_format($installmentBalance, 2, '.', '') }}"
                                                            required></label><label
                                                            style="margin:0;min-width:100px"><small>{{ __('Method') }}</small><select
                                                            name="payment_method" data-select2="false">
                                                            <option value="cash">{{ __('Cash') }}</option>
                                                            <option value="mpesa">M-Pesa</option>
                                                            <option value="airtel_money">Airtel Money</option>
                                                            <option value="mixx">Mixx</option>
                                                            <option value="bank_transfer">{{ __('Bank') }}</option>
                                                        </select></label><label
                                                        style="margin:0;min-width:140px"><small>{{ __('Repayment date') }}</small><input
                                                            type="date" name="paid_at"
                                                            value="{{ today()->toDateString() }}"></label><button class="btn btn-sm btn-primary"
                                                        data-confirm="{{ __('Confirm this installment repayment?') }}">{{ __('Confirm repayment') }}</button>
                                                </form>
                                            @else
                                                <span class="muted">{{ __('No collection permission') }}</span>
                                            @endcan
                                        @else
                                            <span class="muted">{{ __('Completed') }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="empty"><span class="ph ph-tray empty-icon" aria-hidden="true"></span>{{ __('Schedule will appear after disbursement.') }}
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div><br>
            @if($holidayInterestTotal > 0 || $holidayAdjustmentsByDate->isNotEmpty())
                <div class="card" style="margin-bottom:16px">
                    <div class="card-head">
                        <h2>{{ __('Holidays affecting this loan') }}</h2>
                        <span>{{ __('Total holiday interest') }}: TZS {{ number_format($holidayInterestTotal, 2) }}</span>
                    </div>
                    @if($holidayAdjustmentsByDate->isNotEmpty())
                        <div class="card-body muted">{{ __('The holiday column shows the actual public holiday. Original due dates are repayment dates, not holiday dates.') }}</div>
                        <div class="table-wrap"><table>
                            <thead><tr><th>{{ __('Holiday and date') }}</th><th>{{ __('Affected installment') }}</th><th>{{ __('Original repayment due date') }}</th><th>{{ __('Rescheduled repayment date') }}</th><th>{{ __('Interest accrued for holiday') }}</th></tr></thead>
                            <tbody>
                                @foreach($holidayAdjustmentsByDate as $holidayDateAdjustments)
                                    @php($holidayAdjustment = $holidayDateAdjustments->first())
                                    @foreach($holidayDateAdjustments as $holidayAdjustment)
                                        <tr>
                                            <td>{{ $holidayAdjustment->holiday_name }} · {{ $holidayAdjustment->holiday_date->format('d M Y') }}</td>
                                            <td>#{{ $holidayAdjustment->installment->installment_number }}</td>
                                            <td>{{ $holidayAdjustment->original_due_date->format('d M Y') }}</td>
                                            <td>{{ $holidayAdjustment->rescheduled_due_date->format('d M Y') }}</td>
                                            <td class="money">TZS {{ number_format((float) $holidayAdjustment->interest_added, 2) }}</td>
                                        </tr>
                                    @endforeach
                                @endforeach
                            </tbody>
                            <tfoot><tr><th colspan="4">{{ __('Total holiday interest') }}</th><th class="money">TZS {{ number_format($ledgerHolidayInterest, 2) }}</th></tr></tfoot>
                        </table></div>
                    @else
                        <div class="card-body muted">{{ __('No holiday adjustment dates are recorded for this loan.') }}</div>
                    @endif
                </div>
            @endif
            @if($holidayInterestTotal > 0 || $holidayAdjustmentsByDate->isNotEmpty())
                <div class="modal fade" id="holidayInterestBreakdown" tabindex="-1" aria-labelledby="holidayInterestBreakdownTitle" aria-hidden="true">
                    <div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
                        <div class="modal-header">
                            <div>
                                <h2 class="modal-title" id="holidayInterestBreakdownTitle">{{ __('Holiday interest breakdown') }}</h2>
                                <p class="muted mb-0">{{ __('Interest is charged once for each distinct holiday date that moves a repayment.') }}</p>
                            </div>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            @if($holidayAdjustmentsByDate->isNotEmpty())
                                <p class="muted">{{ __('The holiday date is separate from each installment’s original repayment due date.') }}</p>
                                <div class="table-wrap"><table>
                                    <thead><tr><th>{{ __('Holiday and date') }}</th><th>{{ __('Affected installment') }}</th><th>{{ __('Original repayment due date') }}</th><th>{{ __('Rescheduled repayment date') }}</th><th>{{ __('Interest accrued for holiday') }}</th></tr></thead>
                                    <tbody>
                                        @foreach($holidayAdjustmentsByDate as $holidayDateAdjustments)
                                            @foreach($holidayDateAdjustments as $holidayAdjustment)
                                                <tr>
                                                    <td>{{ $holidayAdjustment->holiday_name }} · {{ $holidayAdjustment->holiday_date->format('d M Y') }}</td>
                                                    <td>#{{ $holidayAdjustment->installment->installment_number }}</td>
                                                    <td>{{ $holidayAdjustment->original_due_date->format('d M Y') }}</td>
                                                    <td>{{ $holidayAdjustment->rescheduled_due_date->format('d M Y') }}</td>
                                                    <td class="money">TZS {{ number_format((float) $holidayAdjustment->interest_added, 2) }}</td>
                                                </tr>
                                            @endforeach
                                        @endforeach
                                    </tbody>
                                    <tfoot><tr><th>{{ __('Total accrued') }}</th><th class="money">TZS {{ number_format($ledgerHolidayInterest, 2) }}</th><th colspan="3"></th></tr></tfoot>
                                </table></div>
                            @else
                                <p>{{ __('This loan has TZS :amount in holiday interest, but no holiday adjustment records are available to identify the dates.', ['amount' => number_format($holidayInterestTotal, 2)]) }}</p>
                            @endif
                        </div>
                    </div></div>
                </div>
            @endif
            <div class="card">
                <div class="card-head">
                    <h2>{{ __('Payment history') }}</h2>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>{{ __('Receipt') }}</th>
                                <th>{{ __('Date') }}</th>
                                <th>{{ __('Method') }}</th>
                                <th>{{ __('Amount') }}</th>
                                <th>{{ __('Status') }}</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($loan->payments->sortByDesc('paid_at') as $payment)
                                <tr>
                                    <td>{{ $payment->payment_number }}</td>
                                    <td>{{ $payment->paid_at->format('d M Y H:i') }}</td>
                                    <td>{{ $paymentMethods[$payment->payment_method] ?? __(ucwords(str_replace('_', ' ', $payment->payment_method))) }}</td>
                                    <td class="money">TZS {{ number_format($payment->amount) }}</td>
                                    <td><span class="badge {{ $payment->status }}">{{ __(ucwords($payment->status)) }}</span></td>
                                    <td>
                                        @if ($payment->status === 'posted')
                                            <form method="POST" action="{{ route('admin.payments.reverse', $payment) }}">
                                                @csrf<input type="hidden" name="reason"
                                                    value="Reversed by authorized web portal user"><button
                                                    class="btn btn-sm btn-danger"
                                                    data-confirm="{{ __('Reverse this payment and restore balances?') }}">{{ __('Reverse') }}</button>
                                            </form>
                                        @endif
                                    </td>
                            </tr>@empty<tr>
                                    <td colspan="6" class="empty"><span class="ph ph-tray empty-icon" aria-hidden="true"></span>{{ __('No repayments posted.') }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div>
            @if (in_array($status, ['active', 'overdue']))
                <div class="card">
                    <div class="card-head">
                        <h2>{{ __('Post repayment') }}</h2>
                    </div>
                    <form class="card-body" method="POST" action="{{ route('admin.payments.store', $loan) }}">@csrf<div
                            class="form-grid"><label>{{ __('Amount (TZS)') }}<input type="number" name="amount"
                                    min="1" max="{{ $loan->total_balance }}"
                                    required></label><label>{{ __('Method') }}<select name="payment_method">
                                    <option value="cash">{{ __('Cash') }}</option>
                                    <option value="mpesa">M-Pesa</option>
                                    <option value="airtel_money">Airtel Money</option>
                                    <option value="mixx">Mixx</option>
                                    <option value="bank_transfer">{{ __('Bank transfer') }}</option>
                                </select></label><label>{{ __('Reference') }}<input
                                    name="reference_number"></label><label>{{ __('Paid at') }}<input type="datetime-local"
                                    name="paid_at" value="{{ now()->format('Y-m-d\TH:i') }}"></label><label
                                class="full">{{ __('Remarks') }}<input name="remarks"></label></div>
                        <div class="form-actions"><button class="btn btn-gold">{{ __('Post repayment') }}</button></div>
                    </form>
                </div><br>
                <div class="card">
                    <div class="card-head">
                        <h2>{{ __('Early settlement') }}</h2>
                    </div>
                    <form class="card-body" method="POST" action="{{ route('admin.loans.settle', $loan) }}">@csrf<p
                            class="muted">
                            {{ __('The combined cash, security offset, and interest waiver must exactly clear') }} TZS
                            {{ number_format($loan->total_balance) }}.</p>
                        <div class="form-grid"><label>{{ __('Cash payment') }}<input type="number" name="cash_payment"
                                    min="0"
                                    value="{{ $loan->total_balance }}"></label><label>{{ __('Security offset') }}<input
                                    type="number" name="security_offset" min="0"
                                    value="0"></label><label>{{ __('Interest waived') }}<input type="number"
                                    name="interest_waived" min="0" max="{{ $loan->interest_balance }}"
                                    value="0"></label><label>{{ __('Security refund') }}<input type="number"
                                    name="security_refund" min="0" value="0"></label></div>
                        <div class="form-actions"><button class="btn btn-danger"
                                data-confirm="{{ __('Settle and close this loan?') }}">{{ __('Settle loan') }}</button>
                        </div>
                    </form>
                </div>
            @endif
            <br>
            @if (auth()->user()->hasAnyRole(['super_admin', 'head_office_admin']))
                <div class="card">
                    <div class="card-head">
                        <h2>{{ __('Automated correction') }}</h2>
                    </div>
                    <form class="card-body" method="POST" action="{{ route('admin.loans.correct', $loan) }}">@csrf<p
                            class="muted">
                            {{ __('Recalculate fee, VAT, security, repayment, and schedule figures using the current product configuration.') }}</p>
                        <div class="form-grid"><label><input type="checkbox" name="include_schedule" value="1"
                                    checked> {{ __('Regenerate the repayment schedule when safe') }}</label></div>
                        <div class="form-actions"><button class="btn btn-gold"
                                data-confirm="{{ __('Autocorrect the figures for this loan using the current configuration?') }}">{{ __('Autocorrect all figures') }}</button>
                        </div>
                    </form>
                </div>
                <div class="card">
                    <div class="card-head">
                        <h2>{{ __('Revert to application') }}</h2>
                    </div>
                    <form class="card-body" method="POST" action="{{ route('admin.loans.revert', $loan) }}">@csrf<p
                            class="muted">
                            {{ __('Delete this loan and return its application to an editable reverted status. Only possible when the loan has no payments or security activity unless force revert is used.') }}</p>
                        <div class="form-actions"><button class="btn btn-danger"
                                data-confirm="{{ __('Delete this loan and mark its application as reverted? Choose force revert to also delete payments, security activity, and other associated loan data. This cannot be undone.') }}"
                                data-force-text="{{ __('Force revert and delete associated data') }}"
                                data-trash-text="{{ __('Revert loan only') }}">{{ __('Revert loan') }}</button>
                        </div>
                    </form>
                </div>
                <br>
            @endif
            <h2 class="section-title">{{ __('Loan details') }}</h2>
                <table class="detail-table">
                    <tbody>
                        <tr>
                            <th>{{ __('Disbursement date') }}</th><td>{{ $disbursedDate?->format('d M Y') ?? '—' }}</td>
                        </tr>
                        <tr>
                            <th>{{ __('Maturity') }}</th><td>{{ $loan->maturity_date?->format('d M Y') ?? '—' }}</td>
                        </tr>
                        <tr>
                            <th>{{ __('Principal balance') }}</th><td class="money">TZS {{ number_format($loan->principal_balance) }}</td>
                        </tr>
                        <tr>
                            <th>{{ __('Interest balance') }}</th><td class="money">TZS {{ number_format($loan->interest_balance) }}</td>
                        </tr>
                    </tbody>
                </table>
        </div>
    </div>
    <br>
    @if (in_array($status, ['active', 'overdue']))
        @can('issue-default-notices')
            <div class="card">
                <div class="card-head">
                    <h2>{{ __('Fourteen-day default notice') }}</h2><span>{{ $loan->defaultNotices->count() }}
                        {{ __('issued') }}</span>
                </div>
                <form class="card-body" method="POST" action="{{ route('admin.loans.default-notices.store', $loan) }}">
                    @csrf
                    <div class="form-grid">
                        <label>{{ __('Delivery method') }}<select name="delivery_method">
                                <option value="hand">{{ __('Hand delivery') }}</option>
                                <option value="sms">SMS</option>
                                <option value="email">{{ __('Email') }}</option>
                                <option value="registered_mail">{{ __('Registered mail') }}</option>
                            </select></label>
                        <label>{{ __('Delivery reference') }}<input name="delivery_reference"></label>
                    </div>
                    <div class="form-actions"><button class="btn btn-danger"
                            data-confirm="{{ __('Issue a formal 14-day default notice?') }}">{{ __('Issue notice') }}</button>
                    </div>
                </form>
            </div>
        @endcan
    @endif

    @if ($status === 'settled')
        <div class="card">
            <div class="card-head">
                <h2>{{ __('Loan-clearance authorization') }}</h2>
                <span>{{ __(ucwords($loan->clearance?->status ?? 'pending')) }}</span>
            </div>
            @if ($loan->clearance?->status === 'authorized')
                <div class="card-body">
                    <p>{{ __('This member has no debts or dues left with VATI, and VATI has no loan dues outstanding to the member.') }}
                    </p>
                    <p class="muted">{{ __('Authorized') }}
                        {{ $loan->clearance->authorized_at?->format('d M Y H:i') }}</p>
                </div>
            @else
                @can('authorize-loan-clearances')
                    <form class="card-body" method="POST" enctype="multipart/form-data"
                        action="{{ route('admin.loans.clearance.store', $loan) }}">
                        @csrf
                        <div class="form-grid"><label>{{ __('Branch-manager signature') }}<input type="file"
                                    name="manager_signature" accept="image/*"
                                    required></label><label>{{ __('Comments') }}<input name="comments"></label></div>
                        <div class="form-actions"><button
                                class="btn btn-primary">{{ __('Authorize loan clearance') }}</button></div>
                    </form>
                @endcan
            @endif
        </div>
    @endif
@endsection

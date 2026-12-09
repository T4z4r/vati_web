@extends('layouts.admin')
@section('title', $application->application_number)
@section('content')
@php
    $status = $application->status->value;
    $member = $application->member;
    $kyc = $member->kyc;
    $fullName = trim(collect([$member->first_name, $member->middle_name, $member->last_name])->filter()->implode(' '));
    $money = fn ($value) => 'TZS '.number_format((float) ($value ?? 0), 2);
    $display = fn ($value, $fallback = 'Not recorded') => filled($value) ? $value : $fallback;
    $canDecideApplication = in_array($status, ['submitted', 'lo_review', 'abm_review', 'bm_review', 'credit_review', 'recommended']);
@endphp

<div class="page-head">
    <div style="display:flex;align-items:center;gap:16px">
        @include('admin.partials.member-photo', ['member' => $member, 'size' => 88])
        <div>
            <p class="eyebrow">{{ $application->application_number }}</p>
            <h1>{{ $application->member->first_name }} {{ $application->member->last_name }}</h1>
            <p>{{ $application->product->name }} · {{ $application->group->group_name }}</p>
        </div>
    </div>
    <div class="head-actions">
        <a class="btn btn-secondary" href="{{ route('admin.loan-applications.index') }}"><span class="ph ph-arrow-left" aria-hidden="true"></span> {{ __('Back') }}</a>
        <span class="badge {{ $status }}">{{ str_replace('_', ' ', $status) }}</span>
        <a class="btn btn-secondary" href="{{ route('admin.loan-applications.export', $application) }}">Pakua PDF ya ombi</a>
        @if(in_array($status, ['draft', 'submitted', 'reverted'], true))
            <a class="btn btn-secondary" href="{{ route('admin.loan-applications.edit', $application) }}">Hariri rasimu</a>
        @endif
        @if(in_array($status, ['draft', 'reverted'], true))
            <form method="POST" action="{{ route('admin.loan-applications.submit', $application) }}">@csrf<button class="btn btn-primary">Wasilisha kwa ukaguzi</button></form>
        @endif
        @if($application->cancellation_deadline && !$application->cancellation && !$application->loan?->disbursement)
            <form method="POST" action="{{ route('admin.loan-applications.cancel', $application) }}">@csrf<input type="hidden" name="reason" value="Mwombaji ametumia haki ya kughairi"><button class="btn btn-danger" data-confirm="Ughairi ombi hili?">Ghairi ombi</button></form>
        @endif
        @if($canDecideApplication)
            @can('approve-loan-applications')
                <button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#approveApplicationModal">Idhinisha ombi</button>
            @endcan
            @can('reject-loan-applications')
                <button class="btn btn-danger" type="button" data-bs-toggle="modal" data-bs-target="#rejectApplicationModal">Kataa ombi</button>
            @endcan
        @endif
        @if($application->loan)<a class="btn btn-primary" href="{{ route('admin.loans.show', $application->loan) }}">Fungua mkopo <span class="ph ph-arrow-right" aria-hidden="true"></span></a>@endif
    </div>
</div>

@if($securityCreditCorrection['eligible'])
    <div class="card" style="margin-top:16px">
        <div class="card-head">
            <h2>{{ __('Apply existing security credit to this application') }}</h2>
            <span class="badge">{{ __('Not yet disbursed') }}</span>
        </div>
        <div class="card-body">
            <p class="muted">{{ __('This keeps the original percentage and fee calculations. It applies the member’s current security balance to this application and updates only the remaining security deduction and amount receivable.') }}</p>
            <div class="detail-grid" style="margin-top:12px">
                <div class="detail"><small>{{ __('Previous loan amount') }}{{ $previousLoan ? ' · '.$previousLoan->loan_number : '' }}</small><strong>{{ $previousLoan ? $money($previousLoan->principal_amount) : '—' }}</strong></div>
                <div class="detail"><small>{{ __('Security balance available') }}</small><strong>{{ $money($securityCreditCorrection['security_balance']) }}</strong></div>
                <div class="detail"><small>{{ __('Security amount originally calculated') }}</small><strong>{{ $money($securityCreditCorrection['application']['security_required']) }}</strong></div>
                <div class="detail"><small>{{ __('Security credit applied') }}</small><strong>{{ $money($securityCreditCorrection['security_credit_applied']) }}</strong></div>
                <div class="detail"><small>{{ __('Security deduction after credit') }}</small><strong>{{ $money($securityCreditCorrection['application']['security_deduction']) }}</strong></div>
                <div class="detail"><small>{{ __('Application receivable') }}</small><strong>{{ $money($securityCreditCorrection['application']['old_amount_receivable']) }} → {{ $money($securityCreditCorrection['application']['new_amount_receivable']) }}</strong></div>
                @if($securityCreditCorrection['loan'])
                    <div class="detail"><small>{{ __('Pending loan receivable') }}</small><strong>{{ $money($securityCreditCorrection['loan']['old_amount_receivable']) }} → {{ $money($securityCreditCorrection['loan']['new_amount_receivable']) }}</strong></div>
                @endif
            </div>
            @hasanyrole('super_admin|head_office_admin')
                <form method="POST" action="{{ route('admin.loan-applications.correct-security-credit', $application) }}" style="margin-top:16px">
                    @csrf
                    <button class="btn btn-primary" data-confirm="Apply the available security credit to this application?">{{ __('Correct this application’s security deduction') }}</button>
                </form>
            @endhasanyrole
        </div>
    </div>
@endif

@if($application->loan && $application->loan->holidayRepaymentAdjustments->isNotEmpty())
    @php($lastHolidayRepayment = $application->loan->installments->filter(fn ($item) => !in_array($item->status, ['paid', 'waived']) && (float) $item->total_due - (float) $item->total_paid - (float) $item->interest_exemption > 0.009)->sortByDesc('installment_number')->first() ?? $application->loan->installments->sortByDesc('installment_number')->first())
    <div class="card" style="margin-top:16px">
        <div class="card-head">
            <h2>{{ __('Holiday repayment adjustments') }}</h2>
            @if($lastHolidayRepayment)<span>{{ __('Interest charged on repayment') }} #{{ $lastHolidayRepayment->installment_number }} · {{ $lastHolidayRepayment->due_date->format('d M Y') }}</span>@endif
            <a class="btn btn-sm btn-secondary" href="{{ route('admin.loans.show', $application->loan) }}">{{ __('View loan') }}</a>
        </div>
        <div class="card-body">
            <p class="muted">{{ __('Holiday interest is charged on the last unpaid repayment. An earlier holiday can shift an installment onto a later holiday, so its originally scheduled date may be different from the holiday date shown.') }}</p>
            <div class="table-wrap"><table>
                <thead><tr><th>{{ __('Holiday date') }}</th><th>{{ __('Affected installments') }}</th><th>{{ __('Expected total') }}</th><th>{{ __('Originally scheduled date(s)') }}</th><th>{{ __('Rescheduled date(s)') }}</th><th>{{ __('Holiday interest added') }}</th><th>{{ __('Charged on final repayment') }}</th></tr></thead>
                <tbody>@foreach($application->loan->holidayRepaymentAdjustments->groupBy(fn ($adjustment) => $adjustment->holiday_date->toDateString()) as $holidayAdjustments)
                    @php($holidayAdjustment = $holidayAdjustments->first())
                    <tr>
                        <td>{{ $holidayAdjustment->holiday_name }} · {{ $holidayAdjustment->holiday_date->format('d M Y') }}</td>
                        <td>{{ $holidayAdjustments->map(fn ($adjustment) => $adjustment->installment->installment_number)->unique()->implode(', ') }}</td>
                        <td class="money">{{ $money($holidayAdjustments->sum('expected_amount')) }}</td>
                        <td>{{ $holidayAdjustments->map(fn ($adjustment) => $adjustment->original_due_date->format('d M Y'))->unique()->implode(', ') }}</td>
                        <td>{{ $holidayAdjustments->map(fn ($adjustment) => $adjustment->rescheduled_due_date->format('d M Y'))->unique()->implode(', ') }}</td>
                        <td class="money">{{ $money($holidayAdjustments->sum('interest_added')) }}</td>
                        <td>{{ $lastHolidayRepayment ? '#'.$lastHolidayRepayment->installment_number.' · '.$lastHolidayRepayment->due_date->format('d M Y') : '—' }}</td>
                    </tr>
                @endforeach</tbody>
                <tfoot><tr><th colspan="5">{{ __('Total holiday interest') }}</th><th class="money">{{ $money($application->loan->holidayRepaymentAdjustments->sum('interest_added')) }}</th><th></th></tr></tfoot>
            </table></div>
        </div>
    </div>
@endif

@if($canDecideApplication)
    @can('approve-loan-applications')
        <div class="modal fade" id="approveApplicationModal" tabindex="-1" aria-labelledby="approveApplicationTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <div>
                            <p class="eyebrow">Loan decision</p>
                            <h2 class="modal-title" id="approveApplicationTitle">Idhinisha ombi</h2>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <form method="POST" action="{{ route('admin.loan-applications.approve', $application) }}">
                        @csrf
                        <div class="modal-body">
                            <label>Maoni ya uidhinishaji<textarea name="remarks" rows="5"></textarea></label>
                        </div>
                        <div class="modal-footer">
                            <button class="btn btn-secondary" type="button" data-bs-dismiss="modal">Ghairi</button>
                            <button class="btn btn-primary">Idhinisha ombi</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endcan
    @can('reject-loan-applications')
        <div class="modal fade" id="rejectApplicationModal" tabindex="-1" aria-labelledby="rejectApplicationTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <div>
                            <p class="eyebrow">Loan decision</p>
                            <h2 class="modal-title" id="rejectApplicationTitle">Kataa ombi</h2>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <form method="POST" action="{{ route('admin.loan-applications.reject', $application) }}">
                        @csrf
                        <div class="modal-body">
                            <p class="muted">Record a clear reason for rejecting this loan application.</p>
                            <label>Sababu ya kukataa<textarea name="remarks" minlength="5" rows="5" required></textarea></label>
                        </div>
                        <div class="modal-footer">
                            <button class="btn btn-secondary" type="button" data-bs-dismiss="modal">Ghairi</button>
                            <button class="btn btn-danger">Kataa ombi</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endcan
@endif

<div class="stats">
    <div class="stat gold"><small>Requested amount</small><strong>TZS {{ number_format($application->requested_amount) }}</strong></div>
    <div class="stat"><small>{{ __('Expected repayment weeks') }}</small><strong>{{ $expectedRepaymentWeeks }} {{ __('weeks') }}</strong></div>
    <div class="stat"><small>Loan terms</small><strong>{{ $application->term?->version ?? 'Not accepted' }}</strong><em>{{ $application->consented_at?->format('d M Y H:i') }}</em></div>
    <div class="stat"><small>Guarantors</small><strong>{{ $application->guarantors->count() }} <em class="muted">(optional)</em></strong></div>
    <div class="stat"><small>Nominee allocation</small><strong>{{ number_format($application->member->nominees->sum('percentage'), 2) }}%</strong></div>
</div>

@include('admin.loan-applications.partials.pdf-details')

<div class="grid-2">
    <div>
        <h2 class="section-title">Utayari wa uzingatiaji</h2>
            <table class="detail-table">
                <tbody>
                    <tr><th>Applicant signature</th><td>{{ $application->applicant_signature_path ? 'Captured' : 'Missing' }}</td></tr>
                    <tr><th>Applicant thumbprint</th><td>{{ $application->applicant_thumbprint_path ? 'Captured' : 'Missing' }}</td></tr>
                    <tr><th>Cooling-off deadline</th><td>{{ $application->cancellation_deadline?->format('d M Y H:i') ?? 'Not started' }}</td></tr>
                    <tr><th>Documents verified</th><td>{{ $application->documents->where('verification_status', 'verified')->count() }} / {{ $application->documents->where('is_required', true)->count() }}</td></tr>
                </tbody>
            </table>

        <br><div class="card">
            <div class="card-head"><h2>Taarifa za wateule</h2><span>{{ number_format($member->nominees->sum('percentage'), 2) }}%</span></div>
            <div class="table-wrap"><table><thead><tr><th>Jina</th><th>Uhusiano</th><th>Asilimia</th><th>Uthibitisho wa mteja</th></tr></thead><tbody>
                @forelse($member->nominees as $nominee)
                    <tr><td>{{ $nominee->name }}</td><td>{{ $display($nominee->relationship) }}</td><td>{{ number_format((float) $nominee->percentage, 2) }}%</td><td>{{ $nominee->attested_at?->format('d M Y H:i') ?? ($nominee->signature_path ? 'Signed' : 'Not attested') }}</td></tr>
                @empty<tr><td colspan="4" class="empty"><span class="ph ph-tray empty-icon" aria-hidden="true"></span>No nominees recorded.</td></tr>@endforelse
            </tbody></table></div>
        </div>

        <br><div class="card">
            <div class="card-head"><h2>Tamko la wadhamini</h2><span>{{ $application->guarantors->count() }} wamewekwa</span></div>
            <div class="table-wrap"><table><thead><tr><th>Aina</th><th>Jina</th><th>Uhusiano</th><th>Simu</th><th>Kitambulisho cha taifa / mpiga kura</th><th>Anwani ya makazi</th><th>Ushahidi</th><th>Imekubaliwa</th></tr></thead><tbody>
                @forelse($application->guarantors as $guarantor)
                    <tr><td>{{ str($guarantor->guarantor_type)->replace('_', ' ')->title() }}</td><td>{{ $guarantor->name }}</td><td>{{ $display($guarantor->relationship) }}</td><td>{{ $display($guarantor->phone) }}</td><td>{{ $display($guarantor->national_id ?: $guarantor->voter_id) }}</td><td>{{ $display(collect([$guarantor->house_number, $guarantor->street, $guarantor->ward, $guarantor->district, $guarantor->region])->filter()->implode(', ')) }}</td><td>Signature {{ $guarantor->signature_path ? '✓' : '—' }} · Thumbprint {{ $guarantor->thumbprint_path ? '✓' : '—' }} · Joint photo {{ $guarantor->joint_photo_path ? '✓' : '—' }}</td><td>{{ $guarantor->declaration_accepted_at?->format('d M Y H:i') ?? 'Not accepted' }}</td></tr>
                @empty<tr><td colspan="8" class="empty"><span class="ph ph-tray empty-icon" aria-hidden="true"></span>No guarantors captured.</td></tr>@endforelse
            </tbody></table></div>
        </div>

        @if(in_array($status, ['draft', 'reverted'], true))
            <br><div class="card">
                <div class="card-head"><h2>Tamko na ushahidi wa mwombaji</h2></div>
                <form class="card-body" method="POST" enctype="multipart/form-data" action="{{ route('admin.loan-applications.compliance.applicant', $application) }}">
                    @csrf @method('PUT')
                    <p class="muted">Accepts the currently active, versioned VATI loan terms and starts the three-day cancellation period.</p>
                    <div class="form-grid">
                        <label>Applicant signature image<input type="file" name="applicant_signature" accept="image/*" required></label>
                        <label>Applicant thumbprint image<input type="file" name="applicant_thumbprint" accept="image/*" required></label>
                        <label class="full check"><input type="checkbox" name="accept_declaration" value="1" required> Applicant has read and accepted the declaration</label>
                    </div>
                    <div class="form-actions"><button class="btn btn-primary">Hifadhi ridhaa ya mwombaji</button></div>
                </form>
            </div>

            <br><div class="card">
                <div class="card-head"><h2>Wateule</h2><span>Lazima jumla iwe 100%</span></div>
                <form class="card-body" method="POST" action="{{ route('admin.loan-applications.compliance.nominees', $application) }}">
                    @csrf @method('PUT')
                    <div class="form-grid">
                        @for($i = 0; $i < 1; $i++)
                            <label>Nominee {{ $i + 1 }} name<input name="nominees[{{ $i }}][name]" value="{{ $application->member->nominees[$i]->name ?? '' }}" {{ $i === 0 ? 'required' : '' }}></label>
                            <label>Relationship<input name="nominees[{{ $i }}][relationship]" value="{{ $application->member->nominees[$i]->relationship ?? '' }}" {{ $i === 0 ? 'required' : '' }}></label>
                            <label>Allocation %<input type="number" step="0.01" min="0" max="100" name="nominees[{{ $i }}][percentage]" value="{{ $application->member->nominees[$i]->percentage ?? 100 }}" required></label>
                        @endfor
                    </div>
                    <div class="form-actions"><button class="btn btn-gold">Hifadhi mgao wa wateule</button></div>
                </form>
            </div>

            <br><div class="card">
                <div class="card-head"><h2>Ongeza tamko la mdhamini</h2><span>{{ $application->guarantors->count() }} wamewekwa</span></div>
                <form class="card-body" method="POST" enctype="multipart/form-data" action="{{ route('admin.loan-applications.compliance.guarantors', $application) }}">
                    @csrf
                    <div class="form-grid">
                        <label>Type<select name="guarantor_type"><option value="family">Family</option><option value="non_family">Non-family</option></select></label>
                        <label>Full name<input name="name" required></label><label>Relationship<input name="relationship" required></label>
                        <label>Phone<input name="phone" required></label><label>National ID<input name="national_id"></label>
                        <label>Signature image<input type="file" name="signature" accept="image/*" required></label>
                        <label>Thumbprint image<input type="file" name="thumbprint" accept="image/*" required></label>
                        <label>Joint photo with applicant<input type="file" name="joint_photo" accept="image/*" required></label>
                        <label class="full check"><input type="checkbox" name="accept_declaration" value="1" required> Guarantor accepts legal responsibility declaration</label>
                    </div>
                    <div class="form-actions"><button class="btn btn-primary">Ongeza mdhamini</button></div>
                </form>
            </div>
        @endif
    </div>

    <div>
        <div class="card">
            <div class="card-head"><h2>Viambatisho vya hiari</h2><span>{{ $application->documents->count() }} zimepakiwa</span></div>
            <div class="card-body">
                @forelse($application->documents as $document)
                    <div class="detail" style="margin-bottom:10px">
                        <small>{{ $document->getDocumentTypeLabel() }}</small>
                        <strong>{{ $document->verification_status }}</strong>
                        <span class="muted">{{ $document->original_name ?: basename($document->file_path) }}</span>
                        <div style="margin-top:8px; display:flex; gap:8px; flex-wrap:wrap">
                            <button type="button" class="btn btn-sm btn-secondary" data-bs-toggle="modal" data-bs-target="#loanDocumentPreviewModal" data-document-preview data-document-url="{{ route('admin.loan-applications.documents.view', [$application, $document]) }}" data-document-download-url="{{ route('admin.loan-applications.documents.download', [$application, $document]) }}" data-document-name="{{ $document->original_name ?: basename($document->file_path) }}" data-document-mime="{{ $document->mime_type }}"><span class="ph ph-eye" aria-hidden="true"></span> {{ __('View') }}</button>
                            <a class="btn btn-sm btn-secondary" href="{{ route('admin.loan-applications.documents.download', [$application, $document]) }}"><span class="ph ph-download-simple" aria-hidden="true"></span> {{ __('Download') }}</a>
                        </div>
                    </div>
                    @can('verify-loan-documents')
                        @if($document->verification_status === 'pending')
                            <form method="POST" action="{{ route('admin.loan-applications.compliance.documents.verify', [$application, $document]) }}">@csrf<input type="hidden" name="decision" value="verified"><button class="btn btn-sm btn-primary">Thibitisha</button></form>
                        @endif
                    @endcan
                @empty<p class="empty"><span class="ph ph-tray empty-icon" aria-hidden="true"></span>No supporting documents uploaded yet.</p>@endforelse

                <form method="POST" enctype="multipart/form-data" action="{{ route('admin.loan-applications.compliance.documents', $application) }}">
                    @csrf
                    <label>Document type<select name="document_type">
                        <option value="">Select document</option>
                        @foreach(\App\Services\ApplicationComplianceService::SUPPORT_DOCUMENT_LABELS as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select></label>
                    <label>PDF or image<input type="file" name="document" accept=".pdf,image/*" required></label>
                    <div class="form-actions"><button class="btn btn-gold">Pakia kiambatisho</button></div>
                </form>
            </div>
        </div>
        @include('admin.partials.document-preview-modal', ['id' => 'loanDocumentPreviewModal'])

        <br><div class="card">
            <div class="card-head"><h2>Mashahidi wa kikundi</h2><span>{{ $application->groupWitnesses->count() }} wamethibitishwa</span></div>
            <div class="card-body">
                <div class="table-wrap"><table><thead><tr><th>Member</th><th>Phone</th><th>Confirmed</th><th>Signature</th></tr></thead><tbody>
                    @forelse($application->groupWitnesses as $witness)
                        <tr><td>{{ $witness->member->first_name }} {{ $witness->member->last_name }}</td><td>{{ $witness->member->phone }}</td><td>{{ $witness->confirmed_at?->format('d M Y H:i') }}</td><td>{{ $witness->signature_path ? 'Captured' : 'Not captured' }}</td></tr>
                    @empty<tr><td colspan="4" class="empty"><span class="ph ph-tray empty-icon" aria-hidden="true"></span>No group witnesses confirmed.</td></tr>@endforelse
                </tbody></table></div>
                @if(!in_array($status, ['approved', 'rejected', 'disbursed', 'cancelled']))
                    <form method="POST" action="{{ route('admin.loan-applications.witnesses.store', $application) }}">@csrf<label>Add eligible witness<select name="member_id" required><option value="">Select group member</option>@foreach($eligibleWitnesses as $witness)<option value="{{ $witness->id }}">{{ $witness->membership_number }} · {{ $witness->first_name }} {{ $witness->last_name }}</option>@endforeach</select></label><div class="form-actions"><button class="btn btn-gold">Confirm witness</button></div></form>
                @endif
            </div>
        </div>

        <br><div class="card">
            <div class="card-head"><h2>Mapendekezo na uthibitisho</h2><span>Maamuzi {{ $application->approvals->count() }}</span></div>
            <div class="table-wrap"><table><thead><tr><th>Officer</th><th>Role</th><th>Decision</th><th>Remarks</th><th>Date</th></tr></thead><tbody>
                @forelse($application->approvals as $approval)
                    <tr><td>{{ $display($approval->user?->name) }}</td><td>{{ str($approval->role)->replace('_', ' ')->title() }}</td><td><span class="badge {{ $approval->decision }}">{{ $approval->decision }}</span></td><td>{{ $display($approval->remarks) }}</td><td>{{ $approval->acted_at?->format('d M Y H:i') }}</td></tr>
                @empty<tr><td colspan="5" class="empty"><span class="ph ph-tray empty-icon" aria-hidden="true"></span>No recommendations or approvals recorded.</td></tr>@endforelse
            </tbody></table></div>
            @if($application->assignedCreditOfficer || $application->latestCreditReview)
                <div class="card-body">
                    <table class="detail-table">
                        <tbody>
                            <tr><th>Assigned credit officer</th><td>{{ $display($application->assignedCreditOfficer?->name) }}</td></tr>
                            <tr><th>Latest credit review</th><td>{{ $display($application->latestCreditReview?->decision) }} · {{ $display($application->latestCreditReview?->overall_risk) }}</td></tr>
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

    </div>
</div>
@endsection

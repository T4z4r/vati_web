@extends('layouts.admin')
@section('title', __('Repayment holidays'))
@section('content')
<div class="page-head">
    <div>
        <h1>{{ __('Repayment holidays') }}</h1>
        <p>{{ __('Repayments falling on public holidays are moved forward by seven days, repeating if necessary. TZS 2,500 is added to loan interest for each skipped holiday. Later installments move forward to prevent overlapping dates.') }}</p>
        <a href="{{ route('admin.system.settings') }}">{{ __('System Settings') }}</a>
    </div>
    <div class="head-actions">
        <button class="btn btn-secondary" type="button" data-bs-toggle="modal" data-bs-target="#importHolidaysModal">{{ __('Import holidays') }}</button>
        <button class="btn btn-secondary" type="button" data-bs-toggle="modal" data-bs-target="#confirmAllHolidaysModal">{{ __('Confirm all holiday dates') }}</button>
        <button class="btn btn-secondary" type="button" data-bs-toggle="modal" data-bs-target="#rebuildAllHolidaySchedulesModal">{{ __('Rebuild all holiday schedules') }}</button>
        <button class="btn btn-secondary" type="button" data-bs-toggle="modal" data-bs-target="#normalizeHolidayInterestModal">{{ __('Consolidate holiday interest') }}</button>
        <button class="btn btn-secondary" type="button" data-bs-toggle="modal" data-bs-target="#viewExpectedRepaymentsModal">{{ __('View expected repayments') }}</button>
        <button class="btn btn-secondary" type="button" data-bs-toggle="modal" data-bs-target="#correctHolidaySchedulesModal">{{ __('Correct schedules') }}</button>
        <button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#addHolidayModal">{{ __('Add holiday') }}</button>
    </div>
</div>

@if(session('success'))<div class="card card-body">{{ session('success') }}</div>@endif
@if($errors->any())<div class="card card-body">{{ $errors->first() }}</div>@endif

<div class="modal fade" id="confirmAllHolidaysModal" tabindex="-1" aria-labelledby="confirmAllHolidaysTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <form method="POST" action="{{ route('admin.system.holidays.confirm-all') }}">
            @csrf
            <div class="modal-header"><h2 class="modal-title" id="confirmAllHolidaysTitle">{{ __('Confirm all holiday dates') }}</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <p>{{ __('This imports fixed public holidays and Easter for every year covered by unpaid disbursed-loan schedules, then corrects matching installments. Each affected holiday date adds TZS 2,500 to the loan interest.') }}</p>
                <p class="muted">{{ __('Enter confirmed Eid, Maulid and specially declared holiday dates separately. Paid installments are left unchanged.') }}</p>
            </div>
            <div class="modal-footer"><button class="btn btn-secondary" type="button" data-bs-dismiss="modal">{{ __('Cancel') }}</button><button class="btn btn-primary">{{ __('Confirm and update schedules') }}</button></div>
        </form>
    </div></div>
</div>

<div class="modal fade" id="rebuildAllHolidaySchedulesModal" tabindex="-1" aria-labelledby="rebuildAllHolidaySchedulesTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <form method="POST" action="{{ route('admin.system.holidays.rebuild-all') }}">
            @csrf
            <div class="modal-header"><h2 class="modal-title" id="rebuildAllHolidaySchedulesTitle">{{ __('Rebuild all holiday schedules') }}</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <p>{{ __('This clears prior holiday reschedules and accrued holiday charges for eligible disbursed loans, restores each installment to its saved original due date, and reapplies the current holiday calendar.') }}</p>
                <p class="muted">{{ __('Loans with payment history are reconciled without changing posted payments, and missing holiday details reuse interest already accrued. Loans with holiday charges that still cannot be matched are reported for review. Correct the holiday calendar before rebuilding.') }}</p>
            </div>
            <div class="modal-footer"><button class="btn btn-secondary" type="button" data-bs-dismiss="modal">{{ __('Cancel') }}</button><button class="btn btn-primary">{{ __('Rebuild eligible schedules') }}</button></div>
        </form>
    </div></div>
</div>

<div class="modal fade" id="normalizeHolidayInterestModal" tabindex="-1" aria-labelledby="normalizeHolidayInterestTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <form method="POST" action="{{ route('admin.system.holidays.normalize-interest') }}">
            @csrf
            <div class="modal-header"><h2 class="modal-title" id="normalizeHolidayInterestTitle">{{ __('Consolidate holiday interest') }}</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <p>{{ __('This removes holiday-interest portions from earlier repayment installments and places the full holiday-interest amount on the final repayment for each disbursed loan.') }}</p>
                <p class="muted">{{ __('Loans with posted payments or paid installments are skipped to preserve payment history. Use this after confirming the holiday calendar.') }}</p>
            </div>
            <div class="modal-footer"><button class="btn btn-secondary" type="button" data-bs-dismiss="modal">{{ __('Cancel') }}</button><button class="btn btn-primary">{{ __('Consolidate interest') }}</button></div>
        </form>
    </div></div>
</div>

<div class="card card-body">
    <h2>{{ __('Holiday calendar') }}</h2>
    <div class="table-wrap"><table>
        <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Name') }}</th><th>{{ __('Options') }}</th></tr></thead>
        <tbody>
        @forelse($holidays as $holiday)
            <tr>
                <td>{{ $holiday->date->format('d M Y') }}</td>
                <td>{{ $holiday->name }}</td>
                <td style="display:flex;gap:8px;flex-wrap:wrap">
                    <a class="btn btn-sm btn-secondary" href="{{ route('admin.system.holidays.index', ['date' => $holiday->date->toDateString()]) }}">{{ __('View expected repayments') }}</a>
                    <button class="btn btn-sm btn-secondary" type="button" data-bs-toggle="modal" data-bs-target="#editHoliday{{ $holiday->id }}">{{ __('Correct holiday') }}</button>
                    <button class="btn btn-sm btn-danger" type="button" data-bs-toggle="modal" data-bs-target="#removeHoliday{{ $holiday->id }}">{{ __('Remove') }}</button>
                </td>
            </tr>
        @empty
            <tr><td colspan="3" class="empty">{{ __('No holidays have been added yet.') }}</td></tr>
        @endforelse
        </tbody>
    </table></div>
</div>

<div class="modal fade" id="importHolidaysModal" tabindex="-1" aria-labelledby="importHolidaysTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <form method="POST" action="{{ route('admin.system.holidays.import') }}">
            @csrf
            <div class="modal-header"><h2 class="modal-title" id="importHolidaysTitle">{{ __('Import Tanzania holidays') }}</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <p class="muted">{{ __('Adds Tanzania’s fixed public holidays and the calculated Good Friday and Easter Monday dates. The Public Holidays Act also observes two days of Id-ul-Fitr, one day of Id-el-Haj and Maulidi. These lunar dates must be entered after official confirmation; do not use estimates. Add any specially proclaimed public holidays separately. Existing dates are preserved.') }}</p>
                <label>{{ __('Year') }}<input type="number" name="year" min="2000" max="2100" value="{{ old('year', now()->year) }}" required></label>
            </div>
            <div class="modal-footer"><button class="btn btn-secondary" type="button" data-bs-dismiss="modal">{{ __('Cancel') }}</button><button class="btn btn-primary">{{ __('Import holidays') }}</button></div>
        </form>
    </div></div>
</div>

<div class="modal fade" id="addHolidayModal" tabindex="-1" aria-labelledby="addHolidayTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <form method="POST" action="{{ route('admin.system.holidays.store') }}">
            @csrf
            <div class="modal-header"><h2 class="modal-title" id="addHolidayTitle">{{ __('Add or update a holiday') }}</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <label>{{ __('Date') }}<input type="date" name="date" value="{{ old('date') }}" required></label>
                <label>{{ __('Name') }}<input name="name" maxlength="255" value="{{ old('name') }}" required></label>
            </div>
            <div class="modal-footer"><button class="btn btn-secondary" type="button" data-bs-dismiss="modal">{{ __('Cancel') }}</button><button class="btn btn-primary">{{ __('Save holiday') }}</button></div>
        </form>
    </div></div>
</div>

<div class="modal fade" id="viewExpectedRepaymentsModal" tabindex="-1" aria-labelledby="viewExpectedRepaymentsTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <form method="GET" action="{{ route('admin.system.holidays.index') }}">
            <div class="modal-header"><h2 class="modal-title" id="viewExpectedRepaymentsTitle">{{ __('View expected repayments') }}</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body"><label>{{ __('Holiday or repayment date') }}<input type="date" name="date" value="{{ $selectedDate ?? old('date') }}" required></label></div>
            <div class="modal-footer"><button class="btn btn-secondary" type="button" data-bs-dismiss="modal">{{ __('Cancel') }}</button><button class="btn btn-primary">{{ __('View repayments') }}</button></div>
        </form>
    </div></div>
</div>

<div class="modal fade" id="correctHolidaySchedulesModal" tabindex="-1" aria-labelledby="correctHolidaySchedulesTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <form method="POST" action="{{ route('admin.system.holidays.correct') }}">
            @csrf
            <div class="modal-header"><h2 class="modal-title" id="correctHolidaySchedulesTitle">{{ __('Forward existing repayment schedules') }}</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <p class="muted">{{ __('Affected future installments move forward to preserve their order. Payment records and balances are preserved.') }}</p>
                <label>{{ __('From') }}<input type="date" name="from" required></label>
                <label>{{ __('To') }}<input type="date" name="to" required></label>
                <label class="check"><input type="checkbox" name="include_paid" value="1"> {{ __('Also correct paid and partially paid installments, including settled loans') }}</label>
            </div>
            <div class="modal-footer"><button class="btn btn-secondary" type="button" data-bs-dismiss="modal">{{ __('Cancel') }}</button><button class="btn btn-primary">{{ __('Forward schedules') }}</button></div>
        </form>
    </div></div>
</div>

@foreach($holidays as $holiday)
    <div class="modal fade" id="editHoliday{{ $holiday->id }}" tabindex="-1" aria-labelledby="editHolidayTitle{{ $holiday->id }}" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
            <form method="POST" action="{{ route('admin.system.holidays.update', $holiday) }}">
                @csrf @method('PUT')
                <div class="modal-header"><h2 class="modal-title" id="editHolidayTitle{{ $holiday->id }}">{{ __('Correct holiday') }}</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <p>{{ __('This corrects the old holiday adjustment, then reapplies the calendar to unpaid disbursed loans. Loans with repayment history and an old holiday interest charge are left for manual review because the original charge installment cannot be identified safely.') }}</p>
                    <label>{{ __('Date') }}<input type="date" name="date" value="{{ $holiday->date->toDateString() }}" required></label>
                    <label>{{ __('Name') }}<input name="name" maxlength="255" value="{{ $holiday->name }}" required></label>
                </div>
                <div class="modal-footer"><button class="btn btn-secondary" type="button" data-bs-dismiss="modal">{{ __('Cancel') }}</button><button class="btn btn-primary">{{ __('Update and apply to loans') }}</button></div>
            </form>
        </div></div>
    </div>
    <div class="modal fade" id="removeHoliday{{ $holiday->id }}" tabindex="-1" aria-labelledby="removeHolidayTitle{{ $holiday->id }}" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
            <form method="POST" action="{{ route('admin.system.holidays.destroy', $holiday) }}">
                @csrf @method('DELETE')
                <div class="modal-header"><h2 class="modal-title" id="removeHolidayTitle{{ $holiday->id }}">{{ __('Remove holiday') }}</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body"><p>{{ __('Remove :holiday on :date from the holiday calendar?', ['holiday' => $holiday->name, 'date' => $holiday->date->format('d M Y')]) }}</p></div>
                <div class="modal-footer"><button class="btn btn-secondary" type="button" data-bs-dismiss="modal">{{ __('Cancel') }}</button><button class="btn btn-danger">{{ __('Remove') }}</button></div>
            </form>
        </div></div>
    </div>
@endforeach

@if($selectedDate)
    <div class="modal fade" id="expectedRepaymentsResultModal" tabindex="-1" aria-labelledby="expectedRepaymentsResultTitle" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
            <div class="modal-header">
                <div><h2 class="modal-title" id="expectedRepaymentsResultTitle">{{ __('Expected repayments for :date', ['date' => \Illuminate\Support\Carbon::parse($selectedDate)->format('d M Y')]) }}</h2>
                @if($selectedHoliday)<p class="muted mb-0">{{ __('Holiday') }}: {{ $selectedHoliday->name }}</p>@endif</div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <h3>{{ __('Repayments moved because of this holiday') }}</h3>
                @if($adjustments->isNotEmpty())
                    <div class="table-wrap"><table>
                        <thead><tr><th>{{ __('Member') }}</th><th>{{ __('Loan') }}</th><th>{{ __('Installment') }}</th><th>{{ __('Expected amount') }}</th><th>{{ __('Original due date') }}</th><th>{{ __('Rescheduled date') }}</th><th>{{ __('Holiday interest added') }}</th></tr></thead>
                        <tbody>@foreach($adjustments as $adjustment)
                            <tr>
                                <td>{{ $adjustment->loan->member->first_name }} {{ $adjustment->loan->member->last_name }}</td>
                                <td><a href="{{ route('admin.loans.show', $adjustment->loan) }}">{{ $adjustment->loan->loan_number }}</a></td>
                                <td>{{ $adjustment->installment->installment_number }}</td>
                                <td class="money">TZS {{ number_format((float) $adjustment->expected_amount, 2) }}</td>
                                <td>{{ $adjustment->original_due_date->format('d M Y') }}</td>
                                <td>{{ $adjustment->rescheduled_due_date->format('d M Y') }}</td>
                                <td class="money">TZS {{ number_format((float) $adjustment->interest_added, 2) }}</td>
                            </tr>
                        @endforeach</tbody>
                        <tfoot><tr><th colspan="3">{{ __('Total expected repayments') }}</th><th class="money">TZS {{ number_format((float) $adjustments->sum('expected_amount'), 2) }}</th><th colspan="3"></th></tr></tfoot>
                    </table></div>
                @else
                    <p class="muted">{{ __('No installments have been moved for this holiday date.') }}</p>
                @endif

                <h3 style="margin-top:18px">{{ __('Currently scheduled on this date') }}</h3>
                @if($scheduledInstallments->isNotEmpty())
                    <div class="table-wrap"><table>
                        <thead><tr><th>{{ __('Member') }}</th><th>{{ __('Loan') }}</th><th>{{ __('Installment') }}</th><th>{{ __('Expected amount') }}</th><th>{{ __('Status') }}</th></tr></thead>
                        <tbody>@foreach($scheduledInstallments as $installment)
                            <tr>
                                <td>{{ $installment->loan->member->first_name }} {{ $installment->loan->member->last_name }}</td>
                                <td><a href="{{ route('admin.loans.show', $installment->loan) }}">{{ $installment->loan->loan_number }}</a></td>
                                <td>{{ $installment->installment_number }}</td>
                                <td class="money">TZS {{ number_format(max(0, (float) $installment->total_due - (float) $installment->total_paid - (float) $installment->interest_exemption), 2) }}</td>
                                <td>{{ __(ucwords(str_replace('_', ' ', $installment->status))) }}</td>
                            </tr>
                        @endforeach</tbody>
                        <tfoot><tr><th colspan="3">{{ __('Total currently scheduled') }}</th><th class="money">TZS {{ number_format((float) $scheduledInstallments->sum(fn ($item) => max(0, (float) $item->total_due - (float) $item->total_paid - (float) $item->interest_exemption)), 2) }}</th><th></th></tr></tfoot>
                    </table></div>
                @else
                    <p class="muted">{{ __('No unpaid repayments are currently scheduled for this date.') }}</p>
                @endif
            </div>
        </div></div>
    </div>
@endif
@endsection

@if($selectedDate)
    @push('scripts')
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const modal = document.getElementById('expectedRepaymentsResultModal');
                if (modal && window.bootstrap) bootstrap.Modal.getOrCreateInstance(modal).show();
            });
        </script>
    @endpush
@endif

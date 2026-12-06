<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Mail\TestMail;
use App\Models\Branch;
use App\Models\SystemSetting;
use App\Services\DataPurgeService;
use App\Services\PaymentService;
use App\Services\SecurityDeductionCorrectionService;
use App\Services\SystemInfoService;
use App\Services\VatCorrectionService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

class SystemController extends Controller
{
    public function __construct(
        private SystemInfoService $infoService,
        private DataPurgeService $purgeService,
        private VatCorrectionService $vatCorrectionService,
        private SecurityDeductionCorrectionService $securityDeductionCorrectionService
    ) {}

    public function overview()
    {
        $data = $this->infoService->overview();

        return view('admin.system.overview', $data);
    }

    public function audit(Request $request)
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:200'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'log_name' => ['nullable', 'string', 'max:50'],
            'subject_type' => ['nullable', 'string', 'max:150'],
        ]);

        $query = DB::table('activity_log')
            ->leftJoin('users', 'activity_log.causer_id', '=', 'users.id')
            ->select(
                'activity_log.id',
                'activity_log.log_name',
                'activity_log.description',
                'activity_log.subject_type',
                'activity_log.subject_id',
                'activity_log.properties',
                'activity_log.created_at',
                'users.name as user_name',
                'users.id as user_id'
            );

        if ($request->filled('from')) {
            $query->where('activity_log.created_at', '>=', $request->from);
        }

        if ($request->filled('to')) {
            $query->where('activity_log.created_at', '<=', $request->to.' 23:59:59');
        }

        if ($request->filled('user_id')) {
            $query->where('activity_log.causer_id', $request->user_id);
        }

        if ($request->filled('log_name')) {
            $query->where('activity_log.log_name', $request->log_name);
        }

        if ($request->filled('subject_type')) {
            $query->where('activity_log.subject_type', $request->subject_type);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('activity_log.description', 'LIKE', "%{$search}%")
                    ->orWhere('users.name', 'LIKE', "%{$search}%");
            });
        }

        $activities = $query->orderByDesc('activity_log.created_at')->paginate(25)->withQueryString();

        $users = DB::table('users')->select('id', 'name')->orderBy('name')->get();
        $logNames = DB::table('activity_log')->select('log_name')->distinct()->orderBy('log_name')->pluck('log_name');
        $subjectTypes = DB::table('activity_log')
            ->whereNotNull('subject_type')
            ->distinct()
            ->pluck('subject_type')
            ->mapWithKeys(fn ($type) => [class_basename($type) => $type])
            ->sortKeys();

        return view('admin.system.audit', compact('activities', 'users', 'logNames', 'subjectTypes'));
    }

    public function settings()
    {
        $settings = SystemSetting::allGrouped();
        $branches = Branch::orderBy('branch_name')->get();

        return view('admin.system.settings', compact('settings', 'branches'));
    }

    public function testMail(Request $request)
    {
        $data = $request->validate(['test_email' => ['required', 'email', 'max:254']]);

        try {
            Mail::to($data['test_email'])->send(new TestMail);
        } catch (\Exception $exception) {
            return back()->withInput($request->only('test_email'))
                ->withErrors(['test_email' => __('Unable to send the test email. Check the mail service configuration and try again.')]);
        }

        $message = in_array(config('mail.default'), ['log', 'array'], true)
            ? __('Test email generated using the :mailer mailer. This mailer does not deliver email to an inbox.', ['mailer' => config('mail.default')])
            : __('Test email submitted to the mail service for :email. Check the recipient inbox.', ['email' => $data['test_email']]);

        return back()->with('success', $message);
    }

    public function updateSettings(Request $request)
    {
        $request->validate([
            'settings' => 'required|array',
            'settings.*' => 'nullable|string|max:5000',
        ]);

        SystemSetting::setMany($request->settings);

        return redirect()->route('admin.system.settings')->with('success', 'System settings updated successfully.');
    }

    public function data()
    {
        $summary = $this->purgeService->summary();
        $tables = $this->purgeService->tables();
        $branches = Branch::orderBy('branch_name')->get();

        return view('admin.system.data', compact('summary', 'tables', 'branches'));
    }

    public function preview(Request $request)
    {
        $request->validate([
            'entity' => 'required|in:members,groups,applications,loans,loan_products',
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'branch_id' => 'nullable|integer|exists:branches,id',
        ]);

        $preview = $this->purgeService->preview(
            $request->entity,
            $request->input('from'),
            $request->input('to'),
            $request->integer('branch_id')
        );

        $validation = $this->purgeService->validate(
            $request->entity,
            $request->input('from'),
            $request->input('to'),
            $request->integer('branch_id')
        );

        return response()->json([
            'success' => true,
            'data' => array_merge($preview, $validation),
        ]);
    }

    public function previewTable(Request $request)
    {
        $request->validate(['table' => ['required', Rule::in(array_keys(DataPurgeService::FORCE_DELETABLE_TABLES))]]);

        return response()->json([
            'success' => true,
            'data' => $this->purgeService->previewTable($request->table),
        ]);
    }

    public function forceDeleteTable(Request $request)
    {
        $request->validate([
            'table' => ['required', Rule::in(array_keys(DataPurgeService::FORCE_DELETABLE_TABLES))],
            'confirmation_phrase' => 'required|same:expected_phrase',
            'expected_phrase' => 'required',
            'ids' => 'nullable|array',
            'ids.*' => 'integer|distinct',
        ]);

        try {
            $result = $this->purgeService->forceDeleteTable(
                $request->table,
                $request->confirmation_phrase,
                $request->input('ids', [])
            );

            activity()
                ->causedBy($request->user())
                ->withProperties(['table' => $request->table, 'ids' => $request->input('ids', []), 'count' => $result['deleted']])
                ->log("Force delete executed: {$request->table} ({$result['deleted']} records)");

            return redirect()->route('admin.system.data')->with('success', $result['message']);
        } catch (\DomainException $e) {
            return redirect()->route('admin.system.data')->with('error', $e->getMessage());
        }
    }

    public function purge(Request $request)
    {
        $request->validate([
            'entity' => 'required|in:members,groups,applications,loans,loan_products',
            'confirmation_phrase' => 'required|same:expected_phrase',
            'expected_phrase' => 'required',
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'branch_id' => 'nullable|integer|exists:branches,id',
        ]);

        try {
            $result = $this->purgeService->purge(
                $request->entity,
                $request->input('from'),
                $request->input('to'),
                $request->integer('branch_id'),
                $request->confirmation_phrase
            );

            activity()
                ->causedBy($request->user())
                ->withProperties([
                    'entity' => $request->entity,
                    'count' => $result['deleted'],
                    'cascade' => $result['cascade'] ?? [],
                ])
                ->log("Data purge executed: {$request->entity} ({$result['deleted']} records)");

            return redirect()->route('admin.system.data')->with('success', $result['message']);
        } catch (\DomainException $e) {
            return redirect()->route('admin.system.data')->with('error', $e->getMessage());
        }
    }

    public function vatCorrectPreview(Request $request)
    {
        $request->validate([
            'branch_id' => 'nullable|integer|exists:branches,id',
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->vatCorrectionService->estimate($request->integer('branch_id')),
        ]);
    }

    public function vatCorrect(Request $request)
    {
        $request->validate([
            'branch_id' => 'nullable|integer|exists:branches,id',
            'include_schedule' => 'nullable|boolean',
            'confirmation_phrase' => 'required|same:expected_phrase',
            'expected_phrase' => 'required',
        ]);

        try {
            $result = $this->vatCorrectionService->correct(
                $request->integer('branch_id'),
                $request->boolean('include_schedule')
            );

            activity()
                ->causedBy($request->user())
                ->withProperties([
                    'branch_id' => $request->integer('branch_id'),
                    'applications' => $result['applications'],
                    'loans' => $result['loans'],
                    'repayment' => $result['repayment'],
                    'schedule' => $result['schedule'],
                ])
                ->log('VAT computation corrected for existing loans and applications');

            return redirect()->route('admin.system.data')->with('success', $result['message']);
        } catch (\DomainException $e) {
            return redirect()->route('admin.system.data')->with('error', $e->getMessage());
        }
    }

    public function securityCreditCorrectPreview(Request $request)
    {
        $request->validate([
            'branch_id' => 'nullable|integer|exists:branches,id',
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->securityDeductionCorrectionService->estimate($request->integer('branch_id') ?: null),
        ]);
    }

    public function securityCreditCorrect(Request $request)
    {
        $request->validate([
            'branch_id' => 'nullable|integer|exists:branches,id',
            'confirmation_phrase' => 'required|same:expected_phrase',
            'expected_phrase' => 'required',
        ]);

        $result = $this->securityDeductionCorrectionService->correct($request->integer('branch_id') ?: null);

        activity()
            ->causedBy($request->user())
            ->withProperties([
                'branch_id' => $request->integer('branch_id') ?: null,
                'applications' => $result['applications'],
                'loans' => $result['loans'],
                'security_credit_applied' => $result['security_credit_applied'],
            ])
            ->log('Existing loan application security deductions corrected');

        return redirect()->route('admin.system.data')->with('success', $result['message']);
    }

    public function markRepaymentsCompletedPreview(Request $request, PaymentService $payments)
    {
        $request->validate([
            'branch_id' => 'nullable|integer|exists:branches,id',
            'cutoff_date' => 'required|date|before_or_equal:today',
        ]);

        return response()->json([
            'success' => true,
            'data' => $payments->estimateRepaymentsCompletedUpTo(
                Carbon::parse($request->cutoff_date),
                $request->integer('branch_id') ?: null
            ),
        ]);
    }

    public function markRepaymentsCompleted(Request $request, PaymentService $payments)
    {
        $request->validate([
            'branch_id' => 'nullable|integer|exists:branches,id',
            'cutoff_date' => 'required|date|before_or_equal:today',
            'confirmation_phrase' => 'required|same:expected_phrase',
            'expected_phrase' => 'required',
        ]);

        try {
            $result = $payments->markRepaymentsCompletedUpTo(
                $request->user(),
                Carbon::parse($request->cutoff_date),
                $request->integer('branch_id') ?: null
            );

            return redirect()->route('admin.system.data')->with('success', $result['message']);
        } catch (\DomainException $e) {
            return redirect()->route('admin.system.data')->with('error', $e->getMessage());
        }
    }
}

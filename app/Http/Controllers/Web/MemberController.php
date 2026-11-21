<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreMemberRequest;
use App\Models\AssetType;
use App\Models\Branch;
use App\Models\Member;
use App\Models\MemberGroup;
use App\Services\ExportService;
use App\Services\GroupMembershipService;
use App\Services\MemberDeletionService;
use App\Services\NumberGeneratorService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Throwable;

class MemberController extends Controller
{
    private const LOAN_TABS = [
        'with' => 'With loan',
        'without' => 'Without loan',
    ];

    public function index(Request $request)
    {
        $members = $this->filteredQuery($request)->latest()->paginate($this->perPage($request))->withQueryString();

        return view('admin.members.index', [
            'members' => $members,
            'groups' => MemberGroup::where('status', true)->when($this->branchId($request), fn ($q, $id) => $q->where('branch_id', $id))->orderBy('group_name')->get(),
            'stats' => $this->listingStats($request),
            'loanTabs' => $this->loanTabs($request),
            'activeLoanTab' => $this->activeLoanTab($request) ?? '',
        ]);
    }

    private function listingStats(Request $request): array
    {
        $query = $this->baseQuery($request);
        $total = (clone $query)->toBase()->count();
        $active = (clone $query)->where('status', 'active')->toBase()->count();

        return [
            'total' => $total,
            'active' => $active,
            'activeShare' => $total > 0 ? round($active / $total * 100, 1) : 0.0,
            'newToday' => (clone $query)->where('created_at', '>=', now()->startOfDay())->toBase()->count(),
            'groups' => (clone $query)->whereNotNull('group_id')->distinct()->toBase()->count('group_id'),
        ];
    }

    private function perPage(Request $request): int
    {
        $perPage = $request->integer('per_page', 10);

        return in_array($perPage, [10, 20, 25, 50, 100], true) ? $perPage : 10;
    }

    private function filteredQuery(Request $request)
    {
        return $this->baseQuery($request)
            ->when($request->status, fn ($q, $v) => $q->where('status', $v))
            ->when($this->activeLoanTab($request), fn ($q, $v) => $this->applyLoanTab($q, $v));
    }

    private function loanTabs(Request $request): array
    {
        $query = $this->baseQuery($request)->when($request->status, fn ($q, $v) => $q->where('status', $v));

        $tabs = [['key' => '', 'label' => 'All members', 'count' => (int) (clone $query)->toBase()->count()]];

        foreach (self::LOAN_TABS as $key => $label) {
            $tabs[] = ['key' => $key, 'label' => $label, 'count' => (int) $this->applyLoanTab(clone $query, $key)->toBase()->count()];
        }

        return $tabs;
    }

    private function activeLoanTab(Request $request): ?string
    {
        $tab = (string) $request->query('loan', '');

        return array_key_exists($tab, self::LOAN_TABS) ? $tab : null;
    }

    private function applyLoanTab($query, string $tab)
    {
        return $tab === 'with' ? $query->whereHas('loans') : $query->whereDoesntHave('loans');
    }

    private function baseQuery(Request $request)
    {
        return Member::with(['branch', 'group'])->when($this->branchId($request), fn ($q, $id) => $q->where('branch_id', $id))->when($request->group_id, fn ($q, $id) => $q->where('group_id', $id))->when($request->search, fn ($q, $v) => $q->where(fn ($q) => $q->where('membership_number', 'like', "%{$v}%")->orWhere('first_name', 'like', "%{$v}%")->orWhere('last_name', 'like', "%{$v}%")->orWhere('phone', 'like', "%{$v}%")));
    }

    public function exportList(Request $request, ExportService $exporter, string $format)
    {
        $rows = $this->filteredQuery($request)->latest()->get()->map(fn (Member $member) => [
            'membership_number' => $member->membership_number,
            'name' => collect([$member->first_name, $member->middle_name, $member->last_name])->filter()->implode(' '),
            'phone' => $member->phone,
            'group' => $member->group?->group_name,
            'branch' => $member->branch?->branch_name,
            'joined' => $member->admission_date?->format('d M Y'),
            'created_at' => $member->created_at?->format('d M Y H:i'),
            'status' => ucfirst($member->status),
        ])->values()->all();

        return $exporter->export(
            'Krismo Members List',
            ['Membership No', 'Name', 'Phone', 'Group', 'Branch', 'Joined', 'Created at', 'Status'],
            $rows,
            'KRISMO-members-'.now()->format('Ymd-His'),
            $format
        );
    }

    public function create(Request $request)
    {
        $branchId = $this->branchId($request);

        return view('admin.members.create', $this->formData($request, new Member, $request->integer('group_id')));
    }

    public function store(StoreMemberRequest $request, NumberGeneratorService $numbers, GroupMembershipService $memberships)
    {
        $data = $request->validated();
        $photo = Arr::pull($data, 'photo');
        $photoPath = null;

        try {
            $member = DB::transaction(function () use ($request, $numbers, $memberships, $data, $photo, &$photoPath) {
                if ($photo) {
                    $photoPath = $photo->store('members/photos', 'public');
                    $data['photo_path'] = $photoPath;
                }
                $kyc = array_filter((array) Arr::pull($data, 'kyc', []), fn ($value) => $value !== null && $value !== '');
                $nominees = (array) Arr::pull($data, 'nominees', []);
                $familyMembers = (array) Arr::pull($data, 'family_members', []);
                $assets = (array) Arr::pull($data, 'assets', []);
                $data['status'] = $data['status'] ?? 'active';
                $data['nationality'] = $data['nationality'] ?? 'Tanzanian';
                $data['has_vati_family_member'] ??= false;
                $data['family_member_is_group_member'] ??= false;
                $group = filled($data['group_id'] ?? null) ? MemberGroup::findOrFail($data['group_id']) : null;
                $data['group_id'] = $group?->id;
                $data['branch_id'] = $group?->branch_id ?? ($data['branch_id'] ?? null);
                $member = Member::create([...$data, 'membership_number' => $numbers->member(), 'created_by' => $request->user()->id]);
                if ($kyc) {
                    $member->kyc()->create($kyc);
                }
                if ($group) {
                    $memberships->assign($member, $group, $member->admission_date ?? today());
                }
                foreach ($nominees as $nominee) {
                    $member->nominees()->create([...$nominee, 'attested_at' => now()]);
                }
                foreach ($familyMembers as $familyMember) {
                    $member->familyMembers()->create($familyMember);
                }
                $this->createAssets($member, $assets);
                activity()->causedBy($request->user())->performedOn($member)->log('Member registered');

                return $member;
            });
        } catch (Throwable $exception) {
            if ($photoPath) {
                Storage::disk('public')->delete($photoPath);
            }

            throw $exception;
        }

        return redirect()->route('admin.members.show', $member)->with('success', 'Member registered successfully.');
    }

    public function show(Member $member)
    {
        $member->load([
            'branch.manager',
            'group',
            'createdBy',
            'kyc',
            'activeGroupMembership',
            'securityAccount.transactions',
            'passbookReplacements',
            'documents',
            'nominees',
            'familyMembers',
            'assets.assetType',
        ]);

        $applications = $member->loanApplications()
            ->with(['product', 'loan', 'guarantors', 'groupWitnesses.member'])
            ->latest()
            ->get();

        $loans = $member->loans()
            ->with([
                'product',
                'application.guarantors',
                'cycles',
                'installments',
                'installmentRecords.collector',
                'payments',
                'securityTransactions.collectedBy',
                'securityTransactions.approvedBy',
                'settlement',
                'clearance',
            ])
            ->withOverdueStatus()
            ->latest()
            ->get();

        return view('admin.members.show', compact('member', 'applications', 'loans'));
    }

    public function export(Member $member)
    {
        $member->load([
            'branch.area.region',
            'branch.manager',
            'group.loanOfficer',
            'createdBy',
            'kyc',
            'nominees',
            'familyMembers',
            'assets.assetType',
            'securityAccount.transactions',
            'passbookReplacements',
            'loans' => fn ($query) => $query->withOverdueStatus()->latest(),
            'loans.product',
            'loans.application.guarantors',
            'loans.cycles',
            'loans.installments',
            'loans.installmentRecords.collector',
            'loans.securityTransactions.collectedBy',
            'loans.securityTransactions.approvedBy',
            'loans.payments.allocations',
            'loans.settlement',
            'loans.clearance',
        ]);

        return Pdf::loadView('pdf.member-passbook', compact('member'))
            ->setPaper('a4')
            ->download('KRISMO-member-'.$member->membership_number.'.pdf');
    }

    public function edit(Request $request, Member $member)
    {
        $member->load('kyc', 'nominees', 'familyMembers', 'assets.assetType');

        return view('admin.members.create', $this->formData($request, $member, $member->group_id));
    }

    public function update(Request $request, Member $member, GroupMembershipService $memberships)
    {
        if ($request->has('asset_matrix') && ! $request->has('assets')) {
            $request->merge([
                'assets' => StoreMemberRequest::normalizeAssetMatrix((array) $request->input('asset_matrix', [])),
            ]);
        }

        if ($request->has('nominees')) {
            $request->merge([
                'nominees' => array_values(array_filter(
                    (array) $request->input('nominees', []),
                    fn ($row) => is_array($row) && (filled($row['name'] ?? null)
                        || filled($row['relationship'] ?? null)
                        || (float) ($row['percentage'] ?? 0) > 0)
                )),
            ]);
        }

        foreach (['family_members', 'assets'] as $collection) {
            if ($request->has($collection)) {
                $request->merge([
                    $collection => array_values(array_filter(
                        (array) $request->input($collection, []),
                        fn ($row) => collect($row)->contains(fn ($value) => filled($value))
                    )),
                ]);
            }
        }

        $data = $request->validate([
            'branch_id' => ['nullable', 'exists:branches,id'],
            'group_id' => ['nullable', 'exists:member_groups,id'],
            'first_name' => ['nullable', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:min_width=200,min_height=200'],
            'guardian_name' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:20'],
            'national_id' => ['nullable', 'string', 'max:50'],
            'voter_id' => ['nullable', 'string', 'max:50'],
            'alternate_phone' => ['nullable', 'string', 'max:20'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'gender' => ['nullable', 'string', 'max:30'],
            'religion' => ['nullable', 'string', 'max:100'],
            'marital_status' => ['nullable', 'string', 'max:30'],
            'occupation' => ['nullable', 'string', 'max:100'],
            'nationality' => ['nullable', 'string', 'max:50'],
            'physical_address' => ['nullable', 'string'],
            'permanent_house_number' => ['nullable', 'string', 'max:100'],
            'permanent_area' => ['nullable', 'string', 'max:100'],
            'permanent_street' => ['nullable', 'string', 'max:100'],
            'permanent_postal_address' => ['nullable', 'string', 'max:100'],
            'permanent_police_station' => ['nullable', 'string', 'max:150'],
            'permanent_district' => ['nullable', 'string', 'max:100'],
            'permanent_region' => ['nullable', 'string', 'max:100'],
            'region' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
            'ward' => ['nullable', 'string', 'max:100'],
            'street' => ['nullable', 'string', 'max:100'],
            'business_work_area' => ['nullable', 'string', 'max:200'],
            'has_vati_family_member' => ['nullable', 'boolean'],
            'vati_family_member_name' => ['nullable', 'string', 'max:150'],
            'family_member_is_group_member' => ['nullable', 'boolean'],
            'group_family_member_name' => ['nullable', 'string', 'max:150'],
            'admission_date' => ['nullable', 'date'],
            'passbook_issue_date' => ['nullable', 'date', 'after_or_equal:admission_date'],
            'status' => ['sometimes', 'nullable', Rule::in(['active', 'inactive', 'suspended', 'closed'])],
            'kyc' => ['nullable', 'array'],
            'kyc.household_monthly_income' => ['nullable', 'numeric', 'min:0'],
            'kyc.household_monthly_expenses' => ['nullable', 'numeric', 'min:0'],
            'kyc.business_name' => ['nullable', 'string', 'max:200'],
            'kyc.business_type' => ['nullable', 'string', 'max:100'],
            'kyc.business_address' => ['nullable', 'string'],
            'kyc.mpesa_phone' => ['nullable', 'string', 'max:20'],
            'kyc.bank_account_number' => ['nullable', 'string', 'max:50'],
            'kyc.bank_account_name' => ['nullable', 'string', 'max:100'],
            'kyc.bank_name' => ['nullable', 'string', 'max:100'],
            'kyc.house_number' => ['nullable', 'string', 'max:100'],
            'kyc.police_station' => ['nullable', 'string', 'max:150'],
            'kyc.current_house_number' => ['nullable', 'string', 'max:100'],
            'kyc.current_area' => ['nullable', 'string', 'max:100'],
            'kyc.current_street' => ['nullable', 'string', 'max:100'],
            'kyc.current_postal_address' => ['nullable', 'string', 'max:100'],
            'kyc.current_police_station' => ['nullable', 'string', 'max:150'],
            'kyc.current_district' => ['nullable', 'string', 'max:100'],
            'kyc.current_region' => ['nullable', 'string', 'max:100'],
            'nominees' => ['nullable', 'array'],
            'nominees.*.name' => ['required', 'string', 'max:150'],
            'nominees.*.relationship' => ['required', 'string', 'max:100'],
            'nominees.*.percentage' => ['required', 'numeric', 'gt:0', 'max:100'],
            'family_members' => ['nullable', 'array'],
            'family_members.*.name' => ['required', 'string', 'max:150'],
            'family_members.*.gender' => ['nullable', 'string', 'max:30'],
            'family_members.*.age' => ['nullable', 'integer', 'min:0', 'max:150'],
            'family_members.*.relationship' => ['nullable', 'string', 'max:100'],
            'family_members.*.education' => ['nullable', 'string', 'max:100'],
            'family_members.*.marital_status' => ['nullable', 'string', 'max:50'],
            'family_members.*.occupation' => ['nullable', 'string', 'max:150'],
            'family_members.*.secondary_occupation' => ['nullable', 'string', 'max:150'],
            'assets' => ['nullable', 'array'],
            'assets.*.name' => ['required', 'string', 'max:150'],
            'assets.*.category' => ['nullable', 'string', 'max:100'],
            'assets.*.quantity' => ['required', 'integer', 'min:1'],
            'assets.*.estimated_value' => ['nullable', 'numeric', 'min:0'],
            'assets.*.description' => ['nullable', 'string', 'max:1000'],
        ]);

        if (array_key_exists('nominees', $data) && count($data['nominees']) > 0
            && abs((float) collect($data['nominees'])->sum('percentage') - 100) > 0.009) {
            return back()->withInput()->withErrors(['nominees' => 'Nominee allocations must total exactly 100%.']);
        }

        $data['status'] = $data['status'] ?? $member->status ?? 'active';

        $groupProvided = array_key_exists('group_id', $data);
        $branchProvided = array_key_exists('branch_id', $data);
        $groupId = $groupProvided ? $data['group_id'] : $member->group_id;
        $branchId = $branchProvided ? $data['branch_id'] : $member->branch_id;
        $group = filled($groupId) ? MemberGroup::findOrFail($groupId) : null;
        if ($group && (! $group->status || (filled($branchId) && (int) $group->branch_id !== (int) $branchId))) {
            return back()->withInput()->with('error', 'The selected group must be active and belong to the selected branch.');
        }
        $data['group_id'] = $group?->id ?? ($groupProvided ? null : $member->group_id);
        $data['branch_id'] = $group?->branch_id ?? ($branchProvided ? $branchId : $member->branch_id);

        $photo = Arr::pull($data, 'photo');
        $oldPhotoPath = $member->photo_path;
        $newPhotoPath = $photo?->store('members/photos', 'public');
        if ($newPhotoPath) {
            $data['photo_path'] = $newPhotoPath;
        }

        try {
            DB::transaction(function () use ($member, $data, $memberships, $group) {
                $kyc = array_filter((array) Arr::pull($data, 'kyc', []), fn ($value) => $value !== null && $value !== '');
                $nominees = Arr::pull($data, 'nominees');
                $familyMembers = Arr::pull($data, 'family_members');
                $assets = Arr::pull($data, 'assets');
                $data['nationality'] = $data['nationality'] ?? 'Tanzanian';
                $data['has_vati_family_member'] = $data['has_vati_family_member'] ?? false;
                $data['family_member_is_group_member'] = $data['family_member_is_group_member'] ?? false;
                $groupChanged = (int) $member->group_id !== (int) ($data['group_id'] ?? 0);
                $member->update($data);

                if ($kyc) {
                    $member->kyc()->updateOrCreate(['member_id' => $member->id], $kyc);
                }

                if ($groupChanged) {
                    if ($group) {
                        $memberships->assign($member, $group, $member->admission_date ?? today());
                    } else {
                        $memberships->deactivate($member);
                    }
                }

                if ($nominees !== null) {
                    $member->nominees()->delete();
                    foreach ($nominees as $nominee) {
                        $member->nominees()->create([...$nominee, 'attested_at' => now()]);
                    }
                }

                if ($familyMembers !== null) {
                    $member->familyMembers()->delete();
                    foreach ($familyMembers as $familyMember) {
                        $member->familyMembers()->create($familyMember);
                    }
                }

                if ($assets !== null) {
                    $member->assets()->delete();
                    $this->createAssets($member, $assets);
                }
            });
        } catch (Throwable $exception) {
            if ($newPhotoPath) {
                Storage::disk('public')->delete($newPhotoPath);
            }

            throw $exception;
        }

        if ($newPhotoPath && $oldPhotoPath && $oldPhotoPath !== $newPhotoPath) {
            Storage::disk('public')->delete($oldPhotoPath);
        }

        return redirect()->route('admin.members.show', $member)->with('success', 'Member updated successfully.');
    }

    public function destroy(Request $request, Member $member)
    {
        $force = $request->boolean('_force');

        if (! $force && ($member->loans()->exists() || $member->loanApplications()->whereNotIn('status', ['draft', 'reverted', 'cancelled', 'rejected'])->exists())) {
            return back()->with('error', 'This member has loan history and cannot be deleted.');
        }

        if ($force) {
            app(MemberDeletionService::class)->forceDelete($member);
        } else {
            $member->delete();
        }

        activity()->causedBy($request->user())->performedOn($member)->withProperties(['forced' => $force])->log($force ? 'Member permanently deleted with all linked data' : 'Member deleted');

        return redirect()->route('admin.members.index')->with('success', $force ? 'Member permanently deleted with all linked data.' : 'Member deleted.');
    }

    public function updateKyc(Request $request, Member $member)
    {
        $data = $request->validate([
            'mpesa_phone' => ['nullable', 'max:20'],
            'bank_account_number' => ['nullable', 'max:100'],
            'bank_account_name' => ['nullable', 'max:150'],
            'bank_name' => ['nullable', 'max:150'],
            'house_number' => ['nullable', 'max:100'],
            'police_station' => ['nullable', 'max:150'],
            'current_house_number' => ['nullable', 'max:100'],
            'current_area' => ['nullable', 'max:100'],
            'current_street' => ['nullable', 'max:100'],
            'current_postal_address' => ['nullable', 'max:100'],
            'current_police_station' => ['nullable', 'max:150'],
            'current_district' => ['nullable', 'max:100'],
            'current_region' => ['nullable', 'max:100'],
            'business_name' => ['nullable', 'max:150'],
            'business_type' => ['nullable', 'max:150'],
            'business_address' => ['nullable', 'string'],
            'household_monthly_income' => ['nullable', 'numeric', 'min:0'],
            'household_monthly_expenses' => ['nullable', 'numeric', 'min:0'],
            'number_of_dependants' => ['nullable', 'integer', 'min:0'],
            'head_of_household' => ['nullable', 'max:150'],
            'house_ownership_status' => ['nullable', 'max:100'],
        ]);
        $member->kyc()->updateOrCreate(['member_id' => $member->id], $data);

        return back()->with('success', 'Member KYC updated.');
    }

    private function branchId(Request $request): ?int
    {
        $user = $request->user();

        return $user->hasAnyRole(['super_admin', 'head_office_admin']) ? ($request->integer('branch_id') ?: null) : $user->branch_id;
    }

    private function formData(Request $request, Member $member, ?int $selectedGroup = null): array
    {
        $branchId = $this->branchId($request);

        return [
            'member' => $member,
            'branches' => Branch::where('status', true)->when($branchId, fn ($q, $id) => $q->whereKey($id))->get(),
            'groups' => MemberGroup::with('branch')->where('status', true)->when($branchId, fn ($q, $id) => $q->where('branch_id', $id))->orderBy('group_name')->get(),
            'selectedGroup' => $selectedGroup,
        ];
    }

    private function createAssets(Member $member, array $assets): void
    {
        foreach ($assets as $asset) {
            $name = Arr::pull($asset, 'name');
            $category = Arr::pull($asset, 'category');
            $assetType = AssetType::firstOrCreate(
                ['name' => $name],
                ['category' => $category, 'status' => true]
            );
            $member->assets()->create([...$asset, 'asset_type_id' => $assetType->id]);
        }
    }
}

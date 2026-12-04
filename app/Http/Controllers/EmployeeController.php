<?php

namespace App\Http\Controllers;

use App\Actions\Employees\ChangeEmployeeStatus;
use App\Actions\Employees\CreateEmployee;
use App\Actions\Employees\DeleteEmployee;
use App\Actions\Employees\UpdateEmployee;
use App\Actions\GenerateUserPassword;
use App\Exceptions\AccountRuleViolation;
use App\Http\Requests\EmployeeRequest;
use App\Http\Requests\EmployeeStatusRequest;
use App\Http\Resources\EmployeeListResource;
use App\Http\Resources\EmployeeProfileResource;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\User;
use App\Support\EmployeeAccess;
use App\Support\EmployeeFiles;
use App\Support\EmployeeListQuery;
use App\Support\EmployeeRoles;
use App\Support\ListQuery;
use App\Support\ManagerLoop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Employees. Which rows and which fields a person gets is decided by App\Support\EmployeeAccess,
 * never here and never in the page.
 */
class EmployeeController extends Controller
{
    public const VIEWS = ['list', 'grid'];

    /** The Phase 1 wording, shown when the account exists but its set-password email could not be queued. */
    public const LINK_FAILED = 'Account created, but the link could not be sent. Use the reset icon.';

    private const ROLE_LABELS = ['admin' => 'Admin', 'hr' => 'HR', 'manager' => 'Manager', 'employee' => 'Employee'];

    public function index(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->canAny(['employees.view-all', 'employees.view-team']), 403);

        $access = new EmployeeAccess($user);
        // The same filters and query the Excel export uses (EmployeeListQuery).
        $list = EmployeeListQuery::fromRequest($request, $user);
        $perPage = ListQuery::perPage($request);

        $paginator = $list->rows()
            // Explicit columns: only what the list shows leaves the database.
            ->select(['id', 'employee_code', 'first_name', 'last_name', 'email', 'department_id', 'designation_id', 'status', 'joining_date', 'photo_path', 'updated_at'])
            ->with([
                'department:id,name,parent_id',
                'department.parent:id,name',
                'designation:id,name',
                'user:id,employee_id,is_active',
            ])
            ->paginate($perPage, ['*'], 'page', ListQuery::page($request, 'page'));

        if ($redirect = ListQuery::clampRedirect($request, ['page' => $paginator])) {
            return $redirect;
        }

        return Inertia::render('employees/index', [
            'employees' => [
                'data' => $paginator->getCollection()
                    ->map(fn (Employee $e) => (new EmployeeListResource($e))->resolve($request))
                    ->values()
                    ->all(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'counts' => $this->counts($list->base()),
            'filters' => [
                ...$list->filters(),
                'view' => $this->view($request),
                'per_page' => $perPage,
            ],
            'departments' => Department::options(),
            'designations' => Designation::query()
                ->when($list->departmentId !== null, fn (Builder $q) => $q->whereIn('department_id', Department::withChildrenIds($list->departmentId)))
                ->orderBy('name')
                ->orderBy('id')
                ->get(['id', 'name'])
                ->all(),
            // The bulk edit dialog's choices (EmployeeBulkController); only for people who may edit employees.
            'bulkOptions' => $access->canManage() ? $this->bulkOptions($user) : null,
            'can' => [
                'manage' => $access->canManage(),
                // Per record the answer also depends on history (see EmployeeAccess::canDelete); the server decides then.
                'delete' => $user->can('employees.delete'),
                'import' => $access->canManage(),
                // The export carries every column (CNIC, bank ...), so it needs the see-everyone permission.
                'export' => $user->can('employees.view-all'),
            ],
        ]);
    }

    /**
     * The profile page. Any signed-in user may ask for it: EmployeeAccess decides (403), and the field groups, the tabs
     * and the manager and reports lists all come from EmployeeProfileResource, which asks EmployeeAccess again. A person
     * who may see only their own record is sent to My Profile instead of being shown this page.
     */
    public function show(Request $request, Employee $employee): Response|RedirectResponse
    {
        $user = $request->user();
        $access = new EmployeeAccess($user);
        $own = $this->isOwnRecord($user, $employee);

        if ($own && ! $user->canAny(['employees.view-all', 'employees.view-team'])) {
            return redirect()->route('my.profile');
        }

        abort_unless($access->canView($employee), 403);

        $profile = new EmployeeProfileResource($employee, $access, $user);

        // Edit and the status change follow the edit page's rule (employees.manage, and only an Admin touches an Admin or
        // HR login). Delete adds the delete rules and is never offered on your own record (the route refuses it).
        $login = $employee->user()->first();
        $mayTouch = EmployeeRoles::mayTouchAccount($user, $login);
        $mayEdit = $access->canManage() && $mayTouch;

        return Inertia::render('employees/show', [
            'employee' => $profile->resolve($request),
            'tabs' => $profile->tabs(),
            // The statuses the "Change status" dialog offers (the same list the edit page gets).
            'statusOptions' => config('hrm.employees.statuses'),
            // For the Documents tab's "Add document" dialog (shown when can.edit).
            'documentTypes' => config('hrm.employees.document_types'),
            'can' => [
                'edit' => $mayEdit,
                'changeStatus' => $mayEdit,
                'delete' => ! $own && $mayTouch && $access->canDelete($employee),
            ],
            // "Generate password": this person's login id when it is active and the viewer may set its password, else null.
            'passwordFor' => $login !== null && $login->is_active && GenerateUserPassword::mayGenerate($user, $login)
                ? $login->id
                : null,
        ]);
    }

    private function isOwnRecord(User $user, Employee $employee): bool
    {
        return $user->employee_id !== null && (int) $user->employee_id === (int) $employee->getKey();
    }

    public function create(Request $request): Response
    {
        return $this->form($request, null);
    }

    public function store(EmployeeRequest $request, CreateEmployee $create): RedirectResponse
    {
        try {
            $employee = $create->handle($request->validated(), $request->user(), sendLink: true);
        } catch (UniqueConstraintViolationException $e) {
            return back()->withErrors($this->duplicateError($e));
        } catch (AccountRuleViolation $e) {
            return back()->with('error', $e->getMessage());
        }

        $flash = match (true) {
            $employee->email === null => ['success', 'Employee added. No login was made: add the company email later.'],
            $create->linkedExistingUser() => ['success', "Employee added and linked to the existing account {$employee->email}. No email was sent."],
            $create->linkSent() => ['success', "Employee added. A link to set a password has been emailed to {$employee->email}."],
            default => ['error', self::LINK_FAILED],
        };

        return redirect()->route('employees.show', $employee)->with(...$flash);
    }

    public function edit(Request $request, Employee $employee): Response
    {
        abort_unless((new EmployeeAccess($request->user()))->canView($employee), 403);

        return $this->form($request, $employee);
    }

    public function update(EmployeeRequest $request, Employee $employee, UpdateEmployee $update): RedirectResponse
    {
        try {
            $update->handle($employee, $request->validated(), $request->user());
        } catch (UniqueConstraintViolationException $e) {
            return back()->withErrors($this->duplicateError($e));
        } catch (AccountRuleViolation $e) {
            return back()->with('error', $e->getMessage());
        }

        $email = $request->validated('email');

        $flash = match (true) {
            $update->linkedExistingUser() => ['success', 'Employee updated and linked to the existing account. No email was sent.'],
            $update->createdAccount() && ! $update->linkSent() => ['error', self::LINK_FAILED],
            $update->createdAccount() => ['success', "Employee updated. A link to set a password has been emailed to {$email}."],
            $update->releasedLogin() => ['success', 'Employee updated. The login was disabled because the company email was removed.'],
            default => ['success', 'Employee updated.'],
        };

        $redirect = redirect()->route('employees.show', $employee)->with(...$flash);

        // A joining-date change that left a recalculated leave balance overdrawn (saved anyway; HR is told).
        return $update->warnings() === [] ? $redirect : $redirect->with('info', implode(' ', $update->warnings()));
    }

    public function status(EmployeeStatusRequest $request, Employee $employee, ChangeEmployeeStatus $change): RedirectResponse
    {
        try {
            $change->handle($employee, $request->validated('status'), $request->validated('last_working_day'), $request->user());
        } catch (AccountRuleViolation $e) {
            return back()->with('error', $e->getMessage());
        }

        // Asking for the status the person already has is not a change: say so instead of announcing one.
        if (! $change->changed()) {
            return back()->with('info', 'No change.');
        }

        $redirect = back()->with('success', 'Status changed to '.ucfirst($request->validated('status')).'.');

        // Hand-corrected attendance days whose leave the trim removed (they still show leave): HR is told.
        return $change->notices() === [] ? $redirect : $redirect->with('info', implode(' ', $change->notices()));
    }

    public function destroy(Request $request, Employee $employee, DeleteEmployee $delete): RedirectResponse
    {
        $user = $request->user();

        if ($user->employee_id !== null && (int) $user->employee_id === (int) $employee->getKey()) {
            return back()->with('error', 'You cannot delete your own employee record.');
        }

        $blockers = (new EmployeeAccess($user))->deleteBlockers($employee);

        if ($blockers !== []) {
            $advice = 'Set the status to Inactive, Resigned or Terminated instead.';

            return back()->with('error', str_contains($blockers[0], $advice) ? $blockers[0] : "{$blockers[0]} {$advice}");
        }

        try {
            $delete->handle($employee, $user);
        } catch (AccountRuleViolation $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('employees.index')->with('success', 'Employee deleted.');
    }

    /**
     * Search for the "Reports to" and "Also reports to" pickers: at most 20 people who are active or on probation, never
     * the employee being edited or anyone below them through either manager (that would be a loop). Only id, name, code and designation leave the server.
     */
    public function managerOptions(Request $request): JsonResponse
    {
        $exclude = $request->query('exclude');
        $excluded = is_scalar($exclude) && ctype_digit((string) $exclude) && strlen((string) $exclude) <= 9
            ? [(int) $exclude, ...ManagerLoop::descendantIds((int) $exclude)]
            : [];

        $people = Employee::query()
            ->whereIn('status', ['active', 'probation'])
            ->when($excluded !== [], fn (Builder $q) => $q->whereNotIn('id', $excluded))
            ->search(ListQuery::stringParam($request, 'search'))
            ->with('designation:id,name')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->orderBy('id')
            ->limit(20)
            ->get(['id', 'employee_code', 'first_name', 'last_name', 'designation_id']);

        return response()->json(['data' => $people->map(fn (Employee $e) => $this->managerOption($e))->values()->all()]);
    }

    /** @return array{id: int, name: string, code: string, designation: string} */
    private function managerOption(Employee $employee): array
    {
        return [
            'id' => $employee->id,
            'name' => $employee->full_name,
            'code' => $employee->employee_code,
            'designation' => $employee->designation->name,
        ];
    }

    /**
     * The choices of the list's bulk edit dialog: every designation (with its department, for the picker), the shifts
     * (the default first, as on the form) and the employment types.
     *
     * @return array<string, mixed>
     */
    private function bulkOptions(User $user): array
    {
        return [
            'designations' => Designation::query()->orderBy('name')->orderBy('id')->get(['id', 'name', 'department_id'])->all(),
            'shifts' => $this->shiftOptions(),
            'employmentTypes' => config('hrm.employees.employment_types'),
            'createDesignation' => $user->can('org.manage'),
        ];
    }

    /** @return list<array{id: int, name: string, start_time: string, end_time: string, is_default: bool}> */
    private function shiftOptions(): array
    {
        // The default first ("no shift of their own" means the default), then by name.
        return array_values(Shift::query()->orderByDesc('is_default')->orderBy('name')->orderBy('id')
            ->get(['id', 'name', 'start_time', 'end_time', 'is_default'])
            ->map(fn (Shift $s) => ['id' => $s->id, 'name' => $s->name, 'start_time' => $s->start_time, 'end_time' => $s->end_time, 'is_default' => $s->is_default])
            ->all());
    }

    /** The add / edit page. Admin and HR, the only roles that reach it, see every field group, so nothing is filtered here. */
    private function form(Request $request, ?Employee $employee): Response
    {
        $user = $request->user();
        $account = $employee?->user;
        $currentRole = EmployeeRoles::currentRole($account);
        $assignable = EmployeeRoles::assignable($user);

        // The role is read-only when the actor may not change it: HR looking at an Admin or HR, or your own account.
        $roleLocked = $employee !== null && (
            EmployeeRoles::isLockedFor($user, $currentRole)
            || ($user->employee_id !== null && (int) $user->employee_id === (int) $employee->getKey())
        );

        $roleChoices = $assignable;
        if ($currentRole !== null && ! in_array($currentRole, $roleChoices, true)) {
            $roleChoices[] = $currentRole;
        }

        $employee?->loadMissing('contact', 'bankAccount', 'manager.designation', 'secondManager.designation');

        return Inertia::render('employees/form', [
            'employee' => $employee === null ? null : $this->formEmployee($employee, $account, $currentRole),
            'manager' => $employee?->manager === null ? null : $this->managerOption($employee->manager),
            'secondManager' => $employee?->secondManager === null ? null : $this->managerOption($employee->secondManager),
            'departments' => Department::options(),
            'designations' => Designation::query()->orderBy('name')->orderBy('id')->get(['id', 'name', 'department_id'])->all(),
            'shifts' => $this->shiftOptions(),
            'genders' => config('hrm.employees.genders'),
            'maritalStatuses' => config('hrm.employees.marital_statuses'),
            'salesCurrencies' => config('hrm.employees.sales_currencies'),
            'employmentTypes' => config('hrm.employees.employment_types'),
            // On create only Active or Probation; on edit the "Change status" dialog offers all five.
            'statusOptions' => $employee === null ? ['active', 'probation'] : config('hrm.employees.statuses'),
            'roleOptions' => array_map(
                fn (string $role) => ['value' => $role, 'label' => self::ROLE_LABELS[$role]],
                array_values(array_intersect(EmployeeRoles::ORDER, $roleChoices)),
            ),
            'roleLocked' => $roleLocked,
            // Admin and HR, the only roles here, see every group of the record, documents included.
            'documents' => $employee === null ? [] : EmployeeFiles::documentItems($employee),
            'documentTypes' => config('hrm.employees.document_types'),
            // edit: false when the record belongs to an Admin or HR login and the viewer is not an Admin (the server refuses the save too).
            // createDesignation: the designation picker offers "Create ... in <department>" (the same right as Organization).
            'can' => [
                'editCode' => $user->hasRole('admin'),
                'edit' => EmployeeRoles::mayTouchAccount($user, $account),
                'createDesignation' => $user->can('org.manage'),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formEmployee(Employee $employee, ?User $account, ?string $role): array
    {
        return [
            'id' => $employee->id,
            'code' => $employee->employee_code,
            'first_name' => $employee->first_name,
            'last_name' => $employee->last_name,
            'name' => $employee->full_name,
            'photo_url' => EmployeeFiles::photoUrl($employee),
            'email' => $employee->email,
            'personal_email' => $employee->personal_email,
            'father_name' => $employee->father_name,
            'phone' => $employee->phone,
            'dob' => $employee->dob?->format('Y-m-d'),
            'gender' => $employee->gender,
            'marital_status' => $employee->marital_status,
            'cnic' => $employee->cnic,
            'department_id' => $employee->department_id,
            'designation_id' => $employee->designation_id,
            'manager_id' => $employee->manager_id,
            'second_manager_id' => $employee->second_manager_id,
            'joining_date' => $employee->joining_date->format('Y-m-d'),
            'probation_end_date' => $employee->probation_end_date?->format('Y-m-d'),
            'next_increment_month' => $employee->next_increment_month,
            'sales_target' => $employee->sales_target,
            'sales_target_currency' => $employee->sales_target_currency,
            'sales_target_note' => $employee->sales_target_note,
            'employment_type' => $employee->employment_type,
            'status' => $employee->status,
            'last_working_day' => $employee->last_working_day?->format('Y-m-d'),
            'device_user_id' => $employee->device_user_id,
            'shift_id' => $employee->shift_id,
            'attendance_exempt' => (bool) $employee->attendance_exempt,
            'portal_punch' => (bool) $employee->portal_punch,
            'role' => $role ?? EmployeeRoles::DEFAULT,
            'has_login' => $account !== null,
            'login_active' => $account?->is_active,
            'address' => $employee->contact?->address,
            'emergency_name' => $employee->contact?->emergency_name,
            'emergency_phone' => $employee->contact?->emergency_phone,
            'bank_name' => $employee->bankAccount?->bank_name,
            'account_title' => $employee->bankAccount?->account_title,
            'account_number' => $employee->bankAccount?->account_number,
            'iban' => $employee->bankAccount?->iban,
        ];
    }

    /**
     * Which field a unique-index violation is about (the validation normally catches these first; this is the race).
     *
     * @return array<string, string>
     */
    private function duplicateError(UniqueConstraintViolationException $e): array
    {
        $message = (string) ($e->errorInfo[2] ?? '');

        return match (true) {
            str_contains($message, 'cnic') => ['cnic' => 'An employee with this CNIC already exists.'],
            str_contains($message, 'device_user_id') => ['device_user_id' => 'This machine user ID is already used by another employee.'],
            str_contains($message, 'employee_code') => ['employee_code' => 'This employee code is already taken.'],
            str_contains($message, 'users.email'), str_contains($message, 'users_email') => ['email' => 'A user with this email already exists.'],
            default => ['email' => 'An employee with this email already exists.'],
        };
    }

    /**
     * Rows per status in one grouped query; "all" is their sum.
     *
     * @param  Builder<Employee>  $query
     * @return array<string, int>
     */
    private function counts(Builder $query): array
    {
        $grouped = $query
            ->toBase()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $counts = [];
        foreach (config('hrm.employees.statuses') as $status) {
            $counts[$status] = (int) ($grouped[$status] ?? 0);
        }

        return ['all' => array_sum($counts), ...$counts];
    }

    private function view(Request $request): string
    {
        $value = $request->query('view');

        return is_string($value) && in_array($value, self::VIEWS, true) ? $value : self::VIEWS[0];
    }
}

<?php

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Support\Settings;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Notification;

const DN_OUTSIDER_FIRST = 'Xylophonia';
const DN_OUTSIDER_DOB_YEAR = '1971';

beforeEach(function () {
    Notification::fake();
    // Storage and the app run in UTC; the company's display zone is Asia/Karachi (UTC+5, no DST).
    $this->dnZone = [date_default_timezone_get(), config('app.timezone')];
    config(['app.timezone' => 'UTC']);
    date_default_timezone_set('UTC');
    // Pin the display zone so the day-boundary tests never depend on the default setting.
    Settings::set('company', ['timezone' => 'Asia/Karachi']);
});

afterEach(function () {
    [$php, $app] = $this->dnZone;
    date_default_timezone_set($php);
    config(['app.timezone' => $app]);
    Date::setTestNow();
});

function dnPlace(): array
{
    $dept = Department::where('name', 'Sales')->first() ?? Department::factory()->create(['name' => 'Sales']);
    $desig = Designation::where('department_id', $dept->id)->first()
        ?? Designation::factory()->create(['department_id' => $dept->id, 'name' => 'Sales Executive']);

    return ['department_id' => $dept->id, 'designation_id' => $desig->id];
}

function dnEmployee(array $attrs = []): Employee
{
    // A fixed past joining date: the tests freeze "now", and a random one could fall after it.
    return Employee::factory()->create(array_merge(dnPlace(), ['joining_date' => '2020-01-01'], $attrs));
}

function dnProps($response): array
{
    return $response->viewData('page')['props'];
}

/** The page's own props (shared props such as auth and app left out). */
function dnPageProps($response): array
{
    return array_diff_key(dnProps($response), array_flip(['auth', 'app', 'flash', 'errors', 'name', 'quote', 'sidebarOpen', 'updateFlag', 'punchClock']));
}

/**
 * Company: 3 active, 2 probation, and one each of inactive, resigned, terminated.
 * The manager's team: the manager (active) + 2 direct reports (1 active, 1 probation) + 1 resigned report,
 * and one indirect report (not counted for the manager).
 */
function dnCompany(): array
{
    $managerUser = userWithRole('manager');
    $manager = employeeFor($managerUser, array_merge(dnPlace(), ['status' => 'active']));
    $direct = dnEmployee(['manager_id' => $manager->id, 'status' => 'active']);
    dnEmployee(['manager_id' => $manager->id, 'status' => 'probation']);
    dnEmployee(['manager_id' => $manager->id, 'status' => 'resigned']);
    dnEmployee(['manager_id' => $direct->id, 'status' => 'active', 'first_name' => DN_OUTSIDER_FIRST, 'dob' => DN_OUTSIDER_DOB_YEAR.'-06-15']);
    dnEmployee(['status' => 'probation']);
    dnEmployee(['status' => 'inactive']);
    dnEmployee(['status' => 'terminated']);

    // active: manager, direct, outsider = 3; probation: 2; inactive/resigned/terminated: 3.
    return [$managerUser, $manager];
}

// ---------------------------------------------------------------- route

it('keeps the dashboard route name and URL, and opens for every role', function (string $role) {
    expect(route('dashboard', [], false))->toBe('/dashboard');

    $this->actingAs(userWithRole($role))->get('/dashboard')->assertOk()
        ->assertInertia(fn ($p) => $p->component('dashboard'));
})->with(['admin', 'hr', 'manager', 'employee']);

// ---------------------------------------------------------------- Total Employees

it('counts active and probation employees company-wide for Admin and HR', function (string $role) {
    dnCompany();

    $props = dnProps($this->actingAs(userWithRole($role))->get('/dashboard')->assertOk());

    expect($props['employeeCount'])->toBe(['scope' => 'company', 'total' => 5, 'probation' => 2]);
})->with(['admin', 'hr']);

it('counts the manager and their direct reports for a Manager, never anyone else', function () {
    [$managerUser] = dnCompany();

    $props = dnProps($this->actingAs($managerUser)->get('/dashboard')->assertOk());

    // Manager (active) + direct active + direct probation; the resigned report and the indirect report are not counted.
    expect($props['employeeCount'])->toBe(['scope' => 'team', 'total' => 3, 'probation' => 1]);
});

it('gives a Manager with no employee record a zero team', function () {
    dnCompany();

    $props = dnProps($this->actingAs(userWithRole('manager'))->get('/dashboard')->assertOk());

    expect($props['employeeCount'])->toBe(['scope' => 'team', 'total' => 0, 'probation' => 0]);
});

it('sends a plain Employee no count at all', function () {
    dnCompany();
    $user = userWithRole('employee');
    employeeFor($user, dnPlace());

    $props = dnProps($this->actingAs($user)->get('/dashboard')->assertOk());

    expect($props)->not->toHaveKey('employeeCount')
        ->and($props)->not->toHaveKey('birthdays');
});

it('reports zero on probation when nobody is', function () {
    dnEmployee(['status' => 'active']);
    dnEmployee(['status' => 'inactive']);

    $props = dnProps($this->actingAs(userWithRole('admin'))->get('/dashboard')->assertOk());

    expect($props['employeeCount'])->toBe(['scope' => 'company', 'total' => 1, 'probation' => 0]);
});

// ---------------------------------------------------------------- Birthdays this month

it('lists this month\'s birthdays for Admin and HR, sorted by day, with today flagged and no year', function (string $role) {
    Date::setTestNow('2026-06-15 06:00:00'); // 11:00 in Karachi
    $today = dnEmployee(['first_name' => 'Birthday', 'last_name' => 'Person', 'dob' => '1990-06-15', 'status' => 'active']);
    dnEmployee(['first_name' => 'Probation', 'last_name' => 'Birthday', 'dob' => '2001-06-15', 'status' => 'probation']);
    dnEmployee(['first_name' => 'Gone', 'last_name' => 'Person', 'dob' => '1985-06-15', 'status' => 'resigned']);
    dnEmployee(['first_name' => 'Tomorrow', 'last_name' => 'Person', 'dob' => '1990-06-16']);
    dnEmployee(['first_name' => 'Early', 'last_name' => 'Person', 'dob' => '1992-06-02']);
    dnEmployee(['first_name' => 'July', 'last_name' => 'Person', 'dob' => '1990-07-15']);
    dnEmployee(['first_name' => 'May', 'last_name' => 'Person', 'dob' => '1990-05-15']);
    dnEmployee(['first_name' => 'No', 'last_name' => 'Date', 'dob' => null]);

    $response = $this->actingAs(userWithRole($role))->get('/dashboard')->assertOk();
    $birthdays = dnProps($response)['birthdays'];

    expect($birthdays['month'])->toBe(6)
        ->and($birthdays['label'])->toBe('June')
        ->and($birthdays['today'])->toBe(15)
        ->and(array_column($birthdays['people'], 'name'))
        ->toBe(['Early Person', 'Birthday Person', 'Probation Birthday', 'Tomorrow Person'])
        ->and(array_column($birthdays['people'], 'is_today'))->toBe([false, true, true, false])
        ->and(array_column($birthdays['people'], 'day'))->toBe([2, 15, 15, 16])
        ->and($birthdays['people'][1])->toBe([
            'id' => $today->id,
            'name' => 'Birthday Person',
            'designation' => 'Sales Executive',
            'department' => 'Sales',
            'photo_url' => null,
            'day' => 15,
            'is_today' => true,
        ]);

    // The birth year and the full date never reach the browser, in any prop (the attendance ones included).
    $json = json_encode(dnPageProps($response));
    expect($json)->not->toContain('1990')->not->toContain('2001')->not->toContain('1992')->not->toContain('dob');
    // The attendance figures name today's date ("2026-06-15"): the only "06-15" allowed is inside that exact string.
    expect(str_replace('2026-06-15', '', $json))->not->toContain('06-15');
})->with(['admin', 'hr']);

it('sends an empty birthday list when nobody has a birthday this month', function () {
    Date::setTestNow('2026-06-15 06:00:00');
    dnEmployee(['dob' => '1990-01-01']);

    $props = dnProps($this->actingAs(userWithRole('admin'))->get('/dashboard')->assertOk());

    expect($props['birthdays']['people'])->toBe([])
        ->and($props['birthdays']['label'])->toBe('June');
});

it('lists every working person born this month, earlier days included, but not leavers or people who have not started', function () {
    Date::setTestNow('2026-12-04 06:00:00'); // 11:00 on 4 December in Karachi
    dnEmployee(['first_name' => 'Rabeet', 'dob' => '1990-12-08']);
    dnEmployee(['first_name' => 'Moiz', 'dob' => '1995-12-27']);
    dnEmployee(['first_name' => 'Earlier', 'dob' => '1993-12-02']);
    dnEmployee(['first_name' => 'Today', 'dob' => '1992-12-04', 'status' => 'probation']);
    dnEmployee(['first_name' => 'Inactive', 'dob' => '1991-12-10', 'status' => 'inactive']);
    dnEmployee(['first_name' => 'Terminated', 'dob' => '1991-12-12', 'status' => 'terminated', 'last_working_day' => '2026-09-15']);
    // Still "active" but past the last working day (the leave calendar leaves them out too).
    dnEmployee(['first_name' => 'Gone', 'dob' => '1991-12-13', 'last_working_day' => '2026-11-20']);
    // Last working day today: still working.
    dnEmployee(['first_name' => 'Lastday', 'dob' => '1991-12-20', 'last_working_day' => '2026-12-04']);
    // Joins later this month: not on the team yet.
    dnEmployee(['first_name' => 'Future', 'dob' => '1999-12-14', 'status' => 'probation', 'joining_date' => '2026-12-15']);
    dnEmployee(['first_name' => 'Nodob', 'dob' => null]);

    $people = dnProps($this->actingAs(userWithRole('admin'))->get('/dashboard')->assertOk())['birthdays']['people'];

    expect(array_map(fn ($p) => [explode(' ', $p['name'])[0], $p['day'], $p['is_today']], $people))->toBe([
        ['Earlier', 2, false],
        ['Today', 4, true],
        ['Rabeet', 8, false],
        ['Lastday', 20, false],
        ['Moiz', 27, false],
    ]);
});

it('decides the month and "today" in the display timezone, not in UTC', function () {
    dnEmployee(['first_name' => 'Lastofmarch', 'dob' => '1990-03-31']);
    dnEmployee(['first_name' => 'Firstofapril', 'dob' => '1990-04-01']);
    $admin = userWithRole('admin');
    $view = fn () => dnProps($this->actingAs($admin)->get('/dashboard')->assertOk())['birthdays'];

    // 18:59:59 UTC on 31 March is 23:59:59 on 31 March in Karachi.
    Date::setTestNow('2026-03-31 18:59:59');
    $before = $view();

    // 19:00:00 UTC on 31 March is already 00:00 on 1 April in Karachi (UTC still says March).
    Date::setTestNow('2026-03-31 19:00:00');
    $after = $view();

    $first = fn (array $b) => array_map(fn ($p) => explode(' ', $p['name'])[0], $b['people']);
    expect($first($before))->toBe(['Lastofmarch'])
        ->and($before['today'])->toBe(31)
        ->and($before['people'][0]['is_today'])->toBeTrue()
        ->and($first($after))->toBe(['Firstofapril'])
        ->and($after['today'])->toBe(1)
        ->and($after['people'][0]['is_today'])->toBeTrue();
});

it('shows people born on 29 February on the 28th in a non-leap year, and on the 29th in a leap year', function () {
    dnEmployee(['first_name' => 'Leapling', 'dob' => '2000-02-29']);
    dnEmployee(['first_name' => 'Twentyeighth', 'dob' => '1995-02-28']);
    $admin = userWithRole('admin');
    $view = function () use ($admin) {
        $people = dnProps($this->actingAs($admin)->get('/dashboard')->assertOk())['birthdays']['people'];

        return array_map(fn ($p) => [explode(' ', $p['name'])[0], $p['day'], $p['is_today']], $people);
    };

    Date::setTestNow('2027-02-28 07:00:00'); // 2027 is not a leap year
    expect($view())->toBe([['Leapling', 28, true], ['Twentyeighth', 28, true]]);

    Date::setTestNow('2027-02-10 07:00:00');
    expect($view())->toBe([['Leapling', 28, false], ['Twentyeighth', 28, false]]);

    Date::setTestNow('2027-03-01 07:00:00');
    expect($view())->toBe([]);

    Date::setTestNow('2028-02-28 07:00:00'); // 2028 is a leap year
    expect($view())->toBe([['Twentyeighth', 28, true], ['Leapling', 29, false]]);

    Date::setTestNow('2028-02-29 07:00:00');
    expect($view())->toBe([['Twentyeighth', 28, false], ['Leapling', 29, true]]);
});

it('sends a Manager and an Employee no birthday data at all, even on a team member\'s birthday', function (string $role) {
    Date::setTestNow('2026-06-15 06:00:00');
    [$managerUser, $manager] = dnCompany(); // the indirect report was born on 15 June
    dnEmployee(['manager_id' => $manager->id, 'first_name' => 'Teambirthday', 'dob' => '1988-06-15']);

    $user = $role === 'manager' ? $managerUser : userWithRole('employee');
    if ($role === 'employee') {
        employeeFor($user, array_merge(dnPlace(), ['dob' => '1999-06-15']));
    }

    $response = $this->actingAs($user)->get('/dashboard')->assertOk();
    $props = dnProps($response);
    $json = json_encode(dnPageProps($response));

    expect($props)->not->toHaveKey('birthdays')
        ->and($json)->not->toContain('Teambirthday')
        ->and($json)->not->toContain(DN_OUTSIDER_FIRST)
        ->and($json)->not->toContain('1988')
        ->and($json)->not->toContain('1999')
        ->and($json)->not->toContain(DN_OUTSIDER_DOB_YEAR)
        ->and($json)->not->toContain('dob');
})->with(['manager', 'employee']);

it('walks every page prop of each role and finds only the allowed keys', function (string $role, array $keys) {
    dnCompany();
    $user = userWithRole($role);

    $props = dnPageProps($this->actingAs($user)->get('/dashboard')->assertOk());

    expect(array_keys($props))->toEqualCanonicalizing($keys);
    if (isset($props['employeeCount'])) {
        expect(array_keys($props['employeeCount']))->toBe(['scope', 'total', 'probation']);
    }
})->with([
    ['admin', ['hasEmployee', 'employeeCount', 'birthdays', 'attendanceDay', 'attendanceToday', 'lateToday', 'attendanceTrend', 'pendingLeaves', 'onLeaveToday', 'leaveByStatus', 'payrollThisMonth', 'exitsWaiting', 'upcomingLeavers', 'increments']],
    ['hr', ['hasEmployee', 'employeeCount', 'birthdays', 'attendanceDay', 'attendanceToday', 'lateToday', 'attendanceTrend', 'pendingLeaves', 'onLeaveToday', 'leaveByStatus', 'payrollThisMonth', 'exitsWaiting', 'upcomingLeavers', 'increments']],
    ['manager', ['hasEmployee', 'employeeCount', 'attendanceDay', 'attendanceToday', 'lateToday', 'attendanceTrend', 'pendingLeaves', 'onLeaveToday', 'leaveByStatus', 'exitsWaiting']],
    ['employee', ['hasEmployee']],
]);

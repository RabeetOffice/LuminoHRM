<?php

use App\Exports\EmployeesExport;
use App\Imports\EmployeeImportValidator;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/** Production with Design (Designer) under it, and Sales at top level. */
function subOrg(): array
{
    $production = Department::create(['name' => 'Production']);
    $design = Department::create(['name' => 'Design', 'parent_id' => $production->id]);
    $sales = Department::create(['name' => 'Sales']);
    $designer = Designation::create(['name' => 'Designer', 'department_id' => $design->id]);

    return compact('production', 'design', 'sales', 'designer');
}

function seedMigration(): object
{
    return require database_path('migrations/2026_12_03_100100_seed_company_departments.php');
}

// ---------------------------------------------------------------- create, edit, one level only

it('adds a sub-department under a top-level department', function () {
    $production = Department::create(['name' => 'Production']);

    $this->actingAs(userWithRole('admin'))
        ->post('/organization/departments', ['name' => 'SEO', 'parent_id' => $production->id])
        ->assertSessionHasNoErrors();

    expect(Department::firstWhere('name', 'SEO')->parent_id)->toBe($production->id);
});

it('treats an empty parent as top level', function () {
    $this->actingAs(userWithRole('admin'))
        ->post('/organization/departments', ['name' => 'IT', 'parent_id' => ''])
        ->assertSessionHasNoErrors();

    expect(Department::firstWhere('name', 'IT')->parent_id)->toBeNull();
});

it('moves a department under another, and back to top level', function () {
    ['production' => $production, 'sales' => $sales] = subOrg();
    $admin = userWithRole('admin');

    $this->actingAs($admin)->put("/organization/departments/{$sales->id}", ['name' => 'Sales', 'parent_id' => $production->id])->assertSessionHasNoErrors();
    expect($sales->fresh()->parent_id)->toBe($production->id);

    $this->actingAs($admin)->put("/organization/departments/{$sales->id}", ['name' => 'Sales', 'parent_id' => ''])->assertSessionHasNoErrors();
    expect($sales->fresh()->parent_id)->toBeNull();
});

it('keeps the parent when an update leaves it out', function () {
    ['design' => $design, 'production' => $production] = subOrg();

    $this->actingAs(userWithRole('admin'))->put("/organization/departments/{$design->id}", ['name' => 'Design Team'])->assertSessionHasNoErrors();

    expect($design->fresh())->name->toBe('Design Team')->parent_id->toBe($production->id);
});

it('refuses a sub-department as a parent', function () {
    ['design' => $design] = subOrg();

    $this->actingAs(userWithRole('admin'))
        ->post('/organization/departments', ['name' => 'Logos', 'parent_id' => $design->id])
        ->assertSessionHasErrors(['parent_id' => 'Choose a top-level department: a sub-department cannot have sub-departments of its own.']);

    expect(Department::where('name', 'Logos')->exists())->toBeFalse();
});

it('refuses to place a department that has sub-departments under another', function () {
    ['production' => $production, 'sales' => $sales] = subOrg();

    $this->actingAs(userWithRole('admin'))
        ->put("/organization/departments/{$production->id}", ['name' => 'Production', 'parent_id' => $sales->id])
        ->assertSessionHasErrors(['parent_id' => 'This department has sub-departments, so it cannot be placed under another department.']);

    expect($production->fresh()->parent_id)->toBeNull();
});

it('refuses a department as its own parent and an unknown parent', function () {
    ['sales' => $sales] = subOrg();
    $admin = userWithRole('admin');

    $this->actingAs($admin)->put("/organization/departments/{$sales->id}", ['name' => 'Sales', 'parent_id' => $sales->id])
        ->assertSessionHasErrors(['parent_id' => 'A department cannot sit under itself.']);
    $this->actingAs($admin)->post('/organization/departments', ['name' => 'Ghost', 'parent_id' => 999999])->assertSessionHasErrors('parent_id');
    $this->actingAs($admin)->post('/organization/departments', ['name' => 'Ghost', 'parent_id' => 'abc'])->assertSessionHasErrors('parent_id');

    expect($sales->fresh()->parent_id)->toBeNull();
});

it('keeps names unique across levels', function () {
    ['production' => $production] = subOrg();

    $this->actingAs(userWithRole('admin'))
        ->post('/organization/departments', ['name' => 'design', 'parent_id' => $production->id])
        ->assertSessionHasErrors(['name' => 'A department with this name already exists.']);
});

it('will not delete a department that still has sub-departments', function () {
    ['production' => $production] = subOrg();

    $this->actingAs(userWithRole('admin'))->delete("/organization/departments/{$production->id}")
        ->assertSessionHas('error', "Move or delete this department's sub-departments first.");

    expect($production->fresh())->not->toBeNull();
});

it('deletes an empty sub-department', function () {
    ['design' => $design, 'designer' => $designer] = subOrg();
    $designer->delete();

    $this->actingAs(userWithRole('admin'))->delete("/organization/departments/{$design->id}")->assertSessionHas('success');

    expect($design->fresh())->toBeNull();
});

it('refuses deleting a parent at the database too', function () {
    ['production' => $production] = subOrg();

    expect(fn () => DB::table('departments')->where('id', $production->id)->delete())->toThrow(QueryException::class);
});

it('records the parent by name in the audit log', function () {
    $production = Department::create(['name' => 'Production']);
    $this->actingAs(userWithRole('admin'))->post('/organization/departments', ['name' => 'SEO', 'parent_id' => $production->id]);

    $entry = Activity::where('description', 'Department created')->latest('id')->first();

    expect($entry->properties['attributes'])->parent_id->toBe($production->id)->parent->toBe('Production');
});

// ---------------------------------------------------------------- the Departments page

it('lists each sub-department right after its parent', function () {
    subOrg();
    Department::create(['name' => 'Accounts']);

    $this->actingAs(userWithRole('admin'))->get('/organization')
        ->assertInertia(fn ($p) => $p
            ->where('departments.data.0.name', 'Accounts')
            ->where('departments.data.1.name', 'Production')
            ->where('departments.data.1.children_count', 1)
            ->where('departments.data.2.name', 'Design')
            ->where('departments.data.2.parent_name', 'Production')
            ->where('departments.data.3.name', 'Sales')
            ->where('parentOptions', fn ($options) => collect($options)->pluck('name')->all() === ['Accounts', 'Production', 'Sales'])
            ->where('departmentOptions.2.name', 'Production › Design'));
});

it('finds the sub-departments of a parent that matches the search', function () {
    subOrg();

    $this->actingAs(userWithRole('admin'))->get('/organization?search=produc')
        ->assertInertia(fn ($p) => $p->has('departments.data', 2)->where('departments.data.1.name', 'Design'));
});

it('labels a designation of a sub-department with its parent', function () {
    subOrg();

    $this->actingAs(userWithRole('admin'))->get('/organization?tab=designations')
        ->assertInertia(fn ($p) => $p->where('designations.data.0.department_name', 'Production › Design'));
});

// ---------------------------------------------------------------- employees

it('shows a sub-department as "Production › Design" on the employees list and form', function () {
    ['design' => $design, 'designer' => $designer] = subOrg();
    Employee::factory()->create(['department_id' => $design->id, 'designation_id' => $designer->id]);
    $admin = userWithRole('admin');

    $this->actingAs($admin)->get('/employees')
        ->assertInertia(fn ($p) => $p
            ->where('employees.data.0.department', 'Production › Design')
            ->where('departments', fn ($d) => collect($d)->pluck('name')->all() === ['Production', 'Production › Design', 'Sales']));

    $this->actingAs($admin)->get('/employees/create')
        ->assertInertia(fn ($p) => $p->where('departments.1.name', 'Production › Design'));
});

it('includes the sub-departments when the employees list is filtered by a parent', function () {
    ['production' => $production, 'design' => $design, 'sales' => $sales, 'designer' => $designer] = subOrg();
    $staff = Designation::create(['name' => 'Production Staff', 'department_id' => $production->id]);
    Employee::factory()->create(['first_name' => 'Pat', 'department_id' => $production->id, 'designation_id' => $staff->id]);
    Employee::factory()->create(['first_name' => 'Dee', 'department_id' => $design->id, 'designation_id' => $designer->id]);
    Employee::factory()->create(['first_name' => 'Sam', 'department_id' => $sales->id]);
    $admin = userWithRole('admin');

    $this->actingAs($admin)->get("/employees?department_id={$production->id}")
        ->assertInertia(fn ($p) => $p
            ->has('employees.data', 2)
            // The designation filter offers the sub-departments' designations too.
            ->where('designations', fn ($d) => collect($d)->pluck('name')->sort()->values()->all() === ['Designer', 'Production Staff']));

    $this->actingAs($admin)->get("/employees?department_id={$production->id}&designation_id={$designer->id}")
        ->assertInertia(fn ($p) => $p->has('employees.data', 1)->where('filters.designation_id', $designer->id));

    $this->actingAs($admin)->get("/employees?department_id={$design->id}")
        ->assertInertia(fn ($p) => $p->has('employees.data', 1)->where('employees.data.0.department', 'Production › Design'));
});

// ---------------------------------------------------------------- import and export

it('imports a sub-department by its own name, with its parent, or with a slash', function (string $cell) {
    ['design' => $design] = subOrg();

    $checked = (new EmployeeImportValidator)->check([
        ['line' => 2, 'cells' => ['department' => $cell, 'designation' => 'Designer']],
    ], userWithRole('admin'));

    expect($checked[0]['data']['department_id'])->toBe($design->id)
        ->and($checked[0]['data']['designation_id'])->not->toBeNull()
        ->and(implode(' ', $checked[0]['errors']))->not->toContain('Department')->not->toContain('Designation');
})->with(['Design', 'Production › Design', 'Production / Design', ' production/design ', 'Production > Design']);

it('refuses a sub-department written under the wrong parent', function () {
    subOrg();

    $checked = (new EmployeeImportValidator)->check([
        ['line' => 2, 'cells' => ['department' => 'Sales / Design', 'designation' => 'Designer']],
    ], userWithRole('admin'));

    expect($checked[0]['data']['department_id'])->toBeNull()
        ->and(implode(' ', $checked[0]['errors']))->toContain('Department "Sales / Design" does not exist.');
});

it('names the sub-department with its parent when a designation is not in it', function () {
    subOrg();

    $checked = (new EmployeeImportValidator)->check([
        ['line' => 2, 'cells' => ['department' => 'Design', 'designation' => 'Writer']],
    ], userWithRole('admin'));

    expect(implode(' ', $checked[0]['errors']))->toContain('Designation "Writer" does not exist in the Production › Design department.');
});

it('exports a sub-department in a form the import reads back', function () {
    ['design' => $design, 'designer' => $designer] = subOrg();
    $employee = Employee::factory()->create(['department_id' => $design->id, 'designation_id' => $designer->id]);

    $export = new EmployeesExport(Employee::query()->whereKey($employee->id));
    $row = $export->map($export->query()->first());
    $cell = $row[array_search('Department*', $export->headings(), true)];

    expect($cell)->toBe('Production › Design');

    $checked = (new EmployeeImportValidator)->check([['line' => 2, 'cells' => ['department' => $cell, 'designation' => 'Designer']]], userWithRole('admin'));
    expect($checked[0]['data']['department_id'])->toBe($design->id);
});

// ---------------------------------------------------------------- the company structure data migration

it('does nothing to a test database when migrations run', function () {
    seedMigration()->up();

    expect(Department::count())->toBe(0);
});

it('creates the company departments, sub-departments and designations', function () {
    seedMigration()->apply();

    $production = Department::firstWhere('name', 'Production');

    expect(Department::whereNull('parent_id')->orderBy('name')->pluck('name')->all())
        ->toBe(['Australia Sales', 'HR', 'IT', 'Production', 'UK & Ireland Sales', 'UK Sales'])
        ->and(Department::where('parent_id', $production->id)->orderBy('name')->pluck('name')->all())
        ->toBe(['Content Writing', 'Design', 'Development', 'SEO', 'Social Media', 'Video Editing'])
        ->and(Department::firstWhere('name', 'UK Sales')->designations()->count())->toBe(6)
        ->and(Department::firstWhere('name', 'Australia Sales')->designations()->count())->toBe(6)
        ->and(Department::firstWhere('name', 'Video Editing')->designations()->orderBy('name')->pluck('name')->all())
        ->toBe(['Video Editor', 'Video Editor Intern'])
        ->and(Designation::count())->toBe(1 + 1 + 1 + 6 + 2 + 6 + 2 + 2 + 1 + 1 + 2 + 2);
});

it('is idempotent: running it twice gives the same rows', function () {
    $snapshot = fn () => [
        DB::table('departments')->orderBy('id')->get(['id', 'name', 'parent_id'])->toArray(),
        DB::table('designations')->orderBy('id')->get(['id', 'name', 'department_id'])->toArray(),
    ];

    seedMigration()->apply();
    $first = $snapshot();
    seedMigration()->apply();

    expect($snapshot())->toEqual($first);
});

it('never renames, deletes or moves existing rows beyond placing a free top-level sub-department name', function () {
    $hr = Department::create(['name' => 'hr']);
    $hrLead = Designation::create(['name' => 'HR Lead', 'department_id' => $hr->id]);
    $existingHr = Designation::create(['name' => 'hr', 'department_id' => $hr->id]);
    $design = Department::create(['name' => 'Design']); // free: top level, no children -> placed under Production
    $marketing = Department::create(['name' => 'Marketing']);
    $seo = Department::create(['name' => 'SEO', 'parent_id' => $marketing->id]); // already under another: left alone
    $video = Department::create(['name' => 'Video Editing']);
    $reels = Department::create(['name' => 'Reels', 'parent_id' => $video->id]); // a parent itself: stays top level
    $before = DB::table('departments')->whereIn('id', [$hr->id, $marketing->id, $seo->id, $video->id, $reels->id])->orderBy('id')->get()->toArray();

    seedMigration()->apply();
    seedMigration()->apply();

    $production = Department::firstWhere('name', 'Production');

    expect(DB::table('departments')->whereIn('id', [$hr->id, $marketing->id, $seo->id, $video->id, $reels->id])->orderBy('id')->get()->toArray())->toEqual($before)
        ->and($design->fresh()->parent_id)->toBe($production->id)
        ->and($design->fresh()->name)->toBe('Design')
        ->and(Department::whereRaw('LOWER(name) = ?', ['hr'])->count())->toBe(1)
        // The existing "hr" designation counts as "HR": no second one; the other designation is untouched.
        ->and($hr->designations()->orderBy('id')->pluck('name')->all())->toBe(['HR Lead', 'hr'])
        ->and($hrLead->fresh())->not->toBeNull()
        ->and($existingHr->fresh()->name)->toBe('hr')
        ->and($seo->designations()->pluck('name')->all())->toBe(['SEO Specialist'])
        ->and($video->designations()->count())->toBe(2);
});

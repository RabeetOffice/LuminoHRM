<?php

use App\Models\Employee;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Storage::fake('local');
});

it('lets any employee upload, replace and remove their own photo, and the header shows it', function () {
    $user = userWithRole('employee');
    $employee = employeeFor($user);

    $this->actingAs($user)->post(route('my.photo.update'), ['photo' => UploadedFile::fake()->image('me.png', 120, 120)])
        ->assertSessionHasNoErrors()->assertSessionHas('success');

    $path = $employee->fresh()->photo_path;
    expect($path)->not->toBeNull();
    Storage::disk('local')->assertExists($path);
    expect(Activity::query()->where('description', 'Employee photo added')->where('causer_id', $user->id)->exists())->toBeTrue();

    $this->actingAs($user)->get(route('my.profile'))
        ->assertInertia(fn ($page) => $page->where('auth.user.avatar', fn ($url) => is_string($url) && str_contains($url, "/employees/{$employee->id}/photo")));

    $this->actingAs($user)->post(route('my.photo.update'), ['photo' => UploadedFile::fake()->image('me.jpg', 100, 100)])
        ->assertSessionHasNoErrors();
    Storage::disk('local')->assertMissing($path);

    $this->actingAs($user)->delete(route('my.photo.destroy'))->assertSessionHas('success');
    expect($employee->fresh()->photo_path)->toBeNull();
});

it('refuses a file that is not an image', function () {
    $user = userWithRole('employee');
    $employee = employeeFor($user);

    $this->actingAs($user)->post(route('my.photo.update'), ['photo' => UploadedFile::fake()->createWithContent('me.png', '<?php echo 1;')])
        ->assertSessionHasErrors('photo');

    expect($employee->fresh()->photo_path)->toBeNull();
});

it('only ever changes your own record', function () {
    $user = userWithRole('employee');
    $mine = employeeFor($user);
    $other = Employee::factory()->create();

    // No way to name another record: an employee_id in the request is ignored.
    $this->actingAs($user)->post(route('my.photo.update'), ['photo' => UploadedFile::fake()->image('me.png', 100, 100), 'employee_id' => $other->id])
        ->assertSessionHasNoErrors();

    expect($other->fresh()->photo_path)->toBeNull()
        ->and($mine->fresh()->photo_path)->not->toBeNull();

    // And the employee form's route stays closed to a plain employee.
    $this->actingAs($user)->post(route('employees.photo.update', $other->id), ['photo' => UploadedFile::fake()->image('x.png', 100, 100)])
        ->assertForbidden();
});

it('refuses an account with no employee record', function () {
    $user = userWithRole('admin');

    $this->actingAs($user)->post(route('my.photo.update'), ['photo' => UploadedFile::fake()->image('me.png', 100, 100)])
        ->assertForbidden();
});

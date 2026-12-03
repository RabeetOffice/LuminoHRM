<?php

namespace App\Models;

use Database\Factories\DepartmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property string $name
 * @property int|null $parent_id
 * @property int|null $head_employee_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Department extends Model
{
    /** @use HasFactory<DepartmentFactory> */
    use HasFactory, LogsActivity;

    /** Shown between a parent and a sub-department: "Production › Design". */
    public const SEPARATOR = ' › ';

    protected $fillable = ['name', 'parent_id'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('organization')
            ->logOnly(['name', 'parent_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $event) => "Department {$event}");
    }

    /**
     * Called by the audit log before an entry is saved: shows the parent department by name next to its id,
     * for both the old and the new value.
     */
    public function beforeActivityLogged(Model $activity, string $event): void
    {
        $current = $activity->getAttribute('properties');
        $properties = $current instanceof Collection ? $current->all() : [];

        foreach (['old', 'attributes'] as $side) {
            if (isset($properties[$side]) && is_array($properties[$side]) && array_key_exists('parent_id', $properties[$side])) {
                $properties[$side]['parent'] = $properties[$side]['parent_id'] === null
                    ? null
                    : self::query()->whereKey($properties[$side]['parent_id'])->value('name');
            }
        }

        $activity->setAttribute('properties', new Collection($properties));
    }

    /** Last known name, stored with each entry so it survives deletion. */
    public function auditLabel(): string
    {
        return $this->name;
    }

    /**
     * The department this one sits under (sub-departments go one level deep only).
     *
     * @return BelongsTo<Department, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<Department, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * The name as shown wherever employees are listed or picked: "Production › Design" for a sub-department, the
     * plain name otherwise. Eager-load `parent:id,name` with the department to avoid a query per row.
     */
    public function label(): string
    {
        return $this->parent_id !== null && $this->parent !== null
            ? $this->parent->name.self::SEPARATOR.$this->name
            : $this->name;
    }

    /**
     * Departments for a select: id and label, each top-level department followed by its sub-departments.
     *
     * @param  Builder<Department>|null  $query  narrows the departments (for example to those of the people in scope)
     * @return list<array{id: int, name: string}>
     */
    public static function options(?Builder $query = null): array
    {
        return array_values(($query ?? self::query())
            ->with('parent:id,name')
            ->get(['id', 'name', 'parent_id'])
            ->sortBy(fn (Department $d) => [
                mb_strtolower($d->parent->name ?? $d->name),
                $d->parent_id === null ? 0 : 1,
                mb_strtolower($d->name),
                $d->id,
            ])
            ->map(fn (Department $d) => ['id' => $d->id, 'name' => $d->label()])
            ->all());
    }

    /**
     * The ids that filtering by this department covers: the department and its sub-departments (a subquery, for
     * `whereIn('department_id', ...)`).
     *
     * @return Builder<Department>
     */
    public static function withChildrenIds(int $id): Builder
    {
        return self::query()->select('id')->where(fn (Builder $q) => $q->whereKey($id)->orWhere('parent_id', $id));
    }

    /** @return HasMany<Designation, $this> */
    public function designations(): HasMany
    {
        return $this->hasMany(Designation::class);
    }

    /** @return HasMany<Employee, $this> */
    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    /**
     * The employee who heads this department, if one is set.
     *
     * @return BelongsTo<Employee, $this>
     */
    public function head(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'head_employee_id');
    }

    /**
     * Why this department cannot be deleted right now, or null when it can. The restrict foreign keys
     * (sub-departments, designations, employees) are the backstop for a row that appears after this check.
     */
    public function deleteBlocker(): ?string
    {
        if ($this->children()->exists()) {
            return "Move or delete this department's sub-departments first.";
        }

        if ($this->designations()->exists()) {
            return "Move or delete this department's designations first.";
        }

        if ($this->employees()->exists()) {
            return "Move this department's employees first.";
        }

        return null;
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Where one person's card sits on the organization chart (the shared company layout). Written only by
 * OrganizationChartController (positions, resetPositions). Canvas pixels, the card's top-left corner.
 *
 * @property int $id
 * @property int $employee_id
 * @property int $x
 * @property int $y
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class OrgChartPosition extends Model
{
    protected $fillable = ['employee_id', 'x', 'y', 'updated_by'];

    protected function casts(): array
    {
        return [
            'employee_id' => 'integer',
            'x' => 'integer',
            'y' => 'integer',
            'updated_by' => 'integer',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}

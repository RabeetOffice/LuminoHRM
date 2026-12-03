<?php

use Illuminate\Support\Facades\DB;

/*
| The 2026_12_05_110000 data migration: adds the common asset categories, never twice and never over a category HR
| already has under another common spelling. "Other" stays last.
*/

function accApply(): void
{
    (require database_path('migrations/2026_12_05_110000_add_common_asset_categories.php'))->apply();
}

/** @return list<string> the category names in list order */
function accNames(): array
{
    return DB::table('asset_categories')->orderBy('sort_order')->orderBy('id')->pluck('name')->all();
}

it('adds the missing common categories after the defaults and keeps Other last', function () {
    expect(accNames())->toBe(['Laptop', 'Phone', 'Monitor', 'Licence', 'Other']);

    accApply();

    expect(accNames())->toBe([
        'Laptop', 'Phone', 'Monitor', 'Licence',
        'Desktop', 'Mouse', 'Keyboard', 'Headset', 'Tablet', 'Charger & Cable', 'Webcam', 'Printer', 'Network Device',
        'Chair', 'Desk', 'SIM Card', 'Storage Drive', 'Bag',
        'Other',
    ]);
});

it('changes nothing when run again', function () {
    accApply();
    $before = DB::table('asset_categories')->orderBy('id')->get()->toArray();

    accApply();

    expect(DB::table('asset_categories')->orderBy('id')->get()->toArray())->toEqual($before);
});

it('skips a category HR already has under another name, in any case', function () {
    DB::table('asset_categories')->insert([
        ['name' => 'HEADPHONES', 'sort_order' => 6, 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'mice', 'sort_order' => 7, 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'Desktop', 'sort_order' => 8, 'created_at' => now(), 'updated_at' => now()],
    ]);

    accApply();
    $names = accNames();

    expect($names)->not->toContain('Headset')
        ->and($names)->not->toContain('Mouse')
        ->and(array_count_values(array_map('strtolower', $names))['desktop'])->toBe(1)
        ->and($names)->toContain('Keyboard')
        ->and(end($names))->toBe('Other');
});

it('leaves the order alone when every common category is already there', function () {
    accApply();
    DB::table('asset_categories')->where('name', 'Other')->update(['sort_order' => 1]);

    accApply();

    expect(accNames()[0])->toBe('Laptop')->and(DB::table('asset_categories')->where('name', 'Other')->value('sort_order'))->toBe(1);
});

<?php

use App\Domain\TimeTracking\HoursFormatter;
use App\Domain\TimeTracking\HoursParser;
use App\Domain\TimeTracking\TimeEntryService;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('stores whole minutes alongside the hours derived from them', function () {
    $entry = TimeEntry::factory()->create(['hours' => HoursParser::parse('0:05')])->fresh();

    expect($entry->minutes)->toBe(5)
        ->and($entry->hours)->toBe('0.083333');

    $entry->update(['minutes' => 50]);

    expect($entry->fresh()->hours)->toBe('0.833333');
});

it('rounds hours set directly to the nearest minute', function () {
    $entry = TimeEntry::factory()->create(['hours' => 0.08])->fresh();

    expect($entry->minutes)->toBe(5)
        ->and($entry->hours)->toBe('0.083333');
});

it('adds 5 minute entries up to an exact day total', function () {
    $user = User::factory()->create();
    $day = today()->toDateString();

    // Stored to 2 decimal places, six 5 minute entries totalled 8:29.
    foreach (['8:00', '0:05', '0:05', '0:05', '0:05', '0:05', '0:05'] as $input) {
        TimeEntry::factory()->create([
            'user_id' => $user->id,
            'spent_on' => $day,
            'hours' => HoursParser::parse($input),
        ]);
    }

    $total = (float) TimeEntry::query()->where('user_id', $user->id)->sum('hours');

    expect(HoursFormatter::asTime($total))->toBe('8:30')
        ->and((int) TimeEntry::query()->where('user_id', $user->id)->sum('minutes'))->toBe(510);
});

it('keeps the stored hours of an older entry when it is edited without changing its minutes', function () {
    $user = User::factory()->create();
    $entry = TimeEntry::factory()->create(['user_id' => $user->id, 'spent_on' => '2026-11-02']);
    $entry->project->users()->attach($user->id);
    DB::table('time_entries')->where('id', $entry->id)->update(['hours' => 0.08, 'minutes' => 5]);
    $entry = $entry->fresh();
    $this->actingAs($user);

    $service = app(TimeEntryService::class);
    $service->update($entry, ['notes' => 'Edited note']);
    $service->update($entry, ['hours' => HoursParser::parse('0:05')]);

    expect($entry->fresh()->hours)->toBe('0.080000');

    $service->update($entry, ['hours' => HoursParser::parse('0:10')]);

    expect($entry->fresh()->hours)->toBe('0.166667');
});

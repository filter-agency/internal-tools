<?php

use App\Livewire\Reports\TeamReport;
use App\Livewire\Reports\TimeReport;
use App\Models\AsanaTask;
use App\Models\Client;
use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('the Asana ticket tab lists linked tickets and falls back to client, project and task', function () {
    $admin = User::factory()->admin()->create();
    $member = User::factory()->create();
    $client = Client::factory()->create(['name' => 'Acme']);
    $project = Project::factory()->create(['client_id' => $client->id, 'name' => 'Website']);
    $task = Task::factory()->create(['name' => 'Development']);
    AsanaTask::create(['gid' => '1201', 'asana_project_gid' => 'BOARD', 'name' => 'Fix login', 'is_completed' => false]);

    $base = ['user_id' => $member->id, 'project_id' => $project->id, 'task_id' => $task->id, 'spent_on' => '2026-04-15'];
    TimeEntry::factory()->create([...$base, 'hours' => 3.0, 'asana_task_gid' => '1201']);
    TimeEntry::factory()->create([...$base, 'hours' => 1.0]);

    $this->actingAs($admin);

    Livewire::withQueryParams(['preset' => 'custom', 'from' => '2026-04-01', 'to' => '2026-04-30'])
        ->test(TeamReport::class, ['user' => $member])
        ->set('groupBy', 'asana_ticket')
        ->assertSeeHtml('href="https://app.asana.com/0/0/1201/f"')
        ->assertSee('Fix login')
        ->assertSee('Acme › Website › Development')
        ->assertSee('75% of hours linked to an Asana ticket');
});

test('the Asana ticket tab names unknown tickets by gid and never rounds a mixed split to 100%', function () {
    $admin = User::factory()->admin()->create();
    $member = User::factory()->create();
    $project = Project::factory()->create();
    $task = Task::factory()->create();
    AsanaTask::create(['gid' => '1300', 'asana_project_gid' => 'BOARD', 'name' => '', 'is_completed' => false]);

    $base = ['user_id' => $member->id, 'project_id' => $project->id, 'task_id' => $task->id, 'spent_on' => '2026-04-15'];
    TimeEntry::factory()->create([...$base, 'hours' => 100.0, 'asana_task_gid' => '9999']); // not in the cache
    TimeEntry::factory()->create([...$base, 'hours' => 50.0, 'asana_task_gid' => '1300']);  // cached with no name
    TimeEntry::factory()->create([...$base, 'hours' => 0.5]);                                // 150 / 150.5 = 99.67%

    $this->actingAs($admin);

    Livewire::withQueryParams(['preset' => 'custom', 'from' => '2026-04-01', 'to' => '2026-04-30'])
        ->test(TeamReport::class, ['user' => $member])
        ->set('groupBy', 'asana_ticket')
        ->assertSeeHtml('href="https://app.asana.com/0/0/9999/f"')
        ->assertSee('Asana task 9999')
        ->assertSee('Asana task 1300')
        ->assertSee('99% of hours linked to an Asana ticket');
});

test('the team-wide Time report falls back to Client for a grouping it has no tab for', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(TimeReport::class)
        ->set('groupBy', 'asana_ticket')
        ->assertSet('groupBy', 'client')
        ->set('groupBy', 'user')
        ->assertSet('groupBy', 'user');
});

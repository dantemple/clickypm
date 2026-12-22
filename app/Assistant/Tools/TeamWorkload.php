<?php

namespace App\Assistant\Tools;

use App\Assistant\ReportTool;
use App\Enums\TaskPriority;
use App\Models\Subtask;
use App\Models\Team;
use App\Models\User;

class TeamWorkload extends ReportTool
{
    public function name(): string
    {
        return 'team_workload';
    }

    public function description(): string
    {
        return 'Count open tasks by current assignee, including overdue, urgent, due in the next seven days and undated work. Includes zero counts and unassigned work. Subtasks on open tasks are counted separately. Counts measure assignments, not capacity, effort or productivity.';
    }

    protected function handle(User $user, Team $team, array $input): array
    {
        $projects = $this->scopeProjects($user, $team, $input['project'] ?? null);
        $open = $this->reportTasks($user, $team, $projects)->whereNull('completed_at');
        $subtasks = Subtask::query()->whereNull('completed_at')->whereIn('task_id', (clone $open)->select('tasks.id'));
        $today = today()->toDateString();
        $week = today()->addDays(7)->toDateString();
        $members = $team->members()->orderBy('users.name')->get(['users.id', 'users.name']);
        $empty = ['open' => 0, 'overdue' => 0, 'due_next_7_days' => 0, 'undated' => 0];
        $blank = ['tasks' => $empty + ['urgent' => 0], 'subtasks' => $empty];
        $rows = [];
        foreach ($members as $member) {
            $rows[$member->id] = ['name' => $member->name, 'role' => $member->getRelation('pivot')->role->value] + $blank;
        }
        $rows['unassigned'] = ['name' => 'Unassigned'] + $blank;
        $totals = $blank;
        $open->selectRaw('count(case when priority = ? then 1 end) as urgent', [TaskPriority::Urgent->value]);
        foreach (['tasks' => $open, 'subtasks' => $subtasks] as $type => $query) {
            $groups = $query->addSelect('assignee_id')->groupBy('assignee_id')
                ->selectRaw('count(*) as open, count(case when due_date is null then 1 end) as undated')
                ->selectRaw('count(case when due_date < ? then 1 end) as overdue', [$today])
                ->selectRaw('count(case when due_date >= ? and due_date < ? then 1 end) as due_next_7_days', [$today, $week])
                ->get();
            foreach ($groups as $group) {
                $key = $group->assignee_id ?? 'unassigned';
                if (! isset($rows[$key])) {
                    $key = 'former';
                    $rows[$key] ??= ['name' => 'Former members'] + $blank;
                }
                // Only parent tasks have a priority. Accumulate separate metrics for each type.
                foreach (array_keys($blank[$type]) as $metric) {
                    $count = (int) $group->getAttribute($metric);
                    $rows[$key][$type][$metric] = ($rows[$key][$type][$metric] ?? 0) + $count;
                    $totals[$type][$metric] = ($totals[$type][$metric] ?? 0) + $count;
                }
            }
        }

        return ['as_of_utc' => $today, 'totals' => $totals, 'assignments' => array_values($rows)];
    }
}

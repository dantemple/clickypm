<?php

namespace App\Assistant\Tools;

use App\Assistant\ReportTool;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;

class ProjectMetrics extends ReportTool
{
    private const PERIODS = ['this_week', 'last_week', 'this_month', 'last_month'];

    public function name(): string
    {
        return 'project_metrics';
    }

    public function description(): string
    {
        return 'Report project performance, task progress and weekly or monthly delivery comparisons across active projects. Current open, done, overdue and unassigned counts are snapshots. Creation and latest completion dates are compared across periods, Monday weeks, UTC. Excludes subtasks and requests.';
    }

    public function properties(): array
    {
        return parent::properties() + [
            'period' => ['type' => 'string', 'enum' => self::PERIODS, 'description' => 'Defaults to this_week. Current periods compare through today with the corresponding days last period. Last periods compare two full calendar periods.'],
            'from' => ['type' => 'string', 'description' => 'Custom start YYYY-MM-DD instead of period. Requires to. Compares with the preceding equal number of days.'],
            'to' => ['type' => 'string', 'description' => 'Custom end YYYY-MM-DD inclusive, through today at most.'],
            'assignee' => ['type' => 'string', 'description' => 'Optional current assignee name, me or unassigned. This is not the person who completed the task.'],
        ];
    }

    public function rules(): array
    {
        return parent::rules() + [
            'period' => ['sometimes', Rule::in(self::PERIODS), 'prohibits:from,to'],
            'from' => ['required_with:to', 'date_format:Y-m-d'],
            'to' => ['required_with:from', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:today'],
            'assignee' => ['sometimes', 'required', 'string', 'max:100'],
        ];
    }

    protected function handle(User $user, Team $team, array $input): array
    {
        $projects = $this->scopeProjects($user, $team, $input['project'] ?? null);
        $tasks = $this->reportTasks($user, $team, $projects);
        if (isset($input['assignee'])) {
            $tasks->where('assignee_id', $this->assigneeId($user, $team, $input['assignee']));
        }
        $today = CarbonImmutable::today();
        [$start, $end, $previous, $until] = $this->bounds($input, $today);
        $counts = $tasks->select('project_id')->groupBy('project_id')
            ->selectRaw('count(*) as total, count(completed_at) as done')
            ->selectRaw('count(case when completed_at is null and due_date < ? then 1 end) as overdue', [$today->toDateString()])
            ->selectRaw('count(case when completed_at is null and assignee_id is null then 1 end) as unassigned');
        foreach (['created' => 'created_at', 'completed' => 'completed_at'] as $metric => $column) {
            $counts->selectRaw("count(case when $column >= ? and $column < ? then 1 end) as $metric", [$start, $end])
                ->selectRaw("count(case when $column >= ? and $column < ? then 1 end) as previous_$metric", [$previous, $until]);
        }
        $byProject = $counts->get()->keyBy('project_id');
        $totals = array_fill_keys(['total', 'done', 'overdue', 'unassigned', 'created', 'completed', 'previous_created', 'previous_completed'], 0);
        $rows = [];
        foreach ($projects as $project) {
            $data = [];
            foreach (array_keys($totals) as $key) {
                $data[$key] = (int) $byProject->get($project->id)?->getAttribute($key);
                $totals[$key] += $data[$key];
            }
            $rows[] = ['key' => $project->key, 'name' => $project->name] + $this->summary($data);
        }

        return [
            'as_of_utc' => now()->toIso8601String(),
            'period' => [$start->toDateString(), $end->subDay()->toDateString()],
            'previous_period' => [$previous->toDateString(), $until->subDay()->toDateString()],
            'basis' => 'Current active projects and tasks, using original creation and latest completion dates. Reopened tasks lose their previous completion. Current assignee only. Not a historical snapshot.',
            'totals' => $this->summary($totals),
            'projects' => $rows,
        ];
    }

    /**
     * Half-open UTC intervals. Clamp month-to-date to the previous month's length.
     *
     * @param  array<string,mixed>  $input
     * @return array{CarbonImmutable, CarbonImmutable, CarbonImmutable, CarbonImmutable}
     */
    private function bounds(array $input, CarbonImmutable $today): array
    {
        if (isset($input['from'])) {
            $start = CarbonImmutable::parse($input['from']);
            $end = CarbonImmutable::parse($input['to'])->addDay();

            return [$start, $end, $start->subDays((int) $start->diffInDays($end)), $start];
        }
        $week = $today->startOfWeek(CarbonImmutable::MONDAY);
        $month = $today->startOfMonth();

        return match ($input['period'] ?? 'this_week') {
            'last_month' => [$month->subMonth(), $month, $month->subMonths(2), $month->subMonth()],
            'this_month' => [$month, $today->addDay(), $month->subMonth(), $today->subMonthNoOverflow()->addDay()],
            'last_week' => [$week->subWeek(), $week, $week->subWeeks(2), $week->subWeek()],
            default => [$week, $today->addDay(), $week->subWeek(), $today->subWeek()->addDay()],
        };
    }

    /**
     * @param  array<string,int>  $counts
     * @return array<string,mixed>
     */
    private function summary(array $counts): array
    {
        $previous = $counts['previous_completed'];
        $change = $counts['completed'] - $previous;

        return [
            'now' => [
                'total' => $counts['total'],
                'open' => $counts['total'] - $counts['done'],
                'done' => $counts['done'],
                'percent_done' => $counts['total'] ? round(100 * $counts['done'] / $counts['total'], 1) : null,
                'overdue' => $counts['overdue'],
                'unassigned_open' => $counts['unassigned'],
            ],
            'period' => ['created' => $counts['created'], 'completed' => $counts['completed']],
            'previous_period' => ['created' => $counts['previous_created'], 'completed' => $previous],
            'completion_change' => $change,
            'completion_change_percent' => $previous ? round(100 * $change / $previous, 1) : null,
        ];
    }
}

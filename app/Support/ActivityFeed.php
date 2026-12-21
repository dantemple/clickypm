<?php

namespace App\Support;

use App\Enums\ActivityFilter;
use App\Models\Comment;
use App\Models\Task;
use App\Models\TaskActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What has happened in some projects, newest first: comments merged with the
 * parts of the tasks' history worth telling the whole team about.
 *
 * The same change made to several tasks in one go (a bulk edit) reads as one
 * entry. Shows internal notes and untriaged requests, so it's for the team
 * and not for clients.
 *
 * A cursor names the last row already shown, as its time, kind and id:
 * "1798000000-a42". Rows from the same second are ordered history first
 * ("a"), then comments ("c"), each by newest id.
 */
class ActivityFeed
{
    public const PER_PAGE = 30;

    /** Changes further apart than this are never shown as one. */
    private const GROUP_SECONDS = 300;

    /** How many of a group's tasks are named. */
    private const NAMED_TASKS = 5;

    private const BATCH = 200;

    /** Stops a page made of one enormous group from reading without end. */
    private const MAX_BATCHES = 5;

    private const CURSOR_PATTERN = '/^(\d{1,12})-([ac])(\d{1,18})$/';

    /**
     * @param  array<int, int>  $projectIds
     * @param  array<int, ActivityFilter>  $filters  The kinds of activity to include.
     */
    public function __construct(
        private array $projectIds,
        private array $filters,
        private ?int $userId = null,
    ) {}

    /**
     * A page of entries, and the cursor for the next one if there's more.
     *
     * @return array{data: array<int, array<string, mixed>>, next: string|null}
     */
    public function page(?string $cursor = null): array
    {
        /** @var array<int, array<int, TaskActivity|Comment>> $groups */
        $groups = [];
        $more = true;
        $above = null;

        // One group past the page has to turn up before the page's last
        // group is known to be complete.
        for ($batch = 0; $more && $batch < self::MAX_BATCHES && count($groups) <= self::PER_PAGE; $batch++) {
            $rows = $this->rows($cursor, self::BATCH);
            $more = $rows->count() === self::BATCH;

            foreach ($rows as $row) {
                if ($above && $this->belongsWith($row, $above)) {
                    $groups[count($groups) - 1][] = $row;
                } else {
                    $groups[] = [$row];
                }

                $above = $row;
                $cursor = $this->cursorFor($row);
            }
        }

        if (count($groups) > self::PER_PAGE) {
            $groups = array_slice($groups, 0, self::PER_PAGE);
            $final = $groups[self::PER_PAGE - 1];
            $cursor = $this->cursorFor($final[count($final) - 1]);
            $more = true;
        }

        return [
            'data' => array_map($this->entry(...), $groups),
            'next' => $more ? $cursor : null,
        ];
    }

    /**
     * The id of the newest entry, to tell whether there's anything new.
     */
    public function newest(): ?string
    {
        $row = $this->rows(null, 1)->first();

        return $row ? $this->cursorFor($row) : null;
    }

    /**
     * The next rows of both kinds, newest first.
     *
     * @return Collection<int, TaskActivity|Comment>
     */
    private function rows(?string $cursor, int $limit): Collection
    {
        $types = array_merge(...array_map(fn (ActivityFilter $filter) => $filter->types(), $this->filters));

        $activities = $types === []
            ? []
            : $this->newestFirst(TaskActivity::query()->whereIn('type', $types), 'a', $cursor, $limit);

        $comments = in_array(ActivityFilter::Comments, $this->filters, true)
            ? $this->newestFirst(Comment::query(), 'c', $cursor, $limit)
            : [];

        return collect([...$activities, ...$comments])
            ->sort(fn (TaskActivity|Comment $a, TaskActivity|Comment $b) => [$b->created_at?->getTimestamp(), $this->kind($a), $b->id]
                <=> [$a->created_at?->getTimestamp(), $this->kind($b), $a->id])
            ->take($limit)
            ->values();
    }

    /**
     * @param  Builder<TaskActivity>|Builder<Comment>  $query
     * @return array<int, TaskActivity|Comment>
     */
    private function newestFirst(Builder $query, string $kind, ?string $cursor, int $limit): array
    {
        if ($cursor !== null && preg_match(self::CURSOR_PATTERN, $cursor, $matches)) {
            $at = now()->setTimestamp((int) $matches[1])->toDateTimeString();
            [$lastKind, $lastId] = [$matches[2], (int) $matches[3]];

            $query->where(fn (Builder $query) => $query
                ->where('created_at', '<', $at)
                ->when($kind === $lastKind, fn (Builder $query) => $query
                    ->orWhere(fn (Builder $query) => $query->where('created_at', $at)->where('id', '<', $lastId)))
                ->when($kind > $lastKind, fn (Builder $query) => $query->orWhere('created_at', $at)));
        }

        return $query
            // Tasks in the trash drop out, and come back if they're restored.
            ->whereIn('task_id', Task::query()->select('id')->whereIn('project_id', $this->projectIds))
            ->whereNotNull('created_at')
            ->when($this->userId, fn (Builder $query, int $id) => $query->where('user_id', $id))
            ->with(['user', 'task:id,project_id,number,title', 'task.project:id,name,key,color'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->all();
    }

    /**
     * Whether a row is the same change as the one just above it in the feed.
     */
    private function belongsWith(TaskActivity|Comment $row, TaskActivity|Comment $above): bool
    {
        if (! $row instanceof TaskActivity || ! $above instanceof TaskActivity) {
            return false;
        }

        return $this->change($row) === $this->change($above)
            && $above->created_at?->getTimestamp() - $row->created_at?->getTimestamp() <= self::GROUP_SECONDS;
    }

    /**
     * What makes two history rows the same change.
     *
     * @return array<int, mixed>
     */
    private function change(TaskActivity $activity): array
    {
        $data = $activity->data ?? [];

        return [
            $activity->type,
            $activity->user_id,
            $data['actor'] ?? null,
            $activity->task->project_id,
            ...match ($activity->type) {
                'status' => [$data['to']['name'] ?? null],
                'assigned', 'unassigned' => [$data['name'] ?? null],
                'due_date' => [$data['to'] ?? null],
                'created', 'requested', 'accepted', 'restored' => [],
                // Several files on one task are one entry; on several tasks they aren't.
                'attachment_added' => [$activity->task_id],
                default => [$activity->id],
            },
        ];
    }

    /**
     * @param  array<int, TaskActivity|Comment>  $rows
     * @return array<string, mixed>
     */
    private function entry(array $rows): array
    {
        $first = $rows[0];
        $tasks = collect($rows)->map(fn (TaskActivity|Comment $row) => $row->task)->unique('id');
        $data = $first instanceof TaskActivity ? ($first->data ?? []) : [];

        return [
            'id' => $this->cursorFor($first),
            'type' => $first instanceof TaskActivity ? $first->type : 'comment',
            'data' => (object) $data,
            'comment' => $first instanceof Comment ? [
                'id' => $first->id,
                'excerpt' => Str::limit(Str::squish($first->plainBody()), 200),
                'isInternal' => $first->is_internal,
            ] : null,
            'user' => $first->user?->only(['id', 'name', 'avatar']),
            'project' => $first->task->project->only(['id', 'name', 'key', 'color']),
            'tasks' => $tasks->take(self::NAMED_TASKS)->map->only(['id', 'number', 'title'])->values()->all(),
            'tasksCount' => $tasks->count(),
            'changesCount' => count($rows),
            'createdAt' => $first->created_at?->toIso8601String(),
        ];
    }

    private function cursorFor(TaskActivity|Comment $row): string
    {
        return $row->created_at?->getTimestamp().'-'.$this->kind($row).$row->id;
    }

    private function kind(TaskActivity|Comment $row): string
    {
        return $row instanceof TaskActivity ? 'a' : 'c';
    }
}

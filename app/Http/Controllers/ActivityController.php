<?php

namespace App\Http\Controllers;

use App\Enums\ActivityFilter;
use App\Enums\TeamFeature;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Support\ActivityFeed;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\ScrollMetadata;

/**
 * What the team and its clients have been doing across the workspace. For
 * the team only: it includes internal notes and hidden projects.
 */
class ActivityController extends Controller
{
    public function __invoke(Request $request, Team $current_team): Response
    {
        abort_if($request->user()->isClientOf($current_team), 403);

        $projects = $current_team->projects()->active()->get(['id', 'name', 'key', 'color']);
        $members = $current_team->members()->orderBy('name')->get();
        $kinds = array_filter(
            ActivityFilter::cases(),
            fn (ActivityFilter $kind) => $kind !== ActivityFilter::Approvals || $current_team->hasFeature(TeamFeature::Approvals),
        );

        // A stale link (a project since archived, someone who has left)
        // falls back to showing everything.
        $project = $projects->find($request->integer('project'));
        $member = $members->find($request->integer('user'));
        $kind = ActivityFilter::tryFrom($request->string('type')->value());
        $kind = in_array($kind, $kinds, true) ? $kind : null;

        $feed = new ActivityFeed(
            $project ? [$project->id] : $projects->modelKeys(),
            $kind ? [$kind] : $kinds,
            $member?->id,
        );
        $cursor = $request->string('cursor')->value() ?: null;

        return Inertia::render('activity', [
            'feed' => Inertia::scroll(
                fn () => $feed->page($cursor),
                metadata: fn (array $page) => new ScrollMetadata('cursor', null, $page['next'], $cursor ?? 1),
            ),
            'newestActivity' => fn () => $feed->newest(),
            'filters' => [
                'project' => $project?->id,
                'user' => $member?->id,
                'type' => $kind?->value,
            ],
            // Not 'projects': that name is the sidebar's shared prop.
            'projectOptions' => $projects->map(fn (Project $project) => $project->only(['id', 'name', 'key', 'color'])),
            'members' => $members->map(fn (User $member) => $member->only(['id', 'name', 'avatar'])),
            'types' => array_map(fn (ActivityFilter $kind) => ['value' => $kind->value, 'label' => $kind->label()], $kinds),
        ]);
    }
}

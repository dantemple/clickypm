<?php

namespace App\Models;

use App\Concerns\SendsLiveUpdates;
use App\Concerns\ServesStoredFile;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use RuntimeException;

/**
 * A file kept with a project rather than on one of its tasks. For the team
 * only until someone shares it with the project's clients.
 *
 * @property int $id
 * @property int $project_id
 * @property int|null $user_id
 * @property string $disk
 * @property string $path
 * @property string $name
 * @property string|null $mime_type
 * @property int $size
 * @property string|null $display_name
 * @property int|null $category_id
 * @property CarbonImmutable|null $expires_on
 * @property int|null $remind_user_id
 * @property int|null $remind_days
 * @property CarbonImmutable|null $reminded_at
 * @property string $renewal_mode
 * @property string|null $notes
 * @property string|null $link_id
 * @property CarbonImmutable|null $link_expires_at
 * @property bool $shared_with_clients
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Project $project
 * @property-read User|null $user
 */
#[Fillable(['user_id', 'disk', 'path', 'name', 'mime_type', 'size', 'shared_with_clients', 'display_name', 'category_id', 'expires_on', 'remind_user_id', 'remind_days', 'notes', 'renewal_mode'])]
class ProjectDocument extends Model
{
    use SendsLiveUpdates, ServesStoredFile;

    /** @return array{url:string,expires_at:string}|null */
    public function externalLink(): ?array
    {
        if (! $this->link_id || ! $this->link_expires_at?->isFuture()) {
            return null;
        }

        return [
            'url' => URL::temporarySignedRoute('shared.documents.download', $this->link_expires_at, ['link' => $this->link_id]),
            'expires_at' => $this->link_expires_at->toIso8601String(),
        ];
    }

    /** Includes previous runs even when the task has been deleted or moved. */
    public static function renewalForExpiry(): QueryBuilder
    {
        return DB::table('document_renewals')
            ->whereColumn('document_renewals.document_id', 'project_documents.id')
            ->whereRaw('date(document_renewals.expires_on) = date(project_documents.expires_on)');
    }

    /** @return BelongsToMany<Task, $this> */
    public function renewalTasks(): BelongsToMany
    {
        return $this->belongsToMany(Task::class, 'document_renewals', 'document_id', 'task_id')
            ->withPivot('expires_on')->orderByPivot('expires_on', 'desc');
    }

    /** @return BelongsToMany<DocumentLabel, $this> */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(DocumentLabel::class, 'document_tags', 'document_id', 'tag_id');
    }

    /**
     * Bootstrap the model and its traits.
     */
    protected static function booted(): void
    {
        static::deleted(fn (ProjectDocument $document) => Storage::disk($document->disk)->delete($document->path));
    }

    /**
     * Store an uploaded file with a project. It sits in the project's own
     * directory, so it goes when the project is deleted for good.
     */
    public static function store(Project $project, UploadedFile $file, User $user): self
    {
        $disk = config('filesystems.attachments');
        $path = $file->store(Attachment::directoryFor($project->id).'/documents', $disk);

        // Disks don't throw by default; never save a row pointing at nothing.
        throw_unless($path, RuntimeException::class, "Could not store {$file->getClientOriginalName()} on the {$disk} disk.");

        return $project->documents()->create([
            'user_id' => $user->id,
            'disk' => $disk,
            'path' => $path,
            'name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'size' => $file->getSize(),
        ]);
    }

    /**
     * Get the project the document belongs to.
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Get the person who uploaded it.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Limit to documents the given viewer may see: clients only get shared ones.
     *
     * @param  Builder<ProjectDocument>  $query
     */
    public function scopeVisibleTo(Builder $query, bool $isClient): void
    {
        $query->when($isClient, fn (Builder $query) => $query->where('shared_with_clients', true));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'shared_with_clients' => 'boolean',
            'expires_on' => 'immutable_date',
            'reminded_at' => 'immutable_datetime',
            'link_expires_at' => 'immutable_datetime',
        ];
    }

    /**
     * The project (and task) live updates for this model go to.
     *
     * @return array{0: int, 1: int|null}
     */
    public function liveUpdateTarget(): array
    {
        return [$this->project_id, null];
    }
}

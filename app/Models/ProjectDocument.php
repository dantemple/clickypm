<?php

namespace App\Models;

use App\Concerns\SendsLiveUpdates;
use App\Concerns\ServesStoredFile;
use App\Concerns\Trashable;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
 * @property int $version
 * @property CarbonImmutable|null $version_uploaded_at
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $deleted_at
 * @property bool $restricted
 * @property int|null $restricted_by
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
    use SendsLiveUpdates, ServesStoredFile, Trashable;

    // Recheck access on every request, even when the disk supports temporary URLs.
    public function usesSignedUrls(): bool
    {
        return false;
    }

    /** @return HasMany<DocumentVersion,$this> */
    public function versions(): HasMany
    {
        return $this->hasMany(DocumentVersion::class, 'document_id')->orderByDesc('version');
    }

    /** @return HasMany<DocumentEvent,$this> */
    public function events(): HasMany
    {
        return $this->hasMany(DocumentEvent::class, 'document_id')->latest('id');
    }

    public function record(string $action, ?User $actor = null): void
    {
        $this->events()->create(['user_id' => $actor->id ?? auth()->id(), 'action' => $action, 'created_at' => now()]);
    }

    /** @return BelongsToMany<User,$this> */
    public function allowedMembers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'document_members', 'document_id', 'user_id');
    }

    public function mayManageAccess(User $user, Team $team): bool
    {
        return ! $this->restricted || $user->ownsTeam($team) || $this->restricted_by === $user->id;
    }

    public function mayRead(User $user, Team $team): bool
    {
        if (! $user->belongsToTeam($team)) {
            return false;
        }
        if ($user->isClientOf($team)) {
            return ! $this->restricted && ! $this->archived_at && $this->shared_with_clients;
        }

        return ! $this->restricted || $user->ownsTeam($team) || $this->allowedMembers()->whereKey($user->id)->exists();
    }

    public function stopSharing(): void
    {
        $this->forceFill(['shared_with_clients' => false, 'link_id' => null, 'link_expires_at' => null]);
    }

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
        static::forceDeleting(function (ProjectDocument $document) {
            foreach ($document->versions()->get() as $version) {
                Storage::disk($version->disk)->delete($version->path);
            }
            Storage::disk($document->disk)->delete($document->path);
        });
    }

    /**
     * Store an uploaded file with a project. It sits in the project's own
     * directory, so it goes when the project is deleted for good.
     *
     * @return array{disk:string,path:string,name:string,mime_type:?string,size:int|false,user_id:int}
     */
    public static function fileAttributes(Project $project, UploadedFile $file, User $user): array
    {
        $disk = config('filesystems.attachments');
        $path = $file->store(Attachment::directoryFor($project->id).'/documents', $disk);

        // Disks don't throw by default; never save a row pointing at nothing.
        throw_unless($path, RuntimeException::class, "Could not store {$file->getClientOriginalName()} on the {$disk} disk.");

        return [
            'user_id' => $user->id,
            'disk' => $disk,
            'path' => $path,
            'name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'size' => $file->getSize(),
        ];
    }

    public static function store(Project $project, UploadedFile $file, User $user, bool $restricted = false): self
    {
        $attributes = self::fileAttributes($project, $file, $user);

        return DB::transaction(function () use ($project, $attributes, $user, $restricted) {
            $document = $project->documents()->make($attributes);
            $document->restricted = $restricted;
            $document->restricted_by = $restricted ? $user->id : null;
            $document->save();
            if ($restricted) {
                $document->allowedMembers()->attach($user->id);
            }
            $document->record($restricted ? 'Uploaded privately' : 'Uploaded document', $user);

            return $document;
        });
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
    public function scopeVisibleTo(Builder $query, User $user, Team $team): void
    {
        if ($user->isClientOf($team)) {
            $query->whereNull('archived_at')->where('restricted', false)->where('shared_with_clients', true);
        } elseif (! $user->ownsTeam($team)) {
            $query->where(fn (Builder $q) => $q->where('restricted', false)->orWhereHas('allowedMembers', fn (Builder $members) => $members->whereKey($user->id)));
        }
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
            'restricted' => 'boolean', 'archived_at' => 'immutable_datetime', 'version_uploaded_at' => 'immutable_datetime',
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

<?php

namespace App\Models;

use App\Concerns\SendsLiveUpdates;
use App\Concerns\ServesStoredFile;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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
 * @property bool $shared_with_clients
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Project $project
 * @property-read User|null $user
 */
#[Fillable(['user_id', 'disk', 'path', 'name', 'mime_type', 'size', 'shared_with_clients'])]
class ProjectDocument extends Model
{
    use SendsLiveUpdates, ServesStoredFile;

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

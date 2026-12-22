<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $version
 * @property string $path
 * @property string $disk
 * @property string $name
 * @property int $size
 * @property CarbonImmutable|null $uploaded_at
 * @property CarbonImmutable|null $expires_on
 * @property-read User|null $user
 */
#[Fillable(['version', 'user_id', 'disk', 'path', 'name', 'mime_type', 'size', 'expires_on', 'uploaded_at'])]
class DocumentVersion extends Model
{
    public $timestamps = false;

    /** @return BelongsTo<User,$this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['uploaded_at' => 'immutable_datetime', 'expires_on' => 'immutable_date'];
    }
}

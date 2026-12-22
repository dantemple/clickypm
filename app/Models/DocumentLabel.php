<?php

namespace App\Models;

use App\Concerns\SendsLiveUpdates;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['kind', 'name', 'color', 'icon'])]
class DocumentLabel extends Model
{
    use SendsLiveUpdates;

    /** @return array{int, null} */
    public function liveUpdateTarget(): array
    {
        return [$this->project_id, null];
    }
}

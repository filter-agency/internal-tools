<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $gid
 * @property string $asana_project_gid
 * @property string $name
 * @property string|null $search_text
 * @property bool $is_completed
 * @property string|null $parent_gid
 * @property Carbon|null $last_synced_at
 * @property AsanaProject $project
 */
class AsanaTask extends Model
{
    protected $primaryKey = 'gid';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['gid', 'asana_project_gid', 'name', 'search_text', 'is_completed', 'parent_gid', 'last_synced_at'];

    protected function casts(): array
    {
        return [
            'is_completed' => 'boolean',
            'last_synced_at' => 'datetime',
        ];
    }

    /** Built from the gid alone, so it works for entries whose task is not in the local cache. */
    public static function urlFor(string $gid): string
    {
        return 'https://app.asana.com/0/0/'.$gid.'/f';
    }

    /** @return BelongsTo<AsanaProject, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(AsanaProject::class, 'asana_project_gid', 'gid');
    }
}

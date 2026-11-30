<?php

namespace App\Models;

use App\Http\Traits\WithJwtUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Application extends Model
{
    use HasFactory;
    use Notifiable;
    use SoftDeletes;
    use Prunable;
    use WithJwtUser;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'applications';

    protected $fillable = [
        'name',
        'app_id',
        'client_id',
        'client_secret',
        'image_link',
        'description',
        'team_id',
        'user_id',
        'enabled',
    ];

    /**
     * How stale last_used_at may get before an authenticated call rewrites
     * it - so a busy integration doesn't write to its row on every request.
     */
    public const LAST_USED_RESOLUTION_MINUTES = 5;

    protected $casts = [
        'enabled' => 'boolean',
        'last_used_at' => 'datetime',
    ];

    protected $hidden = [
        'client_secret',
    ];

    /**
     * Record an authenticated API call, at most once per
     * LAST_USED_RESOLUTION_MINUTES. The staleness check is part of the
     * UPDATE, so most calls cost a no-op write and no read. It bypasses
     * Eloquent so usage doesn't move updated_at or fire model events.
     */
    public static function recordUsage(int $id): void
    {
        static::whereKey($id)
            ->where(fn ($query) => $query
                ->whereNull('last_used_at')
                ->orWhere('last_used_at', '<', now()->subMinutes(self::LAST_USED_RESOLUTION_MINUTES)))
            ->toBase()
            ->update(['last_used_at' => now()]);
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'application_has_permissions');
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The notifications that belong to the team.
     */
    public function notifications(): BelongsToMany
    {
        return $this->belongsToMany(Notification::class, 'application_has_notifications');
    }
}

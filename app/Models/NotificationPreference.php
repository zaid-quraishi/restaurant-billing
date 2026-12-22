<?php

namespace App\Models;

use App\Notifications\NotificationCategory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// One row per (user, category, channel). A missing row means "never configured", so
// the policy falls back to defaults; it does not mean disabled.
class NotificationPreference extends Model
{
    protected $fillable = ['user_id', 'category', 'channel', 'enabled', 'digest'];

    protected $casts = ['enabled' => 'boolean', 'digest' => 'boolean'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // Every stored preference for one user, keyed "category|channel" so the
    // policy can resolve a channel with one array lookup instead of a query per
    // check (a void notifies every owner, each across several channels).
    /** @return array<string, bool> */
    public static function mapFor(User $user): array
    {
        return static::query()
            ->where('user_id', $user->getKey())
            ->get()
            ->mapWithKeys(fn (self $p): array => [$p->category.'|'.$p->channel => $p->enabled])
            ->all();
    }

    // Categories this user wants summarised rather than sent one-by-one, for the
    // given outbound channel. Critical categories are excluded by the caller, not
    // here — see NotificationPolicy::isDigested().
    /** @return array<int, string> */
    public static function digestedCategories(User $user, string $channel = 'mail'): array
    {
        return static::query()
            ->where('user_id', $user->getKey())
            ->where('channel', $channel)
            ->where('enabled', true)
            ->where('digest', true)
            ->pluck('category')
            ->all();
    }

    public static function key(NotificationCategory $category, string $channel): string
    {
        return $category->value.'|'.$channel;
    }
}

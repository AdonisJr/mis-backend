<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaveRequestEvent extends Model
{
    public const ACTION_CREATE = 'create';

    public const ACTION_APPROVE = 'approve';

    public const ACTION_REJECT = 'reject';

    public const ACTION_CANCEL = 'cancel';

    public const ACTIONS = [self::ACTION_CREATE, self::ACTION_APPROVE, self::ACTION_REJECT, self::ACTION_CANCEL];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['user_id', 'action', 'from_status', 'to_status', 'payload'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
        ];
    }

    // objects, because a resource would turn an array keyed by years into a list and an empty array into []
    public function buildJsonPayload(): object
    {
        return (object) array_map(fn (mixed $value) => is_array($value) ? (object) $value : $value, $this->payload);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

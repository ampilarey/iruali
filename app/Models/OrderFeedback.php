<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The customer's 1-5 rating of a delivered order, with an optional comment.
 */
class OrderFeedback extends Model
{
    protected $table = 'order_feedback';

    protected $fillable = ['order_id', 'user_id', 'rating', 'comment'];

    protected $casts = ['rating' => 'integer'];

    /** A rating this low is told to the team as a complaint */
    public const LOW = 2;

    /**
     * The customer's rating of a delivered order, kept once (a second one changes nothing). A low one is told
     * to the team. From the feedback page or the stars on Telegram.
     */
    public static function rate(Order $order, int $rating, ?string $comment): self
    {
        $feedback = self::firstOrCreate(['order_id' => $order->id], ['user_id' => $order->user_id, 'rating' => max(1, min(5, $rating)), 'comment' => $comment]);
        if ($feedback->wasRecentlyCreated && $feedback->rating <= self::LOW) {
            \App\Support\TeamAlerts::send('complaint', 'iruali: order '.$order->order_number.' was rated '.$feedback->rating.'/5'.($feedback->comment ? ': '.mb_substr($feedback->comment, 0, 120) : '.'), route('admin.orders.show', $order));
        }

        return $feedback;
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}

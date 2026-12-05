<?php

namespace App\Services;

use App\Models\AgentLog;
use App\Models\GuestSession;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Daily question limit for the AI assistant. Enforced on the server only; the apps just show the numbers.
 *
 *   guest (per guest session)  5 questions a day   (AI_GUEST_DAILY_LIMIT)
 *   member                    30 questions a day   (AI_MEMBER_DAILY_LIMIT)
 *   admin                    100 questions a day   (AI_ADMIN_DAILY_LIMIT)
 *
 * A question counts when the assistant answered it or refused it as out of scope. A question that
 * failed because the AI service was down does not count. The day runs from midnight to midnight in
 * AI_LIMIT_TIMEZONE (default Asia/Manila).
 */
class AgentUsage
{
    public function __construct(
        private ?User $user,
        private ?GuestSession $guest,
        private ?string $ip = null,
    ) {}

    public function tier(): string
    {
        return $this->user ? ($this->user->isAdmin() ? 'admin' : 'member') : 'guest';
    }

    /** Questions allowed per day. 0 means unlimited. */
    public function limit(): int
    {
        return (int) config('elibrary.ai.'.$this->tier().'_daily_limit');
    }

    public function used(): int
    {
        return $this->todayQuery()
            ->where($this->user ? 'user_id' : 'guest_session_id', $this->user?->id ?? $this->guest?->id)
            ->count();
    }

    /** Guests only: questions asked today from this network address (all guest sessions together). */
    public function ipLimit(): int
    {
        return $this->user ? 0 : (int) config('elibrary.ai.guest_ip_daily_limit');
    }

    public function ipUsed(): int
    {
        return $this->ip
            ? $this->todayQuery()->where('is_guest', true)->where('ip', $this->ip)->count()
            : 0;
    }

    public function exceeded(): bool
    {
        $limit = $this->limit();
        if ($limit > 0 && $this->used() >= $limit) {
            return true;
        }

        return $this->ipExceeded();
    }

    public function ipExceeded(): bool
    {
        $ipLimit = $this->ipLimit();

        return $ipLimit > 0 && $this->ipUsed() >= $ipLimit;
    }

    /** True when this request pushed the person over the limit (used right after reserving a slot). */
    public function overLimit(): bool
    {
        $limit = $this->limit();
        $ipLimit = $this->ipLimit();

        return ($limit > 0 && $this->used() > $limit) || ($ipLimit > 0 && $this->ipUsed() > $ipLimit);
    }

    /** @return array{tier: string, limit: int, used: int, remaining: int|null, resets_at: string} */
    public function status(): array
    {
        $limit = $this->limit();
        $used = $this->used();

        return [
            'tier'      => $this->tier(),
            'limit'     => $limit,                                   // 0 = unlimited
            'used'      => $used,
            'remaining' => $limit > 0 ? max(0, $limit - $used) : null,
            'resets_at' => $this->resetsAt()->toIso8601String(),
        ];
    }

    public function resetsAt(): CarbonInterface
    {
        return $this->dayStart()->addDay();
    }

    public function secondsUntilReset(): int
    {
        return max(1, (int) now()->diffInSeconds($this->resetsAt(), false));
    }

    /** Message for the person who hit the limit. */
    public function limitMessage(): string
    {
        if ($this->ipExceeded() && ! ($this->limit() > 0 && $this->used() >= $this->limit())) {
            return 'Too many guest questions were asked from this network today. Log in to keep using the assistant, or try again tomorrow.';
        }

        $limit = $this->limit();

        return match ($this->tier()) {
            'guest' => "You have used all {$limit} free assistant questions for today. Log in to get "
                .config('elibrary.ai.member_daily_limit').' questions a day, or come back tomorrow.',
            default => "You have reached today's limit of {$limit} assistant questions. It resets at midnight ("
                .config('elibrary.ai.timezone').').',
        };
    }

    /** Start of today in the limit timezone, converted to the app timezone (how created_at is stored). */
    private function dayStart(): Carbon
    {
        return Carbon::now(config('elibrary.ai.timezone'))->startOfDay();
    }

    private function todayQuery()
    {
        return AgentLog::query()
            ->where('failed', false)
            ->where('created_at', '>=', $this->dayStart()->setTimezone(config('app.timezone')));
    }
}

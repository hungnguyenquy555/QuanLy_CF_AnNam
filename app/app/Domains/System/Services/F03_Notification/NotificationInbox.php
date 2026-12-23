<?php

namespace App\Domains\System\Services\F03_Notification;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The notifications of one person (SRS F03.16): nobody sees or marks those of someone else.
 */
final class NotificationInbox
{
    private const COLORS = ['info' => 'primary', 'success' => 'success', 'warning' => 'warning', 'danger' => 'danger'];

    public function unreadCount(int $userId): int
    {
        return $this->of($userId)->whereNull('read_at')->count();
    }

    /**
     * @return Collection<int, object>
     */
    public function latest(int $userId, int $limit): Collection
    {
        return $this->newestFirst($userId)->limit($limit)->get()->map(fn (object $row): object => $this->present($row));
    }

    /**
     * @return LengthAwarePaginator<int, object>
     */
    public function page(int $userId, bool $onlyUnread, int $perPage = 30): LengthAwarePaginator
    {
        return $this->newestFirst($userId)->when($onlyUnread, fn (Builder $query) => $query->whereNull('read_at'))
            ->paginate($perPage)->withQueryString()->through(fn (object $row): object => $this->present($row));
    }

    /**
     * Mark one as read and say which page it leads to, or null when it leads nowhere.
     */
    public function open(int $userId, int $id): ?string
    {
        $row = $this->of($userId)->where('id', $id)->first();
        abort_unless($row !== null, 404, 'Không tìm thấy thông báo.');
        $this->of($userId)->where('id', $id)->whereNull('read_at')->update(['read_at' => now(), 'updated_at' => now()]);

        return self::pageInThisWeb($row->link);
    }

    public function markAllRead(int $userId): int
    {
        return $this->of($userId)->whereNull('read_at')->update(['read_at' => now(), 'updated_at' => now()]);
    }

    /**
     * A message from a person, one copy for each reader so that one person reading it does not mark it for the others.
     *
     * @param  list<int>  $userIds
     */
    public function send(array $userIds, string $title, string $message, string $level = 'info', ?string $link = null): void
    {
        $now = now();
        DB::table('system_notifications')->insert(array_map(fn (int $userId): array => [
            'user_id' => $userId, 'title' => $title, 'message' => $message, 'level' => $level, 'link' => self::pageInThisWeb($link),
            'created_at' => $now, 'updated_at' => $now,
        ], $userIds));
    }

    /**
     * The latest messages people sent, with how many of the readers opened each.
     *
     * @return Collection<int, object>
     */
    public function sentMessages(int $limit = 20): Collection
    {
        return DB::table('system_notifications')->whereNull('event')->groupBy('title', 'message', 'created_at')
            ->selectRaw('title, message, created_at, COUNT(*) as readers, COUNT(read_at) as opened')
            ->orderByRaw('MAX(id) DESC')->limit($limit)->get();
    }

    /**
     * The address inside this web a link points at. Links to other sites are not followed, so a notification can never
     * send someone away from the shop's web.
     */
    public static function pageInThisWeb(?string $link): ?string
    {
        $parts = parse_url(trim((string) $link));
        if ($parts === false || ! str_starts_with($parts['path'] ?? '', '/') || str_contains((string) $link, '\\')) {
            return null;
        }
        $ownHosts = [request()->getHost(), parse_url((string) config('app.url'), PHP_URL_HOST)];
        if (isset($parts['host']) && ! in_array($parts['host'], $ownHosts, true)) {
            return null;
        }

        return $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '').(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
    }

    private function of(int $userId): Builder
    {
        return DB::table('system_notifications')->where('user_id', $userId);
    }

    private function newestFirst(int $userId): Builder
    {
        return $this->of($userId)->orderByDesc('created_at')->orderByDesc('id');
    }

    private function present(object $row): object
    {
        $at = Carbon::parse($row->created_at);
        $color = self::COLORS[$row->level] ?? self::COLORS['info'];

        return (object) [
            'id' => (int) $row->id,
            'title' => $row->title,
            'message' => $row->message,
            'kind' => NotificationTypes::label($row->event),
            'icon' => NotificationTypes::icon($row->event),
            'color' => $color,
            'when' => $at->isToday() ? $at->diffForHumans() : $at->format('H:i d/m/Y'),
            'day' => match (true) {
                $at->isToday() => 'Hôm nay',
                $at->isYesterday() => 'Hôm qua',
                default => $at->format('d/m/Y'),
            },
            'is_unread' => $row->read_at === null,
            'is_resolved' => $row->resolved_at !== null,
        ];
    }
}

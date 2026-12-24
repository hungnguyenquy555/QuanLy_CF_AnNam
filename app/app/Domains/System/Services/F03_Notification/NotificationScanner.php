<?php

namespace App\Domains\System\Services\F03_Notification;

use App\Support\DailyWarning;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Turns what is going on in the shop into notifications (SRS F03).
 *
 * It looks at the shop's own records instead of being called by every screen: whoever made the change and however the
 * web was reached, one notification appears, nothing is lost while a phone was offline, and a notification closes by
 * itself once somebody has dealt with its cause.
 */
final class NotificationScanner
{
    private const LIVE_SECONDS = 10;

    private const UPKEEP_SECONDS = 600;

    private const KEEP_DAYS = 90;

    public function __construct(
        private readonly ServiceNotices $service,
        private readonly OfficeNotices $office,
        private readonly UpkeepNotices $upkeep,
    ) {}

    /**
     * Look again if the last look was a while ago. Called by every open page and by the scheduler, so a busy shop does
     * not look more often than an idle one.
     */
    public function scanIfDue(): void
    {
        if (Cache::add('notifications.live-scan', true, self::LIVE_SECONDS)) {
            $this->scanLive();
        }
        if (Cache::add('notifications.upkeep-scan', true, self::UPKEEP_SECONDS)) {
            $this->scanUpkeep();
        }
    }

    /**
     * What changes by the minute.
     */
    public function scanLive(): void
    {
        $audience = NotificationAudience::current();
        foreach ([...$this->service->happened(), ...$this->office->happened()] as $source => $list) {
            $this->onItsOwn($source, fn () => $this->tell($list(), $audience));
        }
        $this->keepSourcesOpen([...$this->service->open(), ...$this->office->open()], $audience);
    }

    /**
     * What changes by the day, and clearing away old notifications.
     */
    public function scanUpkeep(): void
    {
        $this->keepSourcesOpen($this->upkeep->open(), NotificationAudience::current());
        DB::table('system_notifications')->whereNotNull('event')->whereNotNull('read_at')->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
    }

    /**
     * @param  array<string, array{0: list<string>, 1: Closure(): list<Notice>}>  $sources
     */
    private function keepSourcesOpen(array $sources, NotificationAudience $audience): void
    {
        foreach ($sources as $source => [$kinds, $list]) {
            $this->onItsOwn($source, fn () => $this->keepOpen($kinds, $list(), $audience));
        }
    }

    /**
     * Read and tell one source. If it fails it is skipped whole, so what it told earlier stays open: an empty list
     * would close that as dealt with.
     */
    private function onItsOwn(string $source, Closure $work): void
    {
        try {
            $work();
        } catch (Throwable $exception) {
            DailyWarning::write('f03:source:'.$source, 'Không báo được nguồn thông báo "'.$source.'"', $exception, ['source' => $source]);
        }
    }

    /**
     * Tell each person once.
     *
     * @param  list<Notice>  $notices
     */
    private function tell(array $notices, NotificationAudience $audience): void
    {
        $rows = [];
        foreach ($notices as $notice) {
            foreach ($audience->linksFor($notice) as $userId => $link) {
                $rows[] = $this->row($notice, $userId, $link);
            }
        }
        $this->insert($rows);
    }

    /**
     * Bring the notifications of these kinds in line with what is waiting now: add what is new, update lists that
     * changed and close what has been dealt with.
     *
     * @param  list<string>  $events
     * @param  list<Notice>  $notices
     */
    private function keepOpen(array $events, array $notices, NotificationAudience $audience): void
    {
        $known = DB::table('system_notifications')->whereIn('event', $events)->whereNull('resolved_at')->whereNotNull('event_key')
            ->get(['id', 'user_id', 'event_key', 'title', 'message', 'subjects'])
            ->keyBy(fn (object $row): string => $row->user_id.'|'.$row->event_key);
        $rows = [];
        $outgrown = [];
        foreach ($notices as $notice) {
            foreach ($audience->linksFor($notice) as $userId => $link) {
                $row = $known->pull($userId.'|'.$notice->key);
                if ($row !== null && array_diff($notice->items, json_decode((string) $row->subjects, true) ?? []) === []) {
                    $this->reword($row, $notice);

                    continue;
                }
                if ($row !== null) {
                    $outgrown[] = $row->id;
                }
                $rows[] = $this->row($notice, $userId, $link);
            }
        }
        if ($rows === [] && $known->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($known, $outgrown, $rows): void {
            DB::table('system_notifications')->whereIntegerInRaw('id', $outgrown)->delete();
            $this->insert($rows);
            $dealtWith = $known->pluck('id');
            DB::table('system_notifications')->whereIntegerInRaw('id', $dealtWith)->whereNull('read_at')->update(['read_at' => now()]);
            DB::table('system_notifications')->whereIntegerInRaw('id', $dealtWith)->update(['event_key' => null, 'resolved_at' => now(), 'updated_at' => now()]);
        }, 3);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Notice $notice, int $userId, string $link): array
    {
        return [
            'user_id' => $userId, 'event' => $notice->event, 'event_key' => $notice->key,
            'title' => mb_substr($notice->title, 0, 160), 'message' => mb_substr($notice->message, 0, 500), 'level' => $notice->level,
            'link' => $link, 'subjects' => $this->subjects($notice), 'created_at' => $notice->at ?? now(), 'updated_at' => now(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function insert(array $rows): void
    {
        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table('system_notifications')->insertOrIgnore($chunk);
        }
    }

    /**
     * The same thing worded anew, such as a list that got shorter: change the text without calling for attention.
     */
    private function reword(object $row, Notice $notice): void
    {
        $title = mb_substr($notice->title, 0, 160);
        $message = mb_substr($notice->message, 0, 500);
        if ($row->title !== $title || $row->message !== $message) {
            DB::table('system_notifications')->where('id', $row->id)->update([
                'title' => $title, 'message' => $message, 'subjects' => $this->subjects($notice), 'updated_at' => now(),
            ]);
        }
    }

    private function subjects(Notice $notice): ?string
    {
        return $notice->items !== [] ? json_encode($notice->items) : null;
    }
}

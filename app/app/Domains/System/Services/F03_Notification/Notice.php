<?php

namespace App\Domains\System\Services\F03_Notification;

use Closure;

/**
 * One thing people should hear about: what it says, who it is for and the page it leads each of them to.
 */
final readonly class Notice
{
    /**
     * @param  string  $key  names the thing itself, so nobody hears about it twice
     * @param  Closure(NotificationRecipient): ?string  $link  the page for one person; null when it is no concern of theirs
     * @param  list<int>|null  $people  the exact people, instead of the roles chosen for this kind
     * @param  int|null  $doneBy  the person who did it and need not be told
     * @param  list<int|string>  $items  the things it lists: when a new one joins, it counts as unread again
     */
    public function __construct(
        public string $event,
        public string $key,
        public string $title,
        public string $message,
        public Closure $link,
        public string $level = 'info',
        public ?string $at = null,
        public ?array $people = null,
        public ?int $doneBy = null,
        public ?int $branchId = null,
        public array $items = [],
    ) {}
}

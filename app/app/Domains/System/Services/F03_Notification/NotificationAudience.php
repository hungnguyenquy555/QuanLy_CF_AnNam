<?php

namespace App\Domains\System\Services\F03_Notification;

/**
 * Who hears about something, and the page it leads each of them to, as the staff and the owner's choices are right now.
 */
final readonly class NotificationAudience
{
    /**
     * @param  list<NotificationRecipient>  $people
     * @param  array<string, list<string>>  $roles
     */
    private function __construct(private array $people, private array $roles) {}

    public static function current(): self
    {
        return new self(NotificationRecipient::active(), NotificationTypes::recipients());
    }

    /**
     * Nobody is told about what they did themselves, about another branch, or about a page they cannot open.
     *
     * @return array<int, string> the page for each person's id
     */
    public function linksFor(Notice $notice): array
    {
        $links = [];
        foreach ($this->people as $person) {
            $isMeant = $notice->people !== null ? in_array($person->id, $notice->people, true) : $person->is(...($this->roles[$notice->event] ?? []));
            $isElsewhere = $notice->branchId !== null && $person->branchId !== null && $notice->branchId !== $person->branchId && ! $person->is('owner');
            if (! $isMeant || $isElsewhere || $person->id === $notice->doneBy) {
                continue;
            }
            $link = ($notice->link)($person);
            if ($link !== null) {
                $links[$person->id] = $link;
            }
        }

        return $links;
    }
}

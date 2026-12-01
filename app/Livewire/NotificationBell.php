<?php

namespace App\Livewire;

use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

class NotificationBell extends Component
{
    /** Set when the bell is first opened (dot-ui's `dot:menu-open`): until then a page carries only the unread count. */
    public bool $loaded = false;

    #[Computed]
    public function notifications(): Collection
    {
        return auth()->user()->notifications()->latest()->limit(10)->get();
    }

    #[Computed]
    public function unreadCount(): int
    {
        return auth()->user()->unreadNotifications()->count();
    }

    public function load(): void
    {
        $this->loaded = true;
    }

    /**
     * EA-5 (E-02): opening a notice marks it read and goes to what it is about. Only a link inside Dot.HR is followed
     * (every notice stores one; anything else stays on the page).
     */
    public function open(string $notificationId)
    {
        $notification = auth()->user()->notifications()->where('id', $notificationId)->first();
        $notification?->markAsRead();
        unset($this->notifications, $this->unreadCount);

        $url = self::safeUrl($notification?->data['url'] ?? null);

        return $url !== null ? $this->redirect($url) : null;
    }

    public function markAsRead(string $notificationId): void
    {
        auth()->user()->notifications()->where('id', $notificationId)->first()?->markAsRead();
        unset($this->notifications, $this->unreadCount);
    }

    /** A same-site URL, or null. */
    public static function safeUrl(mixed $url): ?string
    {
        if (! is_string($url) || $url === '') {
            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);

        // EA-9 (NEW-7): a path must start with exactly one slash; "//host" and "/\\host" are other sites to a browser.
        return $host === null ? (preg_match('#^/(?![/\\\\])#', $url) === 1 && ! str_contains($url, '\\') ? $url : null)
            : ($host === parse_url((string) config('app.url'), PHP_URL_HOST) || $host === request()->getHost() ? $url : null);
    }

    // EA-5 (F-14): no event listener here: a future "refresh" event must never mark everything read.
    public function markAllAsRead(): void
    {
        auth()->user()->unreadNotifications->markAsRead();
        unset($this->notifications, $this->unreadCount);
    }

    public function render()
    {
        return view('livewire.notification-bell');
    }
}

<?php

namespace App\Services\Library;

use App\Models\ActivityLog;
use App\Models\Library\Book;
use App\Models\Library\BookCopy;
use App\Models\Library\Hold;
use App\Models\Library\LibraryMember;
use App\Services\Library\Koha\KohaBridge;
use App\Services\Library\Koha\KohaClient;
use App\Services\Library\Koha\KohaSettings;
use App\Services\Notify;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reservations. A hold on a book with a free copy sets that copy aside at once; otherwise
 * the reader joins the queue and the next returned copy is set aside for the first in line.
 * A set-aside copy waits `hold_hours`, then goes to the next reader (or back on the shelf).
 */
class HoldService
{
    public function __construct(private LibraryRules $rules, private LibraryNotifier $notifier) {}

    public function place(LibraryMember $member, Book $book): Hold
    {
        if (KohaSettings::enabled()) {
            return $this->placeInKoha($member, $book);
        }

        return DB::transaction(function () use ($member, $book) {
            $fail = fn (string $m) => throw ValidationException::withMessages(['code' => $m]);
            $book->reference_only && $fail(__('This book is for reading inside the library only.'));
            ! $member->active && $fail(__('The reader account is suspended.'));
            Hold::open()->where('book_id', $book->id)->where('member_id', $member->id)->exists() && $fail(__('You already have a hold on this book.'));
            $member->activeLoans()->whereHas('copy', fn ($c) => $c->where('book_id', $book->id))->exists() && $fail(__('This book is on loan to you.'));
            $book->copies()->count() === 0 && $fail(__('There are no copies of this book.'));

            $hold = Hold::create(['book_id' => $book->id, 'member_id' => $member->id, 'status' => Hold::WAITING]);

            $free = $book->copies()->where('status', BookCopy::AVAILABLE)->lockForUpdate()->first();
            if ($free) {
                $this->setAside($hold, $free);
            }

            ActivityLog::record('library.hold', __(':name placed a hold on ":title"', ['name' => $member->name, 'title' => $book->title]));
            Notify::to(Notify::libraryStaff(), 'library', 'hold_placed', __('New hold: «:title»', ['title' => $book->title]),
                ($free ? __('Reader: :name. An available copy was set aside.', ['name' => $member->name]) : __('Reader: :name. Waiting for a copy.', ['name' => $member->name])), route('library.manage.counter', [], false), $member->user);

            return $hold->fresh();
        });
    }

    /** «الخيار ب»: Koha takes the hold (its queue, its rules); it is mirrored here. */
    protected function placeInKoha(LibraryMember $member, Book $book): Hold
    {
        $fail = fn (string $m) => throw ValidationException::withMessages(['code' => $m]);
        ! $member->active && $fail(__('The reader account is suspended.'));
        Hold::open()->where('book_id', $book->id)->where('member_id', $member->id)->exists() && $fail(__('You already have a hold on this book.'));
        $h = app(KohaBridge::class)->placeHold($member, $book);
        $ready = ($h['status'] ?? null) === 'W';
        $hold = Hold::create([
            'book_id' => $book->id,
            'member_id' => $member->id,
            'status' => $ready ? Hold::READY : Hold::WAITING,
            'ready_at' => $ready ? now() : null,
            'expires_at' => $ready && ! empty($h['expiration_date']) ? KohaClient::date($h['expiration_date']) : null,
            'koha_hold_id' => $h['hold_id'] ?? null,
        ]);
        ActivityLog::record('library.hold', __(':name placed a hold on ":title" (Koha)', ['name' => $member->name, 'title' => $book->title]));
        Notify::to(Notify::libraryStaff(), 'library', 'hold_placed', __('New hold: «:title»', ['title' => $book->title]),
            __('Reader: :name. The hold was recorded in Koha.', ['name' => $member->name]), route('library.manage.counter', [], false), $member->user);

        return $hold;
    }

    public function cancel(Hold $hold): void
    {
        if (KohaSettings::enabled()) {
            app(KohaBridge::class)->cancelHold($hold);
            $hold->update(['status' => Hold::CANCELLED]);
            if ($hold->copy?->status === BookCopy::ON_HOLD) {
                $hold->copy->update(['status' => BookCopy::AVAILABLE]); // Koha passes it on; the next sync shows to whom
            }

            return;
        }
        DB::transaction(function () use ($hold) {
            $copy = $hold->status === Hold::READY ? $hold->copy : null;
            $hold->update(['status' => Hold::CANCELLED]);
            if ($copy) {
                $copy->update(['status' => $this->nextFor($copy)]);
            }
        });
    }

    /** Called when a copy comes back: returns the status the copy should take. */
    public function nextFor(BookCopy $copy): string
    {
        $next = Hold::where('book_id', $copy->book_id)->where('status', Hold::WAITING)->orderBy('id')->first();
        if (! $next) {
            return BookCopy::AVAILABLE;
        }

        $this->setAside($next, $copy);

        return BookCopy::ON_HOLD;
    }

    /** Ready holds whose time ran out pass the copy to the next reader. */
    public function expireOverdue(): int
    {
        if (KohaSettings::enabled()) {
            return 0; // Koha expires its own holds
        }
        $count = 0;
        Hold::where('status', Hold::READY)->where('expires_at', '<', now())->with('copy', 'member', 'book')->each(function (Hold $hold) use (&$count) {
            $hold->update(['status' => Hold::EXPIRED]);
            $this->notifier->notify($hold->member, 'hold_expired', __('Your hold expired'),
                __('The pickup time for ":title" ended before it was collected, so the hold was cancelled.', ['title' => $hold->book?->title]));
            if ($hold->copy && $hold->copy->status === BookCopy::ON_HOLD) {
                $hold->copy->update(['status' => $this->nextFor($hold->copy)]);
            }
            $count++;
        });

        return $count;
    }

    private function setAside(Hold $hold, BookCopy $copy): void
    {
        $hours = $this->rules->general('hold_hours');
        $hold->update(['copy_id' => $copy->id, 'status' => Hold::READY, 'ready_at' => now(), 'expires_at' => now()->addHours($hours)]);
        $copy->update(['status' => BookCopy::ON_HOLD]);

        $hold->loadMissing('member', 'book');
        $this->notifier->notify($hold->member, 'hold_ready', __('Your held book is ready'),
            __('":title" is ready to collect at the library (copy :barcode). It is kept for :hours hours, until :until.', ['title' => $hold->book?->title, 'barcode' => $copy->barcode, 'hours' => $hours, 'until' => $hold->expires_at->timezone(\App\Support\LocalTime::zone())->format('Y-m-d H:i')]));
    }
}

<?php

namespace App\Services\Library;

use App\Models\Library\Hold;
use App\Models\Library\Loan;

/**
 * The daily reminders (run at 09:00 Baghdad): before the due date, on the day, and every
 * few days while late; plus a summary for library staff.
 */
class ReminderService
{
    public function __construct(private LibraryRules $rules, private LibraryNotifier $notifier) {}

    /** @return array{before:int, today:int, late:int} */
    public function run(): array
    {
        $today = now()->startOfDay();
        $before = $this->rules->general('remind_days_before');
        $every = max(1, $this->rules->general('remind_every_days'));
        $sent = ['before' => 0, 'today' => 0, 'late' => 0];

        Loan::active()->with('member.user', 'copy.book')->each(function (Loan $loan) use ($today, $before, $every, &$sent) {
            if (! $loan->member) {
                return;
            }
            $due = $loan->due_at->copy()->startOfDay();
            $daysLeft = (int) $today->diffInDays($due, false);
            $title = $loan->copy?->book?->title;
            $date = $loan->due_at->format('Y-m-d');
            $remindedToday = $loan->last_reminder_at && $loan->last_reminder_at->isSameDay(now());

            if ($remindedToday) {
                return;
            }

            if ($before > 0 && $daysLeft === $before) {
                $this->notifier->notify($loan->member, 'due_soon', __('Book due date reminder'),
                    __('":title" is due in :before days (:date). You can renew it from «My loans» if nobody has held it.', ['title' => $title, 'before' => $before, 'date' => $date]));
                $sent['before']++;
            } elseif ($daysLeft === 0) {
                $this->notifier->notify($loan->member, 'due_today', __('A book is due today'), __('Today is the last day to return ":title".', ['title' => $title]));
                $sent['today']++;
            } elseif ($daysLeft < 0) {
                $lastLate = $loan->last_reminder_at && $loan->last_reminder_at->gt($loan->due_at) ? $loan->last_reminder_at : null;
                if ($lastLate && $lastLate->copy()->startOfDay()->diffInDays($today) < $every) {
                    return;
                }
                $fine = $loan->currentFine();
                $this->notifier->notify($loan->member, 'overdue', __('A book is overdue'),
                    __('":title" is :days days overdue (it was due :date).', ['title' => $title, 'days' => $loan->days_overdue, 'date' => $date])
                    .($fine ? ' '.__('Fine so far: :amount.', ['amount' => \App\Support\Money::format($fine)]) : '').' '.__('Please return it to the library.'));
                $sent['late']++;
            } else {
                return;
            }

            $loan->forceFill(['last_reminder_at' => now()])->saveQuietly();
        });

        $overdue = Loan::overdue()->count();
        $ready = Hold::where('status', Hold::READY)->count();
        if ($overdue || $ready) {
            $this->notifier->staff(__('Daily library summary'),
                __('Overdue books: :overdue
Held books ready to collect: :ready
Details on the «Loans» page.', ['overdue' => $overdue, 'ready' => $ready]));
        }

        return $sent;
    }
}

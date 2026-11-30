<?php

namespace App\Services\Library;

use App\Models\ActivityLog;
use App\Models\Library\BookCopy;
use App\Models\Library\Hold;
use App\Models\Library\LibraryMember;
use App\Models\Library\Loan;
use App\Models\User;
use App\Services\Library\Koha\KohaBridge;
use App\Services\Library\Koha\KohaClient;
use App\Services\Library\Koha\KohaSettings;
use App\Services\Library\Koha\KohaSync;
use App\Services\Notify;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Lending, returning and renewing, with the checks the counter and the reader pages share. */
class LoanService
{
    public function __construct(private LibraryRules $rules) {}

    public function issue(LibraryMember $member, BookCopy $copy, User $by): Loan
    {
        if (KohaSettings::enabled()) {
            return $this->issueInKoha($member, $copy, $by);
        }

        return DB::transaction(function () use ($member, $copy, $by) {
            $copy = BookCopy::lockForUpdate()->with('book')->findOrFail($copy->id);
            $rules = $this->rules->for($member->type);

            $this->fail(! $member->active, __('The reader account is suspended.'));
            $this->fail($copy->book?->reference_only, __('This book is for reading inside the library only.'));
            $this->fail($copy->status === BookCopy::LOANED, __('This copy is on loan.'));
            $this->fail(in_array($copy->status, [BookCopy::DAMAGED, BookCopy::LOST], true), __('This copy is damaged or lost.'));
            $this->fail($copy->status === BookCopy::ON_HOLD && ! $this->holdIsFor($copy, $member), __('This copy is on hold for another reader.'));
            $this->fail($member->activeLoans()->count() >= $rules['max_loans'], __('The reader reached the limit (:max_loans books).', ['max_loans' => $rules['max_loans']]));
            $this->fail($member->activeLoans()->where('due_at', '<', now()->startOfDay())->exists(), __('The reader has overdue books that must be returned first.'));
            $fines = $member->finesDue();
            $this->fail($fines > 0, __('The reader has an unpaid fine: :amount', ['amount' => \App\Support\Money::format($fines)]));

            $loan = Loan::create([
                'copy_id' => $copy->id,
                'member_id' => $member->id,
                'issued_by' => $by->id,
                'issued_at' => now(),
                'due_at' => $this->rules->dueDate($member->type),
            ]);

            return $this->afterLoan($loan, $copy, $member);
        });
    }

    /** «الخيار ب»: Koha lends (its own rules, limits and fines); the loan is mirrored here. */
    protected function issueInKoha(LibraryMember $member, BookCopy $copy, User $by): Loan
    {
        $copy = BookCopy::with('book')->findOrFail($copy->id);
        $this->fail(! $member->active, __('The reader account is suspended.'));
        $this->fail($copy->status === BookCopy::LOANED, __('This copy is on loan.'));
        $checkout = app(KohaBridge::class)->checkout($member, $copy);

        return DB::transaction(function () use ($checkout, $member, $copy, $by) {
            $loan = Loan::create([
                'copy_id' => $copy->id,
                'member_id' => $member->id,
                'issued_by' => $by->id,
                'issued_at' => now(),
                'due_at' => isset($checkout['due_date']) ? KohaClient::date($checkout['due_date']) : $this->rules->dueDate($member->type),
                'koha_checkout_id' => $checkout['checkout_id'] ?? null,
            ]);

            return $this->afterLoan($loan, $copy, $member);
        });
    }

    private function afterLoan(Loan $loan, BookCopy $copy, LibraryMember $member): Loan
    {
        $copy->update(['status' => BookCopy::LOANED]);
        $this->afterIssue($copy, $member);

        ActivityLog::record('library.loan', __('Lent ":title" (:barcode) to :name', ['title' => $copy->book?->title, 'barcode' => $copy->barcode, 'name' => $member->name]));
        Notify::to($member->user, 'library', 'loan_issued', __('You borrowed «:title»', ['title' => $copy->book?->title]),
            __('Due date: :date', ['date' => $loan->due_at->timezone(\App\Support\LocalTime::zone())->format('Y-m-d')]), route('library.my-loans', [], false));

        return $loan->load('copy.book', 'member');
    }

    public function receive(BookCopy $copy, User $by, string $condition = 'good'): Loan
    {
        $koha = KohaSettings::enabled();
        if ($koha) {
            $this->fail(! Loan::where('copy_id', $copy->id)->whereNull('returned_at')->exists(), __('This copy is not on loan.'));
            app(KohaBridge::class)->checkin($copy); // Koha works out the fine and any hold waiting for it
        }

        $loan = DB::transaction(function () use ($copy, $by, $condition, $koha) {
            $loan = Loan::where('copy_id', $copy->id)->whereNull('returned_at')->lockForUpdate()->first();
            $this->fail(! $loan, __('This copy is not on loan.'));

            $loan->load('member');
            $now = now();
            $days = $this->rules->lateDays($loan->due_at, $now->copy()->startOfDay());
            $fine = $koha ? 0 : $days * $this->rules->for($loan->member->type)['fine_per_day'];

            $loan->update([
                'returned_at' => $now,
                'received_by' => $by->id,
                'fine_amount' => $fine,
                'return_condition' => $condition,
            ]);

            $status = $condition === 'damaged' ? BookCopy::DAMAGED : ($koha ? BookCopy::AVAILABLE : $this->statusAfterReturn($copy));
            $copy->update(['status' => $status, 'condition' => $condition === 'damaged' ? 'damaged' : $copy->condition]);

            ActivityLog::record('library.return', __('Received ":title" (:barcode) from :name', ['title' => $copy->book?->title, 'barcode' => $copy->barcode, 'name' => $loan->member->name]));
            Notify::to($loan->member->user, 'library', $fine > 0 ? 'returned_fine' : 'returned', __('«:title» received', ['title' => $copy->book?->title]),
                $fine > 0 ? __('You have a late fine: :amount', ['amount' => \App\Support\Money::format($fine)]) : __('Thank you for returning the book on time.'), route('library.my-loans', [], false));

            return $loan->fresh(['copy.book', 'member']);
        });
        if ($koha) {
            KohaSync::quietly(fn (KohaSync $sync) => $sync->copy($copy->fresh('book'))); // a hold Koha set it aside for
        }

        return $loan;
    }

    public function renew(Loan $loan): Loan
    {
        $loan->load('member', 'copy');
        if (KohaSettings::enabled() && $loan->koha_checkout_id) {
            $this->fail($loan->returned_at !== null, __('The book was already returned.'));
            $checkout = app(KohaBridge::class)->renew($loan);
            $loan->update([
                'due_at' => isset($checkout['due_date']) ? KohaClient::date($checkout['due_date']) : $loan->due_at,
                'renewals' => (int) ($checkout['renewals_count'] ?? $loan->renewals + 1),
                'last_reminder_at' => null,
            ]);

            return $this->afterRenew($loan);
        }
        $rules = $this->rules->for($loan->member->type);

        $this->fail($loan->returned_at !== null, __('The book was already returned.'));
        $this->fail($loan->is_overdue, __('An overdue book cannot be renewed; it must be returned.'));
        $this->fail($loan->renewals >= $rules['renewals'], __('The renewal limit is reached.'));
        $this->fail($this->hasWaitingHolds($loan->copy), __('This book is on hold for another reader and cannot be renewed.'));

        $loan->update([
            'due_at' => $this->rules->dueDate($loan->member->type, $loan->due_at->copy()->startOfDay()),
            'renewals' => $loan->renewals + 1,
            'last_reminder_at' => null,
        ]);

        return $this->afterRenew($loan);
    }

    private function afterRenew(Loan $loan): Loan
    {
        ActivityLog::record('library.renew', __('Renewed loan of :barcode for :name', ['barcode' => $loan->copy->barcode, 'name' => $loan->member->name]));
        Notify::to($loan->member->user, 'library', 'renewed', __('A loan was renewed'),
            __('New due date: :date', ['date' => $loan->due_at->timezone(\App\Support\LocalTime::zone())->format('Y-m-d')]), route('library.my-loans', [], false));

        return $loan;
    }

    /** A copy set aside goes only to the reader it was set aside for. */
    protected function holdIsFor(BookCopy $copy, LibraryMember $member): bool
    {
        return Hold::where('copy_id', $copy->id)->where('status', Hold::READY)->where('member_id', $member->id)->exists();
    }

    /** Someone is waiting for this book: renewing would keep them waiting. */
    protected function hasWaitingHolds(BookCopy $copy): bool
    {
        return Hold::where('book_id', $copy->book_id)->where('status', Hold::WAITING)->exists();
    }

    protected function statusAfterReturn(BookCopy $copy): string
    {
        return app(HoldService::class)->nextFor($copy);
    }

    /** Lending closes the reader's hold on that book. */
    protected function afterIssue(BookCopy $copy, LibraryMember $member): void
    {
        Hold::open()->where('book_id', $copy->book_id)->where('member_id', $member->id)
            ->update(['status' => Hold::FULFILLED, 'copy_id' => $copy->id]);
    }

    private function fail(bool $condition, string $message): void
    {
        if ($condition) {
            throw ValidationException::withMessages(['code' => $message]);
        }
    }
}

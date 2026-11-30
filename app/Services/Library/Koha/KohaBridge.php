<?php

namespace App\Services\Library\Koha;

use App\Models\Library\Book;
use App\Models\Library\BookCopy;
use App\Models\Library\Hold;
use App\Models\Library\LibraryMember;
use App\Models\Library\Loan;
use App\Services\Library\Marc\MarcMapper;
use App\Services\Library\Marc\MarcReader;
use App\Services\Library\Marc\MarcWriter;
use Illuminate\Validation\ValidationException;

/**
 * «الخيار ب»: lending, returns, renewals and holds are done in Koha, through its API.
 * FileNest asks Koha, and records the answer locally only once Koha has agreed.
 */
class KohaBridge
{
    /** What Koha's circulation checks mean, for the desk. */
    private const REASONS = [
        'DEBT' => 'The reader has debts in Koha',
        'DEBT_GUARANTEE' => 'The reader guarantor has debts in Koha',
        'GNA' => 'The reader address is wrong in Koha',
        'CARD_LOST' => 'The reader card is recorded as lost',
        'EXPIRED' => 'The reader membership has expired',
        'DEBARRED' => 'The reader is barred from borrowing',
        'USERBLOCKEDOVERDUE' => 'The reader is blocked for overdue books',
        'USERBLOCKEDNOENDDATE' => 'The reader is blocked',
        'TOO_MANY' => 'The reader reached the loan limit',
        'PATRON_CANT' => 'The reader category cannot borrow this item type',
        'NOT_FOR_LOAN' => 'This copy is not for loan',
        'NOT_FOR_LOAN_FORCING' => 'This copy is not for loan',
        'WTHDRAWN' => 'This copy is withdrawn',
        'ITEM_LOST' => 'This copy is recorded as lost',
        'RESTRICTED' => 'This copy is restricted',
        'AGE_RESTRICTION' => 'This copy has an age restriction',
        'RESERVED' => 'This book is on hold for another reader',
        'RESERVE_WAITING' => 'This copy is waiting for another reader who held it',
        'TRANSFERRED' => 'This copy is in transit to another branch',
        'ISSUED_TO_ANOTHER' => 'This copy is on loan to another reader',
        'BIBLIO_ALREADY_ISSUED' => 'The reader already has a copy of this book',
        'RENEW_ISSUE' => 'This copy is already on loan to this reader',
        'UNKNOWN_BARCODE' => 'The barcode is unknown in Koha',
        'ADDITIONAL_MATERIALS' => 'The copy has accompanying materials to check',
        'NO_MORE_RENEWALS' => 'The renewal limit is reached',
        'too_many' => 'The renewal limit is reached',
        'on_reserve' => 'This book is on hold for another reader and cannot be renewed',
        'too_soon' => 'It is too soon to renew',
        'overdue' => 'An overdue book cannot be renewed',
        'restriction' => 'The reader is blocked',
        'debt_limit' => 'The reader is over the debt limit',
        'hold_limit' => 'The reader reached the hold limit',
        'expired' => 'The reader membership has expired',
        'card_lost' => 'The reader card is recorded as lost',
        'restricted' => 'The reader is blocked',
        'bad_address' => 'The reader address is wrong in Koha',
    ];

    public function __construct(private KohaClient $koha) {}

    public function checkout(LibraryMember $member, BookCopy $copy): array
    {
        $patron = $this->patronId($member);
        $item = $this->itemId($copy);

        $check = $this->call(fn () => $this->koha->get('/checkouts/availability', ['patron_id' => $patron, 'item_id' => $item]));
        if ($reasons = array_keys(array_filter((array) ($check['blockers'] ?? [])))) {
            $this->fail(__('Koha refused the loan: :why', ['why' => $this->explain($reasons)]));
        }
        if ($reasons = array_keys(array_filter((array) ($check['confirms'] ?? [])))) {
            $this->fail(__('Koha asks for confirmation before the loan (:why). Finish this loan in Koha.', ['why' => $this->explain($reasons)]));
        }

        $body = ['patron_id' => $patron, 'item_id' => $item];
        if (KohaSettings::library() !== '') {
            $body['library_id'] = KohaSettings::library();
        }

        return $this->call(fn () => $this->koha->post('/checkouts', $body, array_filter(['confirmation' => $check['confirmation_token'] ?? null])));
    }

    /** The return. Koha versions without the check-in route are told to return in Koha. */
    public function checkin(BookCopy $copy): array
    {
        if (! KohaSettings::can('/checkins')) {
            $this->fail(__('Your Koha version does not allow returns through the API. Return the book in Koha; it shows here within minutes.'));
        }
        $body = ['external_id' => $copy->barcode];
        if (KohaSettings::library() !== '') {
            $body['library_id'] = KohaSettings::library();
        }
        try {
            return $this->koha->post('/checkins', $body);
        } catch (KohaError $e) {
            // Accompanying materials: the librarian has the copy in hand, so it is confirmed.
            if ($e->status === 412 && ($token = $e->data['confirmation_token'] ?? null)) {
                return $this->call(fn () => $this->koha->post('/checkins', $body, ['confirmation' => $token]));
            }
            if ($e->status === 403) {
                $why = $this->explain(array_keys(array_filter((array) ($e->data['blockers'] ?? []))));
                $this->fail(__('Koha refused the return: :why', ['why' => $why ?: $e->getMessage()]));
            }
            $this->fail('Koha: '.$e->getMessage());
        }
    }

    public function renew(Loan $loan): array
    {
        $id = $loan->koha_checkout_id ?: $this->fail(__('This loan is not recorded in Koha.'));
        $check = $this->call(fn () => $this->koha->get("/checkouts/{$id}/allows_renewal"));
        if (isset($check['allows_renewal']) && ! $check['allows_renewal']) {
            $this->fail(__('Koha refused the renewal: :why', ['why' => $this->explain([(string) ($check['error'] ?? '')])]));
        }
        $this->call(fn () => $this->koha->post("/checkouts/{$id}/renewal"));

        return $this->call(fn () => $this->koha->get("/checkouts/{$id}"));
    }

    public function placeHold(LibraryMember $member, Book $book): array
    {
        $body = [
            'patron_id' => $this->patronId($member),
            'biblio_id' => $this->biblioId($book),
            'pickup_library_id' => KohaSettings::library() ?: $this->fail(__('Set the library (branch) code in the Koha settings.')),
        ];

        return $this->call(fn () => $this->koha->post('/holds', $body));
    }

    public function cancelHold(Hold $hold): void
    {
        if ($hold->koha_hold_id) {
            try {
                $this->koha->delete("/holds/{$hold->koha_hold_id}");
            } catch (KohaError $e) {
                if ($e->status !== 404) { // already gone in Koha
                    $this->fail('Koha: '.$e->getMessage());
                }
            }
        }
    }

    /** The reader's Koha patron id, looked up once by card number (or e-mail), or added if allowed. */
    public function patronId(LibraryMember $member): int
    {
        if ($id = $this->findPatron($member)) {
            return $id;
        }
        $byEmail = KohaSettings::get('koha_match') === 'email';
        $value = $byEmail ? ($member->email ?: $member->user?->email) : $member->card_number;
        if (KohaSettings::get('koha_create_patrons') !== '1') {
            $this->fail($byEmail
                ? __('The reader «:name» is not registered in Koha (email :value). Register them in Koha first.', ['name' => $member->name, 'value' => $value])
                : __('The reader «:name» is not registered in Koha (card number :value). Register them in Koha first.', ['name' => $member->name, 'value' => $value]));
        }
        $patron = $this->call(fn () => $this->koha->post('/patrons', array_filter([
            'surname' => $member->name,
            'cardnumber' => $member->card_number,
            'email' => $member->email ?: $member->user?->email,
            'phone' => $member->phone,
            'library_id' => KohaSettings::library() ?: $this->fail(__('Set the library (branch) code in the Koha settings.')),
            'category_id' => KohaSettings::categories()[$member->type] ?? 'ST',
        ])));
        $member->forceFill(['koha_patron_id' => $patron['patron_id']])->saveQuietly();

        return (int) $patron['patron_id'];
    }

    /** The reader's Koha patron, found (never added) by card number or e-mail, and remembered. */
    public function findPatron(LibraryMember $member): ?int
    {
        if ($member->koha_patron_id) {
            return $member->koha_patron_id;
        }
        $byEmail = KohaSettings::get('koha_match') === 'email';
        $value = $byEmail ? ($member->email ?: $member->user?->email) : $member->card_number;
        if (! $value || str_starts_with($value, 'tmp-')) {
            return null;
        }
        $found = $this->call(fn () => $this->koha->get('/patrons', ['q' => KohaClient::q([$byEmail ? 'email' : 'cardnumber' => $value])]));
        if (! $found) {
            return null;
        }
        $member->forceFill(['koha_patron_id' => $found[0]['patron_id']])->saveQuietly();

        return (int) $found[0]['patron_id'];
    }

    /** The copy's Koha item id, found by barcode; a copy Koha has not seen is sent to it first. */
    public function itemId(BookCopy $copy): int
    {
        if ($copy->koha_item_id) {
            return $copy->koha_item_id;
        }
        $found = $this->call(fn () => $this->koha->get('/items', ['q' => KohaClient::q(['external_id' => $copy->barcode])]));
        if ($found) {
            $copy->forceFill(['koha_item_id' => $found[0]['item_id']])->saveQuietly();
            if (! $copy->book->koha_biblio_id && ! empty($found[0]['biblio_id'])) {
                $copy->book->forceFill(['koha_biblio_id' => $found[0]['biblio_id']])->saveQuietly();
            }

            return (int) $found[0]['item_id'];
        }
        if (! KohaSettings::push()) {
            $this->fail(__('Copy :barcode is not in Koha.', ['barcode' => $copy->barcode]));
        }
        $this->pushBook($copy->book);

        return (int) ($copy->fresh()->koha_item_id ?: $this->fail(__('Could not add copy :barcode to Koha.', ['barcode' => $copy->barcode])));
    }

    public function biblioId(Book $book): int
    {
        if ($book->koha_biblio_id) {
            return $book->koha_biblio_id;
        }
        if (! KohaSettings::push()) {
            $this->fail(__('The book «:title» is not in Koha.', ['title' => $book->title]));
        }
        $this->pushBook($book);

        return (int) $book->fresh()->koha_biblio_id;
    }

    /**
     * Sends a book catalogued in FileNest to Koha: the record (added, or replaced when it was
     * edited here) and every copy Koha does not have yet. Records Koha keeps in UNIMARC are
     * not replaced, so a MARC21 rewrite never lands in a UNIMARC catalogue.
     */
    public function pushBook(Book $book, bool $replace = false): void
    {
        $book->loadMissing('copies');
        $stored = $book->marc_xml ? (MarcReader::xmlString($book->marc_xml)[0] ?? null) : null;

        if (! $book->koha_biblio_id || ($replace && ! $stored?->isUnimarc())) {
            $record = MarcMapper::fromBook($book);
            $record->remove('952', '995');
            $xml = MarcWriter::xml($record, true);
            if (! $book->koha_biblio_id) {
                $res = $this->call(fn () => $this->koha->sendMarc('POST', '/biblios', $xml));
                $id = $res['id'] ?? $res['biblio_id'] ?? $this->fail(__('Koha did not return the new record number.'));
                $book->forceFill(['koha_biblio_id' => $id])->saveQuietly();
            } else {
                $this->call(fn () => $this->koha->sendMarc('PUT', "/biblios/{$book->koha_biblio_id}", $xml));
            }
        }

        foreach ($book->copies->whereNull('koha_item_id') as $copy) {
            $found = $this->call(fn () => $this->koha->get('/items', ['q' => KohaClient::q(['external_id' => $copy->barcode])]));
            $item = $found[0] ?? $this->call(fn () => $this->koha->post("/biblios/{$book->koha_biblio_id}/items", array_filter([
                'external_id' => $copy->barcode,
                'home_library_id' => KohaSettings::library() ?: null,
                'holding_library_id' => KohaSettings::library() ?: null,
                'item_type_id' => KohaSettings::get('koha_item_type') ?: null,
                'callnumber' => $book->call_number ?: $copy->shelf,
            ])));
            $copy->forceFill(['koha_item_id' => $item['item_id']])->saveQuietly();
        }
    }

    /** Runs a Koha call; its refusal reaches the desk as a validation message. */
    private function call(callable $fn): array
    {
        try {
            return (array) $fn();
        } catch (KohaError $e) {
            $code = $e->errorCode();
            $this->fail('Koha: '.($code && isset(self::REASONS[$code]) ? __(self::REASONS[$code]) : $e->getMessage()));
        }
    }

    private function explain(array $codes): string
    {
        return implode(', ', array_map(fn ($c) => isset(self::REASONS[$c]) ? __(self::REASONS[$c]) : $c, array_filter($codes)));
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['code' => $message]);
    }
}

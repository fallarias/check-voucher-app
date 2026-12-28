<?php

namespace App\Http\Controllers;

use App\Mail\VoucherReleased;
use App\Models\AuditLogs;
use App\Models\Documents;
use App\Models\Offices;
use App\Models\Fund;
use App\Models\Vouchers;
use App\Support\Names;
use App\Support\SecurityLogger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class VoucherController extends Controller
{
    public function check_login_store(Request $request)
    {
        // Strip thousands separators before validating the amounts
        $request->merge([
            'items' => collect($request->input('items', []))
                ->map(fn ($item) => [
                    ...$item,
                    'amount' => str_replace(',', '', (string) ($item['amount'] ?? '')),
                ])
                ->all(),
        ]);

        $data = $request->validate([
            'id_number'               => ['required', 'string', 'max:255'],
            'submitted_by'            => ['required', 'string', 'max:255'],
            'office_name'             => ['required', 'string', 'max:255'],
            'fund'                    => ['nullable', 'string', 'max:255'],
            'email'                   => ['nullable', 'email', 'max:255'],

            'items'                   => ['required', 'array', 'min:1', 'max:20'],
            'items.*.document_name'   => ['required', 'string', 'max:255'],
            'items.*.amount'          => ['required', 'numeric', 'min:0'],
            'items.*.particulars'     => ['required', 'string'],
            'items.*.payee_name'      => ['required', 'string', 'max:255'],
            'items.*.payee_email'     => ['required', 'email', 'max:255'],
            'items.*.date_voucher'    => ['required', 'date'],
            'items.*.dv_number'       => ['required', 'string', 'max:255'],
        ], [
            'id_number.required'             => 'Please input a valid ID number!',
            'submitted_by.required'          => 'Please input a valid name!',
            'office_name.required'           => 'Please input a valid office!',
            //'fund.required'                  => 'Please input a valid fund name!',
            'items.*.document_name.required' => 'Please input a valid document type!',
            'items.*.amount.required'        => 'Please input a valid amount!',
            'items.*.amount.numeric'         => 'Please input a valid amount!',
            'items.*.amount.min'             => 'Please input a valid amount!',
            'items.*.particulars.required'   => 'Please input a valid particulars!',
            'items.*.payee_name.required'    => 'Please input a valid payee name!',
            'items.*.date_voucher.required'  => 'Please input a valid date!',
            'items.*.dv_number.required'     => 'Please input a valid DV Number!',
        ]);

        DB::transaction(function () use ($data) {
            // Every DV number must be new (any status) and used once in this form.
            // Runs first: if it fails, nothing below is written.
            $this->assertUniqueDvNumbers($data['items']);

            $office = Offices::firstOrCreate([
                'name' => strtoupper(trim($data['office_name'])),
            ]);

            $fund = Fund::firstOrCreate([
                'name' => trim($data['fund'] ?? '') ?: 'no fund name',
            ]);

            // One voucher row per document line, all sharing the same submitter and payee.
            // This keeps your existing `voucher` table as it is.
            foreach ($data['items'] as $item) {
                $document = Documents::firstOrCreate([
                    'name' => strtoupper(trim($item['document_name'])),
                ]);

                // Add these columns to Voucher::$fillable
                $new_voucher = Vouchers::create([
                    'id_number'    => trim($data['id_number']),
                    'submitted_by' => trim($data['submitted_by']),
                    'office_id'    => $office->id,
                    'fund_id'      => $fund->id,
                    'email'        => $data['email'] ?? null,
                    'particulars'  => trim($item['particulars']),
                    'amount'       => $item['amount'],
                    'document_id'  => $document->id,
                    'payee_name'   => trim($item['payee_name']),
                    'payee_email'  => $item['payee_email'],
                    'status'       => 'waiting',
                    'date_voucher'   => $item['date_voucher'],
                    'dv_number'    => trim($item['dv_number']),
                ]);

                AuditLogs::newVoucher($new_voucher->id);
            }
        });

        return redirect()->back()->with('success', "Voucher has been login.");
    }

    /**
     * Rejects the whole submission when a DV number (spaces trimmed)
     * - already exists on any voucher, in any status, or
     * - appears more than once in this submission.
     * Errors are keyed "items.<line index>.dv_number" so the page can mark that line.
     * No unique index is used: the table may already hold duplicates.
     */
    private function assertUniqueDvNumbers(array $items): void
    {
        $dvs = array_map(
            fn ($item) => trim((string) ($item['dv_number'] ?? '')),
            array_values($items)
        );

        $unique   = array_values(array_unique($dvs));
        $existing = [];

        if ($unique) {
            $marks    = implode(',', array_fill(0, count($unique), '?'));
            $existing = Vouchers::whereRaw("TRIM(dv_number) IN ({$marks})", $unique)
                ->where($this->notCancelled())
                ->pluck('dv_number')
                ->map(fn ($n) => mb_strtolower(trim((string) $n)))
                ->all();
        }

        $existing = array_flip($existing);
        $seen     = [];
        $errors   = [];

        foreach ($dvs as $i => $dv) {
            $key = mb_strtolower($dv);

            if (isset($existing[$key])) {
                $errors["items.{$i}.dv_number"] = "DV number {$dv} already exists.";
            } elseif (isset($seen[$key])) {
                $errors["items.{$i}.dv_number"] = "DV number {$dv} is repeated in this form.";
            }

            $seen[$key] = true;
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** where() closure: only vouchers that are not cancelled (is_cancelled = 0 or NULL). */
    private function notCancelled(): Closure
    {
        return fn ($q) => $q->where('is_cancelled', 0)->orWhereNull('is_cancelled');
    }

    /**
     * Button pressed => the status the voucher must be in now, and the one it moves to.
     * Checking the current status stops a stale tab (or a double click) from
     * pushing a voucher through the same step twice.
     */
    private const TRANSITIONS = [
        'receive' => ['from' => 'waiting',      'to' => 'received'],
        'advise'  => ['from' => 'received',     'to' => 'to be advise'],
        'release' => ['from' => 'to be advise', 'to' => 'release'],
    ];

    /** Batch buttons: the status of the tab => the single-voucher action whose step it repeats. */
    private const BATCH_ACTIONS = [
        'waiting'      => 'receive',
        'received'     => 'advise',
        'to be advise' => 'release',
    ];

    /** Vouchers in these statuses can get a check number (Processing + To Be Advise). */
    private const CHECKABLE_STATUSES = ['received', 'to be advise', 'release'];

    /** Vouchers in these statuses can be cancelled (Processing + To Be Advise). */
    private const CANCELLABLE_STATUSES = ['received', 'to be advise', 'release'];

    /**
     * Moves a voucher one step.
     *
     * "advise" needs BOTH a check number and a check date. When one is missing on the voucher,
     * the Advise dialog sends it (check_number / check_date). A saved value is never overwritten.
     * "release" needs a saved check number; it changes nothing but the status.
     *
     * Everything is saved in one transaction, so a refused value leaves the voucher as it was.
     */
    public function updateStatus(Request $request, Vouchers $voucher)
    {
        $data = $request->validate([
            'action'       => ['required', Rule::in(array_keys(self::TRANSITIONS))],
            'check_number' => ['nullable', 'string', 'regex:/^[0-9]{1,20}$/'],
            // date_check is a TIMESTAMP column, so the year has to stay inside what MySQL accepts
            'check_date'   => ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2037-12-31'],
        ], [
            'check_number.regex'         => 'Digits only, up to 20 characters.',
            'check_date.date_format'     => 'Please input a valid check date!',
            'check_date.after_or_equal'  => 'Please input a valid check date!',
            'check_date.before_or_equal' => 'Please input a valid check date!',
        ]);

        $step        = self::TRANSITIONS[$data['action']];
        $userId      = $request->user()->id;
        $checkNumber = trim((string) ($data['check_number'] ?? ''));
        $checkDate   = (string) ($data['check_date'] ?? '');

        $updated = DB::transaction(function () use ($voucher, $step, $userId, $checkNumber, $checkDate) {
            // Lock the row so two people can't move the same voucher at once
            $fresh = Vouchers::whereKey($voucher->id)->lockForUpdate()->first();

            // A cancelled voucher can never move on (a stale tab could still show its button)
            if (! $fresh || $fresh->is_cancelled || $fresh->status !== $step['from']) {
                return null;
            }

            $changes    = ['status' => $step['to']];
            $savedCheck = trim((string) $fresh->check_number);

            if ($step['to'] === 'to be advise') {
                $errors = [];

                if ($savedCheck === '') {
                    if ($checkNumber === '') {
                        $errors['check_number'] = 'Please input a valid check number!';
                    } elseif (
                        // Any other voucher, in any status (this voucher itself is ignored)
                        Vouchers::where('check_number', $checkNumber)->where('id', '!=', $fresh->id)->exists()
                    ) {
                        $errors['check_number'] = "Check number {$checkNumber} is already used.";
                    } else {
                        $changes['check_number'] = $checkNumber;
                    }
                }

                if (blank($fresh->date_check)) {
                    if ($checkDate === '') {
                        $errors['check_date'] = 'Please input a valid check date!';
                    } else {
                        $changes['date_check'] = $checkDate;
                    }
                }

                if ($errors) {
                    // "voucher" is what the page shows when the row button was clicked without the dialog
                    throw ValidationException::withMessages($errors + [
                        'voucher' => 'A voucher needs a check number and a check date before To Be Advise.',
                    ]);
                }
            }

            if ($step['to'] === 'release' && $savedCheck === '') {
                throw ValidationException::withMessages([
                    'voucher' => "{$fresh->dv_number} has no check number. Add it with \"Add Check Number\" on the Processing tab, then release.",
                ]);
            }

            $fresh->update($changes); // updated_at is set automatically

            if (isset($changes['check_number']) || isset($changes['date_check'])) {
                AuditLogs::checkNumberAdded(
                    $fresh->id,
                    $userId,
                    $changes['check_number'] ?? $savedCheck,
                    $changes['date_check'] ?? null
                );
            }

            $this->logStatusChange($fresh, $step['from'], $step['to'], $userId);

            return $fresh;
        });

        if (! $updated) {
            return back()->withErrors([
                'voucher' => 'This voucher was already moved by someone else. The list has been refreshed.',
            ]);
        }

        // Email goes last, after the data is safely saved
        if (in_array($step['to'], ['release', 'to be advise'], true) && filter_var($updated->payee_email, FILTER_VALIDATE_EMAIL)) {
            try {
                Mail::to(new Address($updated->payee_email, Names::title($updated->payee_name)))
                    ->send(new VoucherReleased($updated, $step['to']));
            } catch (Throwable $e) {
                report($e); // a failed email must not undo the release
            }
        }

        return redirect()->route('display.employee_homepage');
    }

    /**
     * Moves many vouchers one step at once (Receive Batch / Advise Batch / Release Batch).
     * Payload:
     *   status  the status of the tab: waiting | received | to be advise
     *   prefix  the DV group = everything before the last number ("150-2025-12-1-1" -> "150-2025-12-1")
     *   from    first last number of the range (integer, so 0058 = 58); must be a voucher on the list
     *   to      last last number of the range (included). It only has to be between from and the
     *           highest number of the group; numbers in the middle can be missing from the list.
     *   skip    last numbers left out of the range (optional)
     *
     * Same status change, audit log and security log as updateStatus() for each voucher, and the same
     * release email. Everything is checked again here; if anything is wrong nothing is written and the
     * errors come back keyed from / to / skip / batch (the dialog shows them).
     * Advise: every voucher must have a check number AND a check date.
     * Release: every voucher must have a check number. Otherwise the whole batch is refused.
     */
    public function updateStatusBatch(Request $request)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(self::BATCH_ACTIONS))],
            'prefix' => ['required', 'string', 'max:255'],
            'from'   => ['required', 'regex:/^\d{1,12}$/'],
            'to'     => ['required', 'regex:/^\d{1,12}$/'],
            'skip'   => ['nullable', 'array', 'max:5000'],
            'skip.*' => ['regex:/^\d{1,12}$/'],
        ], [
            'status.in'      => 'This tab cannot be processed in a batch.',
            'prefix.required' => 'Please select a DV group.',
            'from.required'  => 'Please type the starting number.',
            'from.regex'     => 'The starting number must be digits only.',
            'to.required'    => 'Please type the ending number.',
            'to.regex'       => 'The ending number must be digits only.',
            'skip.*.regex'   => 'Skip numbers must be digits only.',
        ]);

        $step   = self::TRANSITIONS[self::BATCH_ACTIONS[$data['status']]];
        $userId = $request->user()->id;

        $prefix = trim($data['prefix']);
        $from   = (int) $data['from'];
        $to     = (int) $data['to'];
        $skip   = array_values(array_unique(array_map('intval', $data['skip'] ?? [])));

        $moved = DB::transaction(function () use ($step, $userId, $prefix, $from, $to, $skip) {
            // Lock every candidate so nobody else can move them while we check
            $candidates = Vouchers::where('status', $step['from'])
                ->where($this->notCancelled())
                ->where('dv_number', 'like', addcslashes($prefix, '\\%_') . '-%')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // last number => vouchers of this exact group (same rule as the dialog: the last "-digits")
            $byNumber = [];
            foreach ($candidates as $voucher) {
                if (
                    preg_match('/^(.*)-(\d+)$/', trim((string) $voucher->dv_number), $m)
                    && mb_strtolower($m[1]) === mb_strtolower($prefix)
                ) {
                    $byNumber[(int) $m[2]][] = $voucher;
                }
            }

            $errors = [];

            if (! $byNumber) {
                $errors['batch'] = 'No vouchers with this status are in that DV group. The list has been refreshed.';
            } else {
                $last = max(array_keys($byNumber)); // the highest number of the group (the "End" number)

                if (! isset($byNumber[$from])) {
                    $errors['from'] = "Starting number {$from} is not on the list.";
                }

                // To does not have to be a voucher that exists: it only has to stay inside the range
                if ($to > $last) {
                    $errors['to'] = "Should not be greater than {$last}";
                } elseif ($from > $to) {
                    $errors['to'] = 'The ending number must be the same as or higher than the starting number.';
                }

                $badSkips = array_filter(
                    $skip,
                    fn (int $n) => ! isset($byNumber[$n]) || $n < $from || $n > $to
                );

                if ($badSkips) {
                    $errors['skip'] = 'Not on the list: ' . implode(', ', $badSkips);
                }
            }

            if ($errors) {
                throw ValidationException::withMessages($errors); // nothing has been written yet
            }

            ksort($byNumber);

            // Both ends included: every voucher that exists from $from up to $to, minus the skipped ones
            $selected = [];
            foreach ($byNumber as $number => $vouchers) {
                if ($number >= $from && $number <= $to && ! in_array($number, $skip, true)) {
                    array_push($selected, ...$vouchers);
                }
            }

            if (! $selected) {
                throw ValidationException::withMessages([
                    'batch' => 'There are no vouchers left to process.',
                ]);
            }

            // Advise needs a check number and a check date, release needs a check number
            if ($step['to'] !== 'received') {
                $needsDate = $step['to'] === 'to be advise';

                $missing = collect($selected)
                    ->filter(fn (Vouchers $v) => trim((string) $v->check_number) === ''
                        || ($needsDate && blank($v->date_check)))
                    ->pluck('dv_number');

                if ($missing->isNotEmpty()) {
                    throw ValidationException::withMessages([
                        'batch' => ($needsDate ? 'No check number or check date on ' : 'No check number on ')
                            . $missing->take(5)->implode(', ')
                            . ($missing->count() > 5 ? ' and ' . ($missing->count() - 5) . ' more' : '')
                            . '. Add them first, or skip them.',
                    ]);
                }
            }

            foreach ($selected as $voucher) {
                $voucher->update(['status' => $step['to']]); // updated_at is set automatically

                // Same audit log + security log entries as the single button (inside the transaction)
                $this->logStatusChange($voucher, $step['from'], $step['to'], $userId);
            }

            return $selected;
        });

        // Emails go last, after the data is safely saved (same as the single release)
        if (in_array($step['to'], ['release', 'to be advise'], true)) {
            foreach ($moved as $voucher) {
                if (! filter_var($voucher->payee_email, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }

                try {
                    Mail::to(new Address($voucher->payee_email, Names::title($voucher->payee_name)))
                        ->send(new VoucherReleased($voucher, $step['to']));
                } catch (Throwable $e) {
                    report($e); // a failed email must not undo the release
                }
            }
        }

        return redirect()->route('display.employee_homepage');
    }

    /**
     * Cancels a Processing / To Be Advise voucher ("Cancel voucher" button + dialog).
     * The voucher must already have a check number; without one the cancel is refused
     * and nothing is changed.
     *   check_number  optional (this is the NEW check number for a replacement voucher).
     *                 Empty  -> the old row is only marked is_cancelled = true.
     *                 Filled -> the old row is marked is_cancelled = true AND a new row is created
     *                 that copies every field of the old row (same dv_number, status, document,
     *                 office, ...) except check_number, which is the number typed.
     *
     * Everything runs in one transaction: the old-row update and the new-row insert are saved
     * together or not at all. Only is_cancelled changes on the old row; its data stays as it was.
     */
    public function cancel(Request $request, Vouchers $voucher)
    {
        $request->merge(['check_number' => trim((string) $request->input('check_number', ''))]);

        $data = $request->validate([
            'check_number' => ['nullable', 'string', 'regex:/^[0-9]{1,20}$/'],
        ], [
            'check_number.regex' => 'Digits only, up to 20 characters.',
        ]);

        $newCheck = trim((string) ($data['check_number'] ?? ''));
        $userId   = $request->user()->id;

        $done = DB::transaction(function () use ($voucher, $newCheck, $userId) {
            // Lock the row so two people can't cancel / move the same voucher at once
            $old = Vouchers::whereKey($voucher->id)->lockForUpdate()->first();

            if (
                ! $old
                || $old->is_cancelled
                || ! in_array($old->status, self::CANCELLABLE_STATUSES, true)
            ) {
                return null;
            }

            // A voucher without a check number cannot be cancelled (null, '' and only spaces are empty).
            // Thrown before anything is written, so the database stays exactly as it was.
            if (trim((string) $old->check_number) === '') {
                throw ValidationException::withMessages([
                    'voucher' => "You can't cancel this row because it does not have a check number.",
                ]);
            }

            // Same rule as everywhere else: a check number can only be used once (any voucher, any status)
            if ($newCheck !== '' && Vouchers::where('check_number', $newCheck)->exists()) {
                throw ValidationException::withMessages([
                    'check_number' => "Check number {$newCheck} is already used.",
                ]);
            }

            $old->update(['is_cancelled' => true]);

            $new = null;

            if ($newCheck !== '') {
                // replicate() copies every column except id, created_at and updated_at
                $new = $old->replicate();
                $new->is_cancelled = false;
                $new->check_number = $newCheck;
                $new->save();
            }

            AuditLogs::cancelled($old->id, $userId, $new ? $newCheck : null);

            SecurityLogger::record(
                $userId,
                'voucher_cancel',
                $old->id,
                $new
                    ? "Cancelled voucher #{$old->id} ({$old->dv_number}); created replacement voucher #{$new->id} with check number {$newCheck}."
                    : "Cancelled voucher #{$old->id} ({$old->dv_number}).",
                [
                    'is_cancelled'   => ['from' => false, 'to' => true],
                    'new_voucher_id' => $new?->id,
                    'new_check'      => $new ? $newCheck : null,
                ]
            );

            return ['old' => $old, 'new' => $new];
        });

        if (! $done) {
            return back()->withErrors([
                'voucher' => 'This voucher can no longer be cancelled (it was moved or cancelled by someone else). The list has been refreshed.',
            ]);
        }

        return redirect()->route('display.employee_homepage');
    }

    /** Shown when a row has only one of check number / check date. */
    private const BOTH_NEEDED = 'Check number and check date are both needed.';

    /**
     * Saves check numbers and check dates typed in the "Add Check Number" dialog.
     * Payload: checks = { "<voucher id>": "<check number>", ... }
     *          dates  = { "<voucher id>": "<check date Y-m-d>", ... }   (saved to `date_check`)
     *
     * Every voucher needs BOTH values. All or nothing: if any row has a problem, nothing is
     * saved and the errors come back keyed "checks.<voucher id>" / "dates.<voucher id>" so the
     * dialog can mark that row. `date_voucher` is never touched.
     */
    public function saveCheckNumbers(Request $request)
    {
        // Give both lists the same voucher ids, so a row that sent only one value is refused too
        $checks = $request->input('checks');
        $dates  = $request->input('dates');
        $checks = is_array($checks) ? $checks : [];
        $dates  = is_array($dates) ? $dates : [];
        $blank  = array_fill_keys(array_keys($checks + $dates), null);

        $request->merge([
            'checks' => $checks + $blank,
            'dates'  => $dates + $blank,
        ]);

        $data = $request->validate([
            'checks'   => ['required', 'array', 'min:1', 'max:500'],
            'checks.*' => ['bail', 'required', 'string', 'regex:/^[0-9]{1,20}$/'],
            'dates'    => ['required', 'array', 'max:500'],
            // date_check is a TIMESTAMP column, so the year has to stay inside what MySQL accepts
            'dates.*'  => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2037-12-31'],
        ], [
            'checks.required'          => 'Type at least one check number and check date.',
            'checks.min'               => 'Type at least one check number and check date.',
            'checks.max'               => 'You can save up to 500 check numbers at a time.',
            'checks.*.required'        => self::BOTH_NEEDED,
            'checks.*.regex'           => 'Digits only, up to 20 characters.',
            'dates.required'           => self::BOTH_NEEDED,
            'dates.*.required'         => self::BOTH_NEEDED,
            'dates.*.date_format'      => 'Please input a valid check date!',
            'dates.*.after_or_equal'   => 'Please input a valid check date!',
            'dates.*.before_or_equal'  => 'Please input a valid check date!',
        ]);

        // voucher id => check number (string, spaces trimmed)
        $checks = array_map(fn ($n) => trim((string) $n), $data['checks']);
        $dates  = $data['dates']; // voucher id => 'Y-m-d'
        $userId = $request->user()->id;

        DB::transaction(function () use ($checks, $dates, $userId) {
            // Lock the rows so nobody else can fill them in while we check
            $vouchers = Vouchers::whereIn('id', array_keys($checks))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // Every voucher that already has one of these check numbers (any status)
            $takenBy = Vouchers::whereIn('check_number', array_values($checks))
                ->get(['id', 'check_number'])
                ->groupBy(fn ($v) => (string) $v->check_number);

            // DV numbers used by more than one voucher (dv_number is not unique in the table).
            // Cancelled rows are not counted: a cancelled voucher and its replacement share a DV number on purpose.
            $duplicatedDvs = Vouchers::whereIn('dv_number', $vouchers->pluck('dv_number')->unique()->values()->all())
                ->where($this->notCancelled())
                ->select('dv_number')
                ->groupBy('dv_number')
                ->havingRaw('COUNT(*) > 1')
                ->pluck('dv_number')
                ->all();

            $errors = [];

            foreach ($checks as $id => $number) {
                $key     = "checks.{$id}";
                $voucher = $vouchers->get($id);

                // Never overwrite, and only Processing / To Be Advise vouchers that are not cancelled
                if (
                    ! $voucher
                    || $voucher->is_cancelled
                    || ! in_array($voucher->status, self::CHECKABLE_STATUSES, true)
                    || trim((string) $voucher->check_number) !== ''
                ) {
                    $errors[$key] = 'This voucher is no longer available. Please reopen the dialog.';
                    continue;
                }

                if (in_array($voucher->dv_number, $duplicatedDvs, true)) {
                    $errors[$key] = 'Duplicate DV number. Fix it first, then try again.';
                    continue;
                }

                // Already saved on another voucher (this voucher itself is ignored)
                $usedElsewhere = $takenBy
                    ->get($number, collect())
                    ->contains(fn ($v) => (int) $v->id !== (int) $id);

                if ($usedElsewhere) {
                    $errors[$key] = "Check number {$number} is already used.";
                    continue;
                }

                // Typed more than once in this request
                if (count(array_keys($checks, $number, true)) > 1) {
                    $errors[$key] = "Check number {$number} is repeated in this request.";
                }
            }

            if ($errors) {
                throw ValidationException::withMessages($errors); // nothing has been written yet
            }

            foreach ($checks as $id => $number) {
                $vouchers->get($id)->update([
                    'check_number' => $number,
                    'date_check'   => $dates[$id],
                ]);

                AuditLogs::checkNumberAdded($id, $userId, $number, $dates[$id]);
            }
        });

        return redirect()->route('display.employee_homepage');
    }

    /** Vouchers in these statuses can get a new amount (Processing + To Be Advise). */
    private const AMOUNT_STATUSES = ['received', 'to be advise'];

    /**
     * Saves new amounts typed in the "Amount" dialog (pencil button).
     * Payload: amounts = { "<voucher id>": "<new amount>", ... }
     *
     * Only the `new_amount` column is written; `amount` (the original) is never touched.
     * All or nothing: if any row has a problem, nothing is saved and the errors
     * come back keyed "amounts.<voucher id>" so the dialog can mark that row.
     */
    public function saveNewAmounts(Request $request)
    {
        // Strip thousands separators before validating ("14,500.00" -> "14500.00")
        $raw = $request->input('amounts', []);
        $request->merge([
            'amounts' => collect(is_array($raw) ? $raw : [])
                ->map(fn ($v) => str_replace(',', '', trim((string) $v)))
                ->all(),
        ]);

        $data = $request->validate([
            'amounts'   => ['required', 'array', 'min:1', 'max:500'],
            // decimal(14,2): up to 12 digits before the dot, up to 2 after
            'amounts.*' => ['bail', 'required', 'numeric', 'min:0', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
        ], [
            'amounts.required'   => 'Type at least one amount.',
            'amounts.min'        => 'Type at least one amount.',
            'amounts.max'        => 'You can save up to 500 amounts at a time.',
            'amounts.*.required' => 'Please input a valid amount!',
            'amounts.*.numeric'  => 'Please input a valid amount!',
            'amounts.*.min'      => 'The amount cannot be below 0.',
            'amounts.*.regex'    => 'Up to 12 digits and 2 decimals.',
        ]);

        $amounts = $data['amounts']; // voucher id => new amount (string)
        $userId  = $request->user()->id;

        DB::transaction(function () use ($amounts, $userId) {
            // Lock the rows so nobody else can move or edit them while we check
            $vouchers = Vouchers::whereIn('id', array_keys($amounts))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $errors = [];

            foreach ($amounts as $id => $value) {
                $voucher = $vouchers->get($id);

                // Only Processing / To Be Advise vouchers that are not cancelled
                if (
                    ! $voucher
                    || $voucher->is_cancelled
                    || ! in_array($voucher->status, self::AMOUNT_STATUSES, true)
                ) {
                    $errors["amounts.{$id}"] = 'This voucher is no longer available. Please reopen the dialog.';
                }
            }

            if ($errors) {
                throw ValidationException::withMessages($errors); // nothing has been written yet
            }

            foreach ($amounts as $id => $value) {
                $voucher = $vouchers->get($id);

                // What the tables showed before this save: new_amount if set, else the original
                $before = (float) ($voucher->new_amount ?? $voucher->amount);
                $after  = (float) $value;

                $voucher->update(['new_amount' => number_format($after, 2, '.', '')]);

                if (round($before, 2) !== round($after, 2)) {
                    AuditLogs::amountChanged($id, $userId, $before, $after);
                }
            }
        });

        return redirect()->route('display.employee_homepage');
    }

    /**
     * Port your logs_template.php / security_log.php functions here.
     *   to "received"     -> logVoucherProcessing(voucher, user)
     *   to "release"      -> logVoucherReleasing(voucher, user)
     *   to "to be advise" -> logVoucherForAdvice(voucher, user)
     *   all three         -> logSecurityVoucherStatus(user, voucher, from, to)
     * Called inside the transaction, so an exception here rolls the status change back.
     */
    private function logStatusChange(Vouchers $voucher, string $from, string $to, int $userId): void
    {
        match ($to) {
            'received'     => AuditLogs::processing($voucher->id, $userId),
            'release'      => AuditLogs::releasing($voucher->id, $userId),
            'to be advise' => AuditLogs::forAdvice($voucher->id, $userId),
        };

        SecurityLogger::voucherStatus($userId, $voucher->id, $from, $to);
    }

}

<?php

namespace App\Http\Controllers;

use App\Models\AuditLogs;
use App\Models\Documents;
use App\Models\Offices;
use App\Models\Vouchers;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Saves the "Edit voucher" dialog (Waiting, Processing and To Be Advise tabs).
 *
 * Only the fields typed on voucher login can change, plus check_number and date_check while
 * they are still empty. A saved check number or check date is never changed or cleared here.
 * status and is_cancelled are never written here. Old and new values are compared on the server;
 * the "Edit" log lists only what changed, and nothing is written when nothing changed.
 */
class VoucherEditController extends Controller
{
    /** A released or cancelled voucher can never be edited. */
    private const EDITABLE_STATUSES = ['waiting', 'received', 'to be advise'];

    public function update(Request $request, Vouchers $voucher)
    {
        // The Edit button only exists on the employee page (admins are sent to their own pages)
        abort_if(strtolower((string) $request->user()->role) === 'admin', 403);

        // Strip thousands separators before validating ("14,500.00" -> "14500.00")
        $request->merge([
            'amount' => str_replace(',', '', trim((string) $request->input('amount', ''))),
        ]);

        // Same rules and messages as the voucher login form, for one document
        $data = $request->validate([
            'id_number'     => ['required', 'string', 'max:255'],
            'submitted_by'  => ['required', 'string', 'max:255'],
            'office_name'   => ['required', 'string', 'max:255'],
            'email'         => ['nullable', 'email', 'max:255'],
            'date_voucher'  => ['required', 'date'],
            'dv_number'     => ['required', 'string', 'max:255'],
            // pick only: it must be one of the saved document types
            'document_name' => ['bail', 'required', 'string', 'max:255', Rule::exists('documents', 'name')],
            // decimal(14,2): up to 12 digits before the dot, up to 2 after
            'amount'        => ['bail', 'required', 'numeric', 'min:0', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'payee_name'    => ['required', 'string', 'max:255'],
            'payee_email'   => ['required', 'email', 'max:255'],
            // the particulars column holds 255 characters
            'particulars'   => ['required', 'string', 'max:255'],
            // optional; the page sends them only while they are not saved yet (kept as text: leading zeros stay)
            'check_number'  => ['nullable', 'string', 'regex:/^[0-9]{1,20}$/'],
            // date_check is a TIMESTAMP column, so the year has to stay inside what MySQL accepts
            'check_date'    => ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2037-12-31'],
        ], [
            'id_number.required'     => 'Please input a valid ID number!',
            'submitted_by.required'  => 'Please input a valid name!',
            'office_name.required'   => 'Please input a valid office!',
            'document_name.required' => 'Please select a document type!',
            'document_name.exists'   => 'Please select a valid document type!',
            'amount.required'        => 'Please input a valid amount!',
            'amount.numeric'         => 'Please input a valid amount!',
            'amount.min'             => 'Please input a valid amount!',
            'amount.regex'           => 'Up to 12 digits and 2 decimals.',
            'particulars.required'   => 'Please input a valid particulars!',
            'particulars.max'        => 'Particulars can be up to 255 characters.',
            'payee_name.required'    => 'Please input a valid payee name!',
            'date_voucher.required'  => 'Please input a valid date!',
            'dv_number.required'     => 'Please input a valid DV Number!',
            'check_number.regex'         => 'Digits only, up to 20 characters.',
            'check_date.date_format'     => 'Please input a valid check date!',
            'check_date.after_or_equal'  => 'Please input a valid check date!',
            'check_date.before_or_equal' => 'Please input a valid check date!',
        ]);

        $userId = $request->user()->id;

        // null = not editable any more, otherwise true / false = something / nothing changed
        $result = DB::transaction(function () use ($voucher, $data, $userId) {
            // Lock the row so nobody can move or edit it while we compare
            $old = Vouchers::whereKey($voucher->id)->lockForUpdate()->first();

            if (! $old || $old->is_cancelled || ! in_array($old->status, self::EDITABLE_STATUSES, true)) {
                return null;
            }

            [$changes, $parts] = $this->compare($old, $data);

            if (! $parts) {
                return false;
            }

            $old->update($changes);

            AuditLogs::edited($old->id, $userId, implode('; ', $parts));

            return true;
        });

        if ($result === null) {
            return back()->withErrors([
                'voucher' => 'This voucher can no longer be edited (it was released or cancelled).',
            ]);
        }

        return redirect()
            ->route('display.employee_homepage')
            ->with('edit_result', $result ? 'saved' : 'unchanged');
    }

    /**
     * Compares the saved voucher with the typed values, in the order of the form.
     *
     * @return array{0: array<string, mixed>, 1: string[]}  [columns to write, "Field: old -> new" lines]
     */
    private function compare(Vouchers $old, array $data): array
    {
        $changes = [];
        $parts   = [];

        $show = fn ($v) => trim((string) $v) === '' ? '(empty)' : trim((string) $v);
        $log  = function (string $label, $from, $to) use (&$parts, $show) {
            $parts[] = "{$label}: {$show($from)} -> {$show($to)}";
        };

        $text = function (string $column, string $label) use ($old, $data, &$changes, $log) {
            $from = trim((string) $old->{$column});
            $to   = trim((string) ($data[$column] ?? ''));

            if ($from !== $to) {
                // email is the only one that may be left empty
                $changes[$column] = $to === '' ? null : $to;
                $log($label, $from, $to);
            }
        };

        $text('id_number', 'ID Number');
        $text('submitted_by', 'Submitted by');

        // Office and document type are compared and shown by name, and a change of letter case
        // alone is not a change. Like voucher login, a new office name is saved in capitals.
        $office = (string) Offices::whereKey($old->office_id)->value('name');
        if (mb_strtolower(trim($office)) !== mb_strtolower(trim($data['office_name']))) {
            $new = Offices::firstOrCreate(['name' => strtoupper(trim($data['office_name']))]);
            $changes['office_id'] = $new->id;
            $log('Office / Company / Department', $office, $new->name);
        }

        $text('email', 'Email');

        $dateFrom = $old->date_voucher ? Carbon::parse($old->date_voucher)->format('Y-m-d') : '';
        $dateTo   = Carbon::parse($data['date_voucher'])->format('Y-m-d');
        if ($dateFrom !== $dateTo) {
            $pretty = fn (string $d) => $d === '' ? '' : Carbon::parse($d)->format('M d, Y');
            $changes['date_voucher'] = $dateTo;
            $log('Date Voucher', $pretty($dateFrom), $pretty($dateTo));
        }

        // A changed DV number must be unused, like on voucher login
        $dvFrom = trim((string) $old->dv_number);
        $dvTo   = trim($data['dv_number']);
        if (mb_strtolower($dvFrom) !== mb_strtolower($dvTo)) {
            $taken = Vouchers::whereRaw('TRIM(dv_number) = ?', [$dvTo])
                ->where('id', '!=', $old->id)
                ->where(fn ($q) => $q->where('is_cancelled', 0)->orWhereNull('is_cancelled'))
                ->exists();

            if ($taken) {
                throw ValidationException::withMessages([
                    'dv_number' => "DV number {$dvTo} already exists.",
                ]);
            }
        }
        $text('dv_number', 'DV No. Responsibility Center');

        $document = (string) Documents::whereKey($old->document_id)->value('name');
        if (mb_strtolower(trim($document)) !== mb_strtolower(trim($data['document_name']))) {
            // validated above, so it exists; no new type is ever created here
            $new = Documents::where('name', $data['document_name'])->firstOrFail();
            $changes['document_id'] = $new->id;
            $log('Document Type', $document, $new->name);
        }

        // The amount on screen is new_amount when there is one, so that is the one edited
        $column     = $old->new_amount !== null ? 'new_amount' : 'amount';
        $amountFrom = number_format((float) $old->{$column}, 2, '.', '');
        $amountTo   = number_format((float) $data['amount'], 2, '.', '');
        if ($amountFrom !== $amountTo) {
            $peso = fn (string $n) => '₱' . number_format((float) $n, 2);
            $changes[$column] = $amountTo;
            $log('Amount', $peso($amountFrom), $peso($amountTo));
        }

        $text('payee_name', 'Payee Name');
        $text('payee_email', 'Payee Email');

        foreach ($this->newCheckValues($old, $data) as $column => $value) {
            $changes[$column] = $value;

            if ($column === 'check_number') {
                $log('Check Number', '', $value);
            } else {
                $log('Check Date', '', Carbon::createFromFormat('Y-m-d', $value)->format('M d, Y'));
            }
        }

        $text('particulars', 'Particulars');

        return [$changes, $parts];
    }

    /**
     * The check number / check date that may be written now: only the ones that are still empty
     * on the voucher. A saved value is never changed or cleared, whatever the request says.
     * The two go together: typing one while the other is neither saved nor typed is refused.
     *
     * @return array<string, string>  column => new value (empty when there is nothing to add)
     */
    private function newCheckValues(Vouchers $old, array $data): array
    {
        $savedCheck = trim((string) $old->check_number);
        $savedDate  = blank($old->date_check) ? '' : Carbon::parse($old->date_check)->format('Y-m-d');
        $check      = trim((string) ($data['check_number'] ?? ''));
        $date       = (string) ($data['check_date'] ?? '');

        $errors = [];

        // A different value for a saved field means the dialog was opened before someone else saved it
        if ($savedCheck !== '' && $check !== '' && $check !== $savedCheck) {
            $errors['check_number'] = 'A check number is already saved. Close and reopen this dialog.';
        }
        if ($savedDate !== '' && $date !== '' && $date !== $savedDate) {
            $errors['check_date'] = 'A check date is already saved. Close and reopen this dialog.';
        }

        $addCheck = $savedCheck === '' && $check !== '';
        $addDate  = $savedDate === '' && $date !== '';

        if ($addCheck && $savedDate === '' && $date === '') {
            $errors['check_date'] = 'Check number and check date are both needed.';
        }
        if ($addDate && $savedCheck === '' && $check === '') {
            $errors['check_number'] = 'Check number and check date are both needed.';
        }

        // Same rule as everywhere else: a check number can only be used once (any voucher, any status)
        if ($addCheck && Vouchers::where('check_number', $check)->where('id', '!=', $old->id)->exists()) {
            $errors['check_number'] = "Check number {$check} is already used.";
        }

        if ($errors) {
            throw ValidationException::withMessages($errors); // the transaction rolls everything back
        }

        $new = [];
        if ($addCheck) {
            $new['check_number'] = $check;
        }
        if ($addDate) {
            $new['date_check'] = $date;
        }

        return $new;
    }
}

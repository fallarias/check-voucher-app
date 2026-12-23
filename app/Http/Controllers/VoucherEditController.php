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
 * Only the fields typed on voucher login can change. status, check_number, date_check
 * and is_cancelled are never written here. Old and new values are compared on the server;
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
        $text('particulars', 'Particulars');

        return [$changes, $parts];
    }
}

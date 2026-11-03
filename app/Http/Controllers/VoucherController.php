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
use Illuminate\Http\Request;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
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
            'items.*.date_check'      => ['required', 'date'],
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
            'items.*.date_check.required'    => 'Please input a valid date!',
            'items.*.dv_number.required'     => 'Please input a valid DV Number!',
        ]);

        DB::transaction(function () use ($data) {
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
                    'date_check'   => $item['date_check'],
                    'dv_number'    => $item['dv_number'],
                ]);

                AuditLogs::newVoucher($new_voucher->id);
            }
        });

        return redirect()->back()->with('success', "Voucher has been login.");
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

    public function updateStatus(Request $request, Vouchers $voucher)
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(array_keys(self::TRANSITIONS))],
        ]);

        $step   = self::TRANSITIONS[$data['action']];
        $userId = $request->user()->id;

        $updated = DB::transaction(function () use ($voucher, $step, $userId) {
            // Lock the row so two people can't move the same voucher at once
            $fresh = Vouchers::whereKey($voucher->id)->lockForUpdate()->first();

            if (! $fresh || $fresh->status !== $step['from']) {
                return null;
            }

            $fresh->update(['status' => $step['to']]); // updated_at is set automatically

            $this->logStatusChange($fresh, $step['from'], $step['to'], $userId);

            return $fresh;
        });

        if (! $updated) {
            return back()->withErrors([
                'voucher' => 'This voucher was already moved by someone else. The list has been refreshed.',
            ]);
        }

        // Email goes last, after the data is safely saved
        if ($step['to'] === 'release' && filter_var($updated->payee_email, FILTER_VALIDATE_EMAIL)) {
            try {
                Mail::to(new Address($updated->payee_email, Names::title($updated->payee_name)))
                    ->send(new VoucherReleased($updated, 'release'));
            } catch (Throwable $e) {
                report($e); // a failed email must not undo the release
            }
        }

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

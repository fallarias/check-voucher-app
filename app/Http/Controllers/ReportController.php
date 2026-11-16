<?php

namespace App\Http\Controllers;

use App\Models\Documents;
use App\Models\Vouchers;
use App\Support\ChecksIssuedReport;
use App\Support\SecurityLogger;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Report of Checks Issued (Excel) for the Released and Cancelled tab.
 *
 *   check     validates the dialog and counts the matching records. Nothing is
 *             written or downloaded; the dialog starts the download when it passes.
 *   download  validates again, builds the .xlsx, writes the security log entry
 *             and sends the file.
 *
 * Exported: vouchers with status "release" OR is_cancelled = true (a cancelled voucher
 * can have any status), of the selected document type, inside the chosen range.
 * A cancelled voucher must match the same filters as a released one. In the file its
 * DV No., Payee, Nature of Payment and Amount read "Cancelled" and it adds nothing to
 * the page total (see ChecksIssuedReport).
 *
 * The range is either a Date Check range (range_by = date, filters date_check) or a
 * Check Number range (range_by = check, numeric, both ends included). A cancelled voucher
 * without a numeric check number never matches a Check Number range.
 */
class ReportController extends Controller
{
    /** The status that is exported (shown as "Released" on the page). Cancelled vouchers are added on top. */
    private const EXPORT_STATUS = 'release';

    /** where() closure: released vouchers, or cancelled vouchers in any status. */
    private function exportable(): Closure
    {
        return fn ($q) => $q->where('status', self::EXPORT_STATUS)->orWhere('is_cancelled', 1);
    }

    public function check(Request $request)
    {
        $this->resolve($request); // throws a ValidationException (back to the dialog) when something is wrong

        return back();
    }

    public function download(Request $request): BinaryFileResponse
    {
        $r = $this->resolve($request);

        $path = tempnam(sys_get_temp_dir(), 'cir_');

        try {
            $spreadsheet = ChecksIssuedReport::build($r['records'], $r['fund_name'], $r['period_from'], $r['period_to']);
            IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);
            $spreadsheet->disconnectWorksheets();

            // Only a file that was built successfully is logged, and only here (never in check()).
            // If the log cannot be written, nothing is downloaded.
            SecurityLogger::record(
                $request->user()->id,
                'export_report',
                null,
                sprintf(
                    "Exported Report of Checks Issued: fund '%s', document type '%s', %s from %s to %s (%d records).",
                    $r['fund_name'],
                    $r['document_type'],
                    $r['option'],
                    $r['from'],
                    $r['to'],
                    count($r['records'])
                ),
                [
                    'fund_name'     => $r['fund_name'],
                    'document_type' => $r['document_type'],
                    'option'        => $r['option'],   // "Date Check" or "Check Number"
                    'from'          => $r['from'],     // a date (Y-m-d) or a check number, as typed
                    'to'            => $r['to'],
                    'records'       => count($r['records']),
                    'cancelled'     => count(array_filter($r['records'], fn ($rec) => ! empty($rec['cancelled']))),
                    'exported_by'   => $request->user()->name,
                    'exported_at'   => now('Asia/Manila')->toDateTimeString(),
                ]
            );
        } catch (Throwable $e) {
            @unlink($path);
            throw $e;
        }

        $filename = sprintf(
            'Report_of_Checks_Issued_%s_%s%s_to_%s.xlsx',
            trim(preg_replace('/[^A-Za-z0-9._-]+/', '_', $r['fund_name']), '_') ?: 'Fund',
            $r['by'] === 'check' ? 'check_' : '',
            $r['from'],
            $r['to']
        );

        return response()
            ->download($path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend(true);
    }

    /**
     * From / To cannot be below the first or above the last exportable value (Released or
     * Cancelled) of the selected document type (check dates, or check numbers compared as
     * numbers). A document type with no exportable vouchers (no first / last value) has no
     * limit; the normal "no records" message handles it. Errors use the field names of the dialog.
     */
    private function assertInsideExportRange(string $by, array $data, $documentId): void
    {
        $limits = Vouchers::query()
            ->where($this->exportable())
            ->where('document_id', $documentId)
            ->selectRaw("MIN(DATE(date_check)) AS min_date,
                MAX(DATE(date_check)) AS max_date,
                MIN(CASE WHEN check_number REGEXP '^[0-9]+\$' THEN CAST(check_number AS UNSIGNED) END) AS min_check,
                MAX(CASE WHEN check_number REGEXP '^[0-9]+\$' THEN CAST(check_number AS UNSIGNED) END) AS max_check")
            ->first();

        $errors = [];

        if ($by === 'date') {
            $min = $limits?->min_date;
            $max = $limits?->max_date;

            if ($min !== null && $max !== null) {
                $message = sprintf(
                    'Date must be between %s and %s.',
                    Carbon::createFromFormat('Y-m-d', $min)->format('d/m/Y'),
                    Carbon::createFromFormat('Y-m-d', $max)->format('d/m/Y')
                );

                foreach (['from', 'to'] as $field) {
                    if ($data[$field] < $min || $data[$field] > $max) { // 'Y-m-d' strings compare correctly
                        $errors[$field] = $message;
                    }
                }
            }
        } else {
            $min = $limits?->min_check;
            $max = $limits?->max_check;

            if ($min !== null && $max !== null) {
                $message = sprintf('Check number must be between %s and %s.', $min, $max);

                foreach (['check_from', 'check_to'] as $field) {
                    if ((int) $data[$field] < (int) $min || (int) $data[$field] > (int) $max) {
                        $errors[$field] = $message;
                    }
                }
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Validates the request and loads the released and cancelled vouchers that match it.
     *
     * @return array<string, mixed>
     */
    private function resolve(Request $request): array
    {
        // The fund name is free text: only the spaces around it are trimmed, its letters are never changed.
        $request->merge([
            'fund_name'  => trim((string) $request->input('fund_name', '')),
            'check_from' => trim((string) $request->input('check_from', '')),
            'check_to'   => trim((string) $request->input('check_to', '')),
        ]);

        $by = $request->input('range_by');

        $rules = [
            'fund_name'     => ['required', 'string', 'max:255'],
            'document_type' => ['required', 'string', Rule::exists('documents', 'name')],
            'range_by'      => ['required', Rule::in(['date', 'check'])],
        ];

        if ($by === 'date') {
            $rules['from'] = ['required', 'date_format:Y-m-d'];
            $rules['to']   = ['required', 'date_format:Y-m-d', 'after_or_equal:from'];
        } elseif ($by === 'check') {
            // digits only; compared as numbers (the same CAST the sorting uses)
            $rules['check_from'] = ['required', 'regex:/^\d+$/', 'max:18'];
            $rules['check_to']   = ['required', 'regex:/^\d+$/', 'max:18', function ($attribute, $value, $fail) use ($request) {
                $from = $request->input('check_from');

                if (preg_match('/^\d+$/', (string) $from) && preg_match('/^\d+$/', (string) $value) && (int) $from > (int) $value) {
                    $fail('Check number from cannot be bigger than Check number to.');
                }
            }];
        }

        $data = $request->validate($rules, [
            'fund_name.required'     => 'Please input a fund name.',
            'document_type.required' => 'Please select a document type.',
            'document_type.exists'   => 'Please select a valid document type.',
            'range_by.required'      => 'Please choose Date Check or Check Number.',
            'range_by.in'            => 'Please choose Date Check or Check Number.',
            'from.required'          => 'Please select a From date.',
            'from.date_format'       => 'Please select a valid From date.',
            'to.required'            => 'Please select a To date.',
            'to.date_format'         => 'Please select a valid To date.',
            'to.after_or_equal'      => 'The From date cannot be after the To date.',
            'check_from.required'    => 'Please input the Check number from.',
            'check_from.regex'       => 'Digits only.',
            'check_from.max'         => 'Check number from is too long.',
            'check_to.required'      => 'Please input the Check number to.',
            'check_to.regex'         => 'Digits only.',
            'check_to.max'           => 'Check number to is too long.',
        ]);

        $documentId = Documents::where('name', $data['document_type'])->value('id');

        $this->assertInsideExportRange($by, $data, $documentId);

        // Rule (both modes): Released vouchers AND cancelled vouchers (any status), of the selected
        // document type, inside the range. Anything else inside the range is left out without an error.
        $query = Vouchers::query()
            ->where($this->exportable())
            ->where('document_id', $documentId);

        if ($by === 'date') {
            $query->whereDate('date_check', '>=', $data['from'])
                ->whereDate('date_check', '<=', $data['to'])
                ->orderByRaw('DATE(date_check)')
                ->orderByRaw('CAST(check_number AS UNSIGNED)')
                ->orderBy('check_number');
        } else {
            // numeric range, both ends included; non-numeric or empty check numbers never match
            $query->whereRaw("check_number REGEXP '^[0-9]+$'")
                ->whereRaw('CAST(check_number AS UNSIGNED) BETWEEN ? AND ?', [$data['check_from'], $data['check_to']])
                ->orderByRaw('CAST(check_number AS UNSIGNED)')
                ->orderBy('check_number')
                ->orderByRaw('DATE(date_check)');
        }

        $vouchers = $query->orderBy('id')->get();

        if ($vouchers->isEmpty()) {
            throw ValidationException::withMessages([
                'range' => $by === 'date'
                    ? 'No released or cancelled vouchers match this document type and date range.'
                    : 'No released or cancelled vouchers match this document type and check number range.',
            ]);
        }

        $records = $vouchers->map(fn (Vouchers $v) => [
            'date'      => Carbon::parse($v->date_check)->toDateString(),
            'check_no'  => (string) $v->check_number,
            'dv_number' => (string) $v->dv_number,
            'payee'     => (string) $v->payee_name,
            'nature'    => (string) $v->particulars,
            // the same amount the Released tab shows: new_amount if set, otherwise the original
            'amount'    => (float) ($v->new_amount ?? $v->amount),
            // a cancelled row keeps its real data here; the report writes "Cancelled" instead
            'cancelled' => (bool) $v->is_cancelled,
        ])->all();

        if ($by === 'date') {
            $periodFrom = Carbon::createFromFormat('Y-m-d', $data['from'])->startOfDay();
            $periodTo   = Carbon::createFromFormat('Y-m-d', $data['to'])->startOfDay();
        } else {
            // row 2 of the report: earliest and latest check date of the exported vouchers
            $dates      = array_column($records, 'date'); // 'Y-m-d' strings sort correctly
            $periodFrom = Carbon::createFromFormat('Y-m-d', min($dates))->startOfDay();
            $periodTo   = Carbon::createFromFormat('Y-m-d', max($dates))->startOfDay();
        }

        return [
            'fund_name'     => $data['fund_name'],
            'document_type' => $data['document_type'],
            'by'            => $by,
            'option'        => $by === 'date' ? 'Date Check' : 'Check Number',
            'from'          => $by === 'date' ? $data['from'] : $data['check_from'],
            'to'            => $by === 'date' ? $data['to'] : $data['check_to'],
            'records'       => $records,
            'period_from'   => $periodFrom,
            'period_to'     => $periodTo,
        ];
    }
}

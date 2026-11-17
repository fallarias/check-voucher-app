<?php

namespace App\Http\Controllers;

use App\Models\AuditLogs;
use App\Models\Vouchers;
use App\Support\SecurityLogger;
use App\Support\VoucherLogDurations;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Excel export of the Voucher Logs page: ONE row per voucher.
 *
 *   prepare   POST (useForm). The page sends the voucher ids that match its search. They are kept
 *             in the session under a one-time token (a URL cannot carry hundreds of ids), and the
 *             reply is Inertia::location(download url), so the browser starts a normal download.
 *   download  GET. Takes the ids out of the session (once), builds the .xlsx, writes the security
 *             log entry and sends the file.
 *
 * Durations come from App\Support\VoucherLogDurations (the same code the logs page uses), which
 * uses the first log of each type of a voucher.
 */
class VoucherLogExportController extends Controller
{
    /** Exact column labels, in this order. */
    private const HEADERS = [
        '#',
        'Check Number',
        'Check Date',
        'DV No. Responsibility Center',
        'Particulars',
        'Waiting Duration',
        'Processing Duration',
        'For Advice Duration',
        'Released',
        'Cancelled Date',
    ];

    /** Column widths, same order as HEADERS. */
    private const WIDTHS = [6, 18, 24, 30, 60, 20, 20, 22, 24, 24];

    /** Date format in the file, e.g. "Nov 17, 2026 01:42 PM" (Manila time). */
    private const DATE_FORMAT = 'M d, Y h:i A';

    public function prepare(Request $request)
    {
        $data = $request->validate([
            'voucher_ids'   => ['required', 'array', 'min:1', 'max:20000'],
            'voucher_ids.*' => ['integer', 'min:1'],
        ], [
            'voucher_ids.required' => 'There are no vouchers to export.',
            'voucher_ids.min'      => 'There are no vouchers to export.',
            'voucher_ids.max'      => 'Too many vouchers at once. Narrow the search and try again.',
            'voucher_ids.*.*'      => 'The list of vouchers is not valid.',
        ]);

        $ids   = array_values(array_unique(array_map('intval', $data['voucher_ids'])));
        $token = Str::random(40);

        // Only the latest pending export is kept for this login
        $request->session()->put('voucher_log_export', ['token' => $token, 'ids' => $ids]);

        return Inertia::location(route('admin.voucher_logs.download', ['token' => $token]));
    }

    public function download(Request $request, string $token): BinaryFileResponse
    {
        $pending = $request->session()->pull('voucher_log_export');

        abort_unless(
            is_array($pending) && hash_equals((string) ($pending['token'] ?? ''), $token),
            410,
            'This export link has expired. Please click Export Excel again.'
        );

        $records = $this->records($pending['ids']);

        abort_if(count($records) === 0, 404, 'No vouchers found for this export.');

        $path = tempnam(sys_get_temp_dir(), 'vle_');

        try {
            $spreadsheet = $this->build($records);
            IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);
            $spreadsheet->disconnectWorksheets();

            // Only a file that was built successfully is logged (same as the Report of Checks Issued)
            SecurityLogger::record(
                $request->user()->id,
                'export_voucher_logs',
                null,
                sprintf('Exported Voucher Logs to Excel (%d vouchers).', count($records)),
                [
                    'vouchers'    => count($records),
                    'exported_by' => $request->user()->name,
                    'exported_at' => now('Asia/Manila')->toDateTimeString(),
                ]
            );
        } catch (Throwable $e) {
            @unlink($path);
            throw $e;
        }

        return response()
            ->download($path, 'Voucher_Logs_' . now('Asia/Manila')->format('Y-m-d_Hi') . '.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend(true);
    }

    /**
     * One record per voucher, oldest voucher first. Every value is already the text that goes in the
     * cell; a missing step or date is an empty string.
     *
     * @param  int[]  $ids
     * @return array<int, array<int, string>>  cells in the order of HEADERS, without the "#"
     */
    private function records(array $ids): array
    {
        // Oldest first, like the logs page, so "first log of each type" means the same thing
        $logs = AuditLogs::whereIn('voucher_id', $ids)->orderBy('id')->get();

        $times     = VoucherLogDurations::times($logs);
        $durations = VoucherLogDurations::forLogs($logs, $times);

        $vouchers = Vouchers::whereIn('id', $logs->pluck('voucher_id')->unique()->all())
            ->get(['id', 'check_number', 'dv_number', 'particulars'])
            ->keyBy('id');

        $date     = fn ($log) => $log ? $times[$log->id]->format(self::DATE_FORMAT) : '';
        $duration = fn ($log) => $log ? (string) ($durations[$log->id] ?? '') : '';

        $records = [];

        foreach ($logs->groupBy('voucher_id')->sortKeys() as $voucherId => $voucherLogs) {
            $voucher = $vouchers->get($voucherId);

            if (! $voucher) {
                continue;
            }

            $first = []; // log type => first log of that type
            foreach ($voucherLogs as $log) {
                $first[$log->type] ??= $log;
            }

            $records[] = [
                (string) $voucher->check_number,
                $date($first['Check Number'] ?? null),
                (string) $voucher->dv_number,
                (string) $voucher->particulars,
                $duration($first['New Voucher'] ?? null),
                $duration($first['Processing Voucher'] ?? null),
                $duration($first['For Advice'] ?? null),
                $date($first['Releasing'] ?? null),
                $date($first['Cancelled'] ?? null),
            ];
        }

        return $records;
    }

    /** @param array<int, array<int, string>> $records */
    private function build(array $records): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $sheet       = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Voucher Logs');

        $lastCol = Coordinate::stringFromColumnIndex(count(self::HEADERS));

        // Header row
        foreach (self::HEADERS as $i => $label) {
            $col = Coordinate::stringFromColumnIndex($i + 1);

            $sheet->getCell($col . '1')->setValueExplicit($label, DataType::TYPE_STRING);
            $sheet->getColumnDimension($col)->setWidth(self::WIDTHS[$i]);
        }

        $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '14274E']],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical'   => Alignment::VERTICAL_CENTER,
                'wrapText'   => true,
            ],
        ]);

        // One row per voucher. Text is always written as text (never as a formula),
        // so a particulars that starts with "=" or "+" stays plain text.
        foreach ($records as $n => $cells) {
            $row = $n + 2;

            $sheet->getCell('A' . $row)->setValueExplicit($n + 1, DataType::TYPE_NUMERIC);

            foreach ($cells as $i => $value) {
                $col = Coordinate::stringFromColumnIndex($i + 2);
                $sheet->getCell($col . $row)->setValueExplicit($value, DataType::TYPE_STRING);
            }
        }

        $lastRow = count($records) + 1;

        $sheet->getStyle("A2:{$lastCol}{$lastRow}")->getAlignment()
            ->setVertical(Alignment::VERTICAL_TOP)
            ->setWrapText(true);
        $sheet->getStyle("A2:A{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:{$lastCol}{$lastRow}");
        $sheet->setSelectedCell('A1');

        return $spreadsheet;
    }
}

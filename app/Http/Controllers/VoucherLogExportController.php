<?php

namespace App\Http\Controllers;

use App\Models\AuditLogs;
use App\Models\Vouchers;
use App\Support\ExcelColumnFit;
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
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Excel export of the Voucher Logs page: ONE row per voucher, newest voucher first.
 *
 *   prepare   POST (useForm). The page sends the voucher ids that match its search. They are kept
 *             in the session under a one-time token (a URL cannot carry hundreds of ids), and the
 *             reply is Inertia::location(download url), so the browser starts a normal download.
 *   download  GET. Takes the ids out of the session (once), builds the .xlsx, writes the security
 *             log entry and sends the file.
 *
 * Durations come from App\Support\VoucherLogDurations (the same code the logs page uses), which
 * uses the first log of each type of a voucher.
 *
 * Order: the voucher whose first "New Voucher" log is the newest comes first. Same time, or no
 * "New Voucher" log: the highest voucher id first (vouchers without that log come after the others).
 * The "#" column is numbered after sorting, so the newest voucher is 1.
 *
 * Look: copied from the table of resources/templates/Report_of_Checks_Issued.xlsx (the Report of
 * Checks Issued): Times New Roman 11, bold header, thin borders on every cell, text centered
 * horizontally and vertically, no wrap, no fill, black text, default row height (14.5 pt),
 * same page margins. Column widths are measured from the text (App\Support\ExcelColumnFit).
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

    /** Date format in the file, e.g. "Nov 17, 2026 01:42 PM" (Manila time). */
    private const DATE_FORMAT = 'M d, Y h:i A';

    /** Font of the report's table (header and data rows). */
    private const FONT_NAME = 'Times New Roman';
    private const FONT_SIZE = 11;

    /** Default font and row height of the report template, so widths and row heights match it. */
    private const DEFAULT_FONT_NAME = 'Aptos Narrow';
    private const DEFAULT_ROW_HEIGHT = 14.5;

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
     * One record per voucher, NEWEST voucher first. Every value is already the text that goes in the
     * cell; a missing step or date is an empty string.
     *
     * Order (see the class comment): first "New Voucher" log time, newest first; same time -> highest
     * voucher id first; a voucher without a "New Voucher" log goes after the others, highest id first.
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

        foreach ($logs->groupBy('voucher_id') as $voucherId => $voucherLogs) {
            $voucher = $vouchers->get($voucherId);

            if (! $voucher) {
                continue;
            }

            $first = []; // log type => first log of that type
            foreach ($voucherLogs as $log) {
                $first[$log->type] ??= $log;
            }

            $created = $first['New Voucher'] ?? null;

            $records[] = [
                'id'    => (int) $voucherId,
                // time the voucher was created = its first "New Voucher" log (null when it has none)
                'time'  => $created ? $times[$created->id]->getTimestamp() : null,
                'cells' => [
                    (string) $voucher->check_number,
                    $date($first['Check Number'] ?? null),
                    (string) $voucher->dv_number,
                    (string) $voucher->particulars,
                    $duration($first['New Voucher'] ?? null),
                    $duration($first['Processing Voucher'] ?? null),
                    $duration($first['For Advice'] ?? null),
                    $date($first['Releasing'] ?? null),
                    $date($first['Cancelled'] ?? null),
                ],
            ];
        }

        usort($records, function (array $a, array $b): int {
            $aHas = $a['time'] !== null;
            $bHas = $b['time'] !== null;

            if ($aHas !== $bHas) {
                return $aHas ? -1 : 1; // vouchers without a "New Voucher" log come last
            }

            if ($aHas && $a['time'] !== $b['time']) {
                return $b['time'] <=> $a['time']; // newest first
            }

            return $b['id'] <=> $a['id']; // same time, or no time: highest voucher id first
        });

        return array_map(fn (array $r) => $r['cells'], $records);
    }

    /** @param array<int, array<int, string>> $records already sorted, newest first */
    private function build(array $records): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();

        // Same default font and row height as the report template (widths are measured against it)
        $spreadsheet->getDefaultStyle()->getFont()->setName(self::DEFAULT_FONT_NAME)->setSize(self::FONT_SIZE);

        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Voucher Logs');
        $sheet->getDefaultRowDimension()->setRowHeight(self::DEFAULT_ROW_HEIGHT);

        $columnCount = count(self::HEADERS);
        $lastCol     = Coordinate::stringFromColumnIndex($columnCount);

        // Header row
        foreach (self::HEADERS as $i => $label) {
            $col = Coordinate::stringFromColumnIndex($i + 1);

            $sheet->getCell($col . '1')->setValueExplicit($label, DataType::TYPE_STRING);
        }

        // One row per voucher, newest first. "#" is numbered here, after the sorting, so the newest
        // voucher is 1. Text is always written as text (never as a formula), so a particulars that
        // starts with "=" or "+" stays plain text.
        $textRows = []; // the same cells as text, to measure the column widths

        foreach ($records as $n => $cells) {
            $row = $n + 2;

            $sheet->getCell('A' . $row)->setValueExplicit($n + 1, DataType::TYPE_NUMERIC);

            foreach ($cells as $i => $value) {
                $col = Coordinate::stringFromColumnIndex($i + 2);
                $sheet->getCell($col . $row)->setValueExplicit($value, DataType::TYPE_STRING);
            }

            $textRows[] = [(string) ($n + 1), ...$cells];
        }

        $lastRow = count($records) + 1;

        // Look of the report's table: Times New Roman 11, thin borders on every cell,
        // centered horizontally and vertically, no wrap, no fill, black text, General number format.
        $sheet->getStyle("A1:{$lastCol}{$lastRow}")->applyFromArray([
            'font'      => ['name' => self::FONT_NAME, 'size' => self::FONT_SIZE, 'bold' => false, 'color' => ['rgb' => '000000']],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical'   => Alignment::VERTICAL_CENTER,
                'wrapText'   => false,
            ],
        ]);

        // Header row bold (as the report's header)
        $sheet->getStyle("A1:{$lastCol}1")->getFont()->setBold(true);

        // Column widths measured from the text: nothing is cut (header measured bold)
        foreach (ExcelColumnFit::fit(self::HEADERS, $textRows) as $i => $width) {
            $col = Coordinate::stringFromColumnIndex($i + 1);

            $sheet->getColumnDimension($col)->setWidth($width);

            // Excel cannot make a column wider than 255. If a text needs more than that, wrap that
            // column so the text is still fully visible (only an extreme Particulars can reach this).
            if ($width >= ExcelColumnFit::MAX_COLUMN_WIDTH) {
                $sheet->getStyle("{$col}2:{$col}{$lastRow}")->getAlignment()->setWrapText(true);
            }
        }

        // Header row stays visible while scrolling (the filter arrows are gone)
        $sheet->freezePane('A2');

        // Printing: landscape, all columns on one page width, header row on every page,
        // same margins as the Report of Checks Issued
        $setup = $sheet->getPageSetup();
        $setup->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        $setup->setFitToPage(true);
        $setup->setFitToWidth(1);
        $setup->setFitToHeight(0); // as many pages tall as needed
        $setup->setPrintArea("A1:{$lastCol}{$lastRow}");
        $setup->setRowsToRepeatAtTopByStartAndEnd(1, 1);
        $setup->setHorizontalCentered(true);

        $sheet->getPageMargins()
            ->setLeft(0.7)
            ->setRight(0.7)
            ->setTop(0.75)
            ->setBottom(0.75)
            ->setHeader(0.3)
            ->setFooter(0.3);

        $sheet->setSelectedCell('A1');

        return $spreadsheet;
    }
}

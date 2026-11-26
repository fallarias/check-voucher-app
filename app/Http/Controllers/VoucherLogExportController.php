<?php

namespace App\Http\Controllers;

use App\Models\AuditLogs;
use App\Models\Vouchers;
use App\Support\ExcelColumnFit;
use App\Support\SecurityLogger;
use App\Support\VoucherLogDurations;
use App\Support\VoucherLogSearch;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Excel export of the Voucher Logs page: ONE row per voucher, newest voucher first.
 *
 *   prepare   POST (useForm). The page sends the search text it is showing (the page itself only holds
 *             one page of rows, so it cannot send ids). The text is kept in the session under a
 *             one-time token, and the reply is Inertia::location(download url), so the browser starts
 *             a normal download.
 *   download  GET. Takes the search text out of the session (once), finds the matching vouchers on the
 *             server (App\Support\VoucherLogSearch, the same rule the page uses), builds the .xlsx,
 *             writes the security log entry and sends the file.
 *
 * Durations come from App\Support\VoucherLogDurations (the same code the logs page uses), which
 * uses the first log of each type of a voucher.
 *
 * Order: the voucher whose first "New Voucher" log is the newest comes first. Same time, or no
 * "New Voucher" log: the highest voucher id first (vouchers without that log come after the others).
 * The "#" column is numbered after sorting, so the newest voucher is 1.
 *
 * Look (made easy to read for older readers): Times New Roman, header 13 pt bold with a color per
 * column, data 12 pt black, every second data row striped, thin dark gray borders on every cell,
 * text centered horizontally and vertically, header row 32 pt, data rows 24 pt (a row grows only
 * when a text is too long for Excel's widest column and has to wrap). Column widths are measured
 * from the text at the new sizes (App\Support\ExcelColumnFit, which measures at 11 pt, scaled here).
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

    /** Text sizes in points. */
    private const HEADER_FONT_SIZE = 13;
    private const DATA_FONT_SIZE   = 12;

    /** ExcelColumnFit measures at this size (11 pt); widths are scaled from it. */
    private const MEASURED_FONT_SIZE = 11;

    /** Row heights in points. */
    private const HEADER_ROW_HEIGHT = 32;
    private const DATA_ROW_HEIGHT   = 24;

    /** Height of one extra wrapped line, and the padding above and below, for 12 pt text. */
    private const WRAP_LINE_HEIGHT = 16.5;
    private const WRAP_PADDING     = 7.5;

    /** Default font of the report template (column width units are based on it, so it stays 11). */
    private const DEFAULT_FONT_NAME = 'Aptos Narrow';
    private const DEFAULT_FONT_SIZE = 11;

    /** Colors (RGB, no #). */
    private const BORDER_COLOR = '6B6B6B';
    private const STRIPE_FILL  = 'DCE4F2';
    private const BLACK        = '000000';
    private const WHITE        = 'FFFFFF';

    /** Ids per query when many vouchers are loaded (MySQL allows at most 65,535 placeholders). */
    private const ID_CHUNK = 5000;

    /** Header colors per column index: [fill, text]. */
    private const HEADER_COLORS = [
        0 => ['14274E', self::WHITE], // A  #
        1 => ['14274E', self::WHITE], // B  Check Number
        2 => ['14274E', self::WHITE], // C  Check Date
        3 => ['14274E', self::WHITE], // D  DV No. Responsibility Center
        4 => ['14274E', self::WHITE], // E  Particulars
        5 => ['FFC857', self::BLACK], // F  Waiting Duration (amber)
        6 => ['9CC9FF', self::BLACK], // G  Processing Duration (light blue)
        7 => ['D9B8F2', self::BLACK], // H  For Advice Duration (light purple)
        8 => ['A8E6B8', self::BLACK], // I  Released (light green)
        9 => ['9B1C1C', self::WHITE], // J  Cancelled Date (dark red)
    ];

    public function prepare(Request $request)
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $search = trim((string) ($data['search'] ?? ''));

        // Refuse right away when nothing matches, so the page can show the message
        if (! VoucherLogSearch::query($search)->exists()) {
            throw ValidationException::withMessages([
                'search' => 'There are no vouchers to export.',
            ]);
        }

        $token = Str::random(40);

        // Only the latest pending export is kept for this login
        $request->session()->put('voucher_log_export', ['token' => $token, 'search' => $search]);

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

        $records = $this->records(VoucherLogSearch::voucherIds((string) ($pending['search'] ?? '')));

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
        // Oldest first, like the logs page, so "first log of each type" means the same thing.
        // Loaded in chunks of ids, then put back in id order.
        $logs = collect();
        foreach (array_chunk($ids, self::ID_CHUNK) as $chunk) {
            $logs = $logs->concat(AuditLogs::whereIn('voucher_id', $chunk)->orderBy('id')->get());
        }
        $logs = $logs->sortBy('id')->values();

        $times     = VoucherLogDurations::times($logs);
        $durations = VoucherLogDurations::forLogs($logs, $times);

        $vouchers = collect();
        foreach (array_chunk($logs->pluck('voucher_id')->unique()->values()->all(), self::ID_CHUNK) as $chunk) {
            $vouchers = $vouchers->concat(
                Vouchers::whereIn('id', $chunk)->get(['id', 'check_number', 'dv_number', 'particulars'])
            );
        }
        $vouchers = $vouchers->keyBy('id');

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

        // Same default font as the report template (column width units are based on it)
        $spreadsheet->getDefaultStyle()->getFont()->setName(self::DEFAULT_FONT_NAME)->setSize(self::DEFAULT_FONT_SIZE);

        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Voucher Logs');
        $sheet->getDefaultRowDimension()->setRowHeight(self::DATA_ROW_HEIGHT);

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

        // 1. Whole table: Times New Roman 12 pt black, thin dark gray borders on every cell,
        //    centered horizontally and vertically, no wrap, no fill.
        $sheet->getStyle("A1:{$lastCol}{$lastRow}")->applyFromArray([
            'font'      => ['name' => self::FONT_NAME, 'size' => self::DATA_FONT_SIZE, 'bold' => false, 'color' => ['rgb' => self::BLACK]],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDER_COLOR]]],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical'   => Alignment::VERTICAL_CENTER,
                'wrapText'   => false,
            ],
        ]);

        // 2. Stripe on every second data row (sheet rows 3, 5, 7, ...; row 2 stays white)
        for ($row = 3; $row <= $lastRow; $row += 2) {
            $sheet->getStyle("A{$row}:{$lastCol}{$row}")->getFill()
                ->setFillType(Fill::FILL_SOLID)
                ->getStartColor()->setRGB(self::STRIPE_FILL);
        }

        // 3. Header row: 13 pt bold, wrap on, centered, a fill and text color per column
        foreach (self::HEADERS as $i => $label) {
            $col = Coordinate::stringFromColumnIndex($i + 1);
            [$fill, $text] = self::HEADER_COLORS[$i];

            $sheet->getStyle($col . '1')->applyFromArray([
                'font'      => ['name' => self::FONT_NAME, 'size' => self::HEADER_FONT_SIZE, 'bold' => true, 'color' => ['rgb' => $text]],
                'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $fill]],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical'   => Alignment::VERTICAL_CENTER,
                    'wrapText'   => true,
                ],
            ]);
        }

        $sheet->getRowDimension(1)->setRowHeight(self::HEADER_ROW_HEIGHT);

        // 4. Column widths measured at the new sizes. ExcelColumnFit measures at 11 pt, so the header
        //    (measured bold) is scaled by 13/11 and the data by 12/11; the wider of the two wins.
        //    Padding is scaled too, which only makes the columns a little roomier, never too small.
        $headerWidths = ExcelColumnFit::fit(self::HEADERS, []);
        $dataWidths   = ExcelColumnFit::fit([], $textRows);

        $headerScale = self::HEADER_FONT_SIZE / self::MEASURED_FONT_SIZE;
        $dataScale   = self::DATA_FONT_SIZE / self::MEASURED_FONT_SIZE;

        $capped = []; // column index => true when the text needs more than Excel's widest column

        foreach (array_keys(self::HEADERS) as $i) {
            $col = Coordinate::stringFromColumnIndex($i + 1);
            $raw = max(
                ($headerWidths[$i] ?? 0.0) * $headerScale,
                ($dataWidths[$i] ?? 0.0) * $dataScale
            );

            $sheet->getColumnDimension($col)->setWidth(round(min(ExcelColumnFit::MAX_COLUMN_WIDTH, $raw), 2));

            // Excel cannot make a column wider than 255. If a text needs more than that, wrap that
            // column so the text is still fully visible (only an extreme Particulars can reach this).
            if ($raw > ExcelColumnFit::MAX_COLUMN_WIDTH) {
                $capped[$i] = true;
                $sheet->getStyle("{$col}2:{$col}{$lastRow}")->getAlignment()->setWrapText(true);
            }
        }

        // 5. Data row heights: 24 pt. A row whose text wraps (capped columns only) gets the height of
        //    its lines, so nothing is cut (a fixed height would not grow by itself).
        foreach ($textRows as $n => $cells) {
            $lines = 1;

            foreach (array_keys($capped) as $i) {
                $units = ExcelColumnFit::units((string) ($cells[$i] ?? ''), false) * $dataScale;
                $lines = max($lines, (int) ceil($units / ExcelColumnFit::MAX_COLUMN_WIDTH));
            }

            $height = $lines > 1
                ? max(self::DATA_ROW_HEIGHT, $lines * self::WRAP_LINE_HEIGHT + self::WRAP_PADDING)
                : self::DATA_ROW_HEIGHT;

            $sheet->getRowDimension($n + 2)->setRowHeight($height);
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

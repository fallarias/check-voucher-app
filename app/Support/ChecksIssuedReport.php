<?php

namespace App\Support;

use Carbon\CarbonInterface;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Builds the "Report of Checks Issued" workbook from the template
 * resources/templates/Report_of_Checks_Issued.xlsx (Sheet1, A1:G38 = one page).
 *
 * Page 1 is the template itself. Every further page is a copy of rows 1-38
 * (same merges, borders, fonts, number formats, row heights) placed directly
 * below the previous one: page 2 starts at row 39, page 3 at row 77, and so on.
 *
 * Column widths are NEVER changed: they stay exactly as in the template
 * (D = Payee, E:F merged = Nature of Payment). A Payee or a Nature of Payment that
 * does not fit its cell wraps onto the next line (wrap text is on, text stays centered)
 * and the row height is set by hand: 14.5 pt per line (Excel cannot auto-fit
 * merged cells, so it has to be done here).
 *
 * Each record is a plain array:
 *   date       string 'Y-m-d'   check date
 *   check_no   string
 *   dv_number  string
 *   payee      string
 *   nature     string           nature of payment (the voucher's particulars)
 *   amount     float            new_amount if set, otherwise amount
 *   cancelled  bool             the DV No., Payee, Nature of Payment and Amount columns read
 *                               "Cancelled"; Date and Check No. keep their real values;
 *                               a cancelled row adds nothing to the page total
 */
class ChecksIssuedReport
{
    public const TEMPLATE = 'resources/templates/Report_of_Checks_Issued.xlsx';

    public const PAGE_ROWS      = 38; // rows of one page, exactly like the template
    public const FIRST_DATA_ROW = 10;
    public const DATA_ROWS      = 21; // rows 10-30 of every page
    public const TOTAL_ROW      = 31;

    /** Text written in the 4 columns of a cancelled row. */
    private const CANCELLED_TEXT = 'Cancelled';

    /**
     * Print: Legal (8.5 x 13 in), landscape. 75% is the normal scale; it is only lowered when a
     * page would not fit the paper (see printScale), so no column is ever cut off.
     * "Fit to" is not used on purpose: Excel ignores manual page breaks when it is on, and the
     * page break every 38 rows must stay.
     */
    public const PRINT_SCALE = 75;

    /** Legal landscape, in inches. */
    private const PAPER_LONG_IN  = 13.0; // paper width in landscape
    private const PAPER_SHORT_IN = 8.5;  // paper height in landscape

    /** The scale is kept 2% under the exact fit, so rounding in Excel never pushes a column or row to the next page. */
    private const FIT_SAFETY = 0.98;

    private const COLUMNS = ['A', 'B', 'C', 'D', 'E', 'F', 'G'];

    /** Width used when a column has none (Excel's default). */
    private const DEFAULT_COLUMN_WIDTH = 8.43;

    /** Row heights in points: the template's default row, and one wrapped line (2 lines = 29). No extra padding. */
    private const DEFAULT_ROW_HEIGHT = 14.5;
    private const LINE_HEIGHT        = 14.5;

    /**
     * LINE ESTIMATE: the ONE number to adjust is PX_PER_UNIT.
     *
     * lineCount() decides where a text wraps. It measures every letter of Times New Roman 11 pt
     * (14.667 px per em at 100%) with its own width from the TNR table below, rounded to whole pixels
     * like Excel draws it, so narrow letters (i, l, t, f, r, space) take less room than wide ones
     * (m, w, capitals). The room of a cell is  column width (units) x PX_PER_UNIT  pixels of text,
     * i.e. D (36) = 282 px and E:F (48.09) = 377 px. No text, payee or length is built into the code.
     *
     * Calibrated on real exports (E:F): up to 374 px stays on ONE line ("Payment for security services
     * for the month of September 2026"), 379 px wraps ("Payment for janitorial supplies for the month
     * of September 2026"). 7.84 sits just under the wrapping side, so a text close to the limit stays
     * on one line. A row that is slightly off: raise it (e.g. 7.9) if a row is too tall for a text that
     * fits one line in Excel, lower it (e.g. 7.8) if the second line of a wrapped text is cut off.
     */
    private const PX_PER_UNIT = 7.84;
    private const FONT_PX     = 14.667;

    /** Pixels per column character when the column widths are converted to inches (widest case, Calibri 11). */
    private const WORST_PX_PER_CHAR = 7.0;

    /** Times New Roman advance widths per 1000 em, ASCII 32-126 (the Times-Roman metrics). */
    private const TNR = [
        32 => 250, 33 => 333, 34 => 408, 35 => 500, 36 => 500, 37 => 833, 38 => 778, 39 => 333, 40 => 333, 41 => 333,
        42 => 500, 43 => 564, 44 => 250, 45 => 333, 46 => 250, 47 => 278, 48 => 500, 49 => 500, 50 => 500, 51 => 500,
        52 => 500, 53 => 500, 54 => 500, 55 => 500, 56 => 500, 57 => 500, 58 => 278, 59 => 278, 60 => 564, 61 => 564,
        62 => 564, 63 => 444, 64 => 921, 65 => 722, 66 => 667, 67 => 667, 68 => 722, 69 => 611, 70 => 556, 71 => 722,
        72 => 722, 73 => 333, 74 => 389, 75 => 722, 76 => 611, 77 => 889, 78 => 722, 79 => 722, 80 => 556, 81 => 722,
        82 => 667, 83 => 556, 84 => 611, 85 => 722, 86 => 722, 87 => 944, 88 => 722, 89 => 722, 90 => 611, 91 => 333,
        92 => 278, 93 => 333, 94 => 469, 95 => 500, 96 => 333, 97 => 444, 98 => 500, 99 => 444, 100 => 500, 101 => 444,
        102 => 333, 103 => 500, 104 => 500, 105 => 278, 106 => 278, 107 => 500, 108 => 278, 109 => 778, 110 => 500,
        111 => 500, 112 => 500, 113 => 500, 114 => 333, 115 => 389, 116 => 278, 117 => 500, 118 => 500, 119 => 722,
        120 => 500, 121 => 500, 122 => 444, 123 => 480, 124 => 200, 125 => 480, 126 => 541,
    ];

    /** @param array<int, array<string, mixed>> $records already sorted */
    public static function build(array $records, string $fundName, CarbonInterface $from, CarbonInterface $to): Spreadsheet
    {
        $spreadsheet = IOFactory::load(base_path(self::TEMPLATE));
        $ws          = $spreadsheet->getSheet(0);

        $chunks = array_chunk(array_values($records), self::DATA_ROWS);
        $pages  = max(1, count($chunks));

        $blueprint = self::blueprint($ws);

        // 1. Stack the extra pages (copies of rows 1-38 of the template)
        for ($p = 1; $p < $pages; $p++) {
            self::copyPage($ws, $blueprint, $p * self::PAGE_ROWS);
        }

        // 2. Fill every page (column widths are not touched; long texts wrap and the row grows)
        $period = self::period($from, $to);

        for ($p = 0; $p < $pages; $p++) {
            self::fillPage($ws, $blueprint, $p, $pages, $chunks[$p] ?? [], $fundName, $period);
        }

        // 3. Printing: one page = one 38-row block, Legal landscape
        $lastRow = $pages * self::PAGE_ROWS;

        for ($p = 1; $p < $pages; $p++) {
            $ws->setBreak('A' . ($p * self::PAGE_ROWS), Worksheet::BREAK_ROW);
        }

        $setup = $ws->getPageSetup();
        $setup->setPaperSize(PageSetup::PAPERSIZE_LEGAL);
        $setup->setPrintArea('A1:G' . $lastRow);
        $setup->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        $setup->setFitToPage(false);
        $setup->setScale(self::printScale($ws, $pages));
        $setup->setHorizontalCentered(true);

        $ws->setSelectedCell('A1');

        return $spreadsheet;
    }

    /**
     * Print scale in percent: PRINT_SCALE (75), or lower only when needed so that
     *  - all seven columns fit the width of a Legal landscape page, and
     *  - the tallest 38-row block (rows that wrapped are taller) still fits ONE page,
     *    so the page break every 38 rows stays the only page break.
     * With the template widths and no or little wrapping this is 75.
     */
    private static function printScale(Worksheet $ws, int $pages): int
    {
        $margins = $ws->getPageMargins();

        // Width of the seven columns in pixels (worst case) -> inches
        $px = 0.0;
        foreach (self::COLUMNS as $col) {
            $px += self::columnWidth($ws, $col) * self::WORST_PX_PER_CHAR + 5;
        }

        $availWidth = (self::PAPER_LONG_IN - $margins->getLeft() - $margins->getRight()) * 96;
        $byWidth    = (int) floor(100 * $availWidth / $px * self::FIT_SAFETY);

        // Height of the tallest 38-row block in points
        $default = $ws->getDefaultRowDimension()->getRowHeight();
        $default = $default > 0 ? (float) $default : self::DEFAULT_ROW_HEIGHT;

        $tallest = 0.0;
        for ($p = 0; $p < $pages; $p++) {
            $height = 0.0;

            for ($r = 1; $r <= self::PAGE_ROWS; $r++) {
                $h = $ws->getRowDimension($p * self::PAGE_ROWS + $r)->getRowHeight();
                $height += $h > 0 ? (float) $h : $default;
            }

            $tallest = max($tallest, $height);
        }

        $availHeight = (self::PAPER_SHORT_IN - $margins->getTop() - $margins->getBottom()) * 72;
        $byHeight    = (int) floor(100 * $availHeight / $tallest * self::FIT_SAFETY);

        return (int) max(10, min(self::PRINT_SCALE, $byWidth, $byHeight));
    }

    private static function columnWidth(Worksheet $ws, string $col): float
    {
        $w = (float) $ws->getColumnDimension($col)->getWidth();

        return $w > 0 ? $w : self::DEFAULT_COLUMN_WIDTH;
    }

    /** "October 23-30, 2026" / "October 23 - November 25, 2026" (days padded like the template: 07) */
    public static function period(CarbonInterface $from, CarbonInterface $to): string
    {
        if ($from->isSameDay($to)) {
            return $from->format('F d, Y');
        }

        if ($from->year === $to->year && $from->month === $to->month) {
            return $from->format('F d') . '-' . $to->format('d, Y');
        }

        if ($from->year === $to->year) {
            return $from->format('F d') . ' - ' . $to->format('F d, Y');
        }

        return $from->format('F d, Y') . ' - ' . $to->format('F d, Y');
    }

    public static function sheetCount(int $records): int
    {
        return max(1, (int) ceil($records / self::DATA_ROWS));
    }

    /* ------------------------------------------------------------------ */

    /**
     * How many lines this text needs in a cell that is $widthUnits wide (Times New Roman 11).
     * Words are kept whole: only the word(s) that no longer fit go to the next line. A text that
     * just fits stays on ONE line. A single word longer than a whole line is broken by letters
     * (Excel does the same). A line break typed in the text counts as a new line.
     */
    private static function lineCount(string $text, float $widthUnits): int
    {
        $room = (int) floor($widthUnits * self::PX_PER_UNIT); // pixels of text that fit one line

        if ($room <= 0) {
            return 1;
        }

        $space = self::charPx(' ');
        $lines = 0;

        foreach (preg_split('/\R/u', $text) ?: [''] as $paragraph) {
            $lines++; // this paragraph starts on a new line
            $used = 0;

            foreach (preg_split('/\s+/u', trim($paragraph), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $w = self::textPx($word);

                if ($used > 0) {
                    if ($used + $space + $w <= $room) {
                        $used += $space + $w;
                        continue;
                    }

                    $lines++; // the word goes to the next line
                    $used = 0;
                }

                if ($w <= $room) {
                    $used = $w;
                    continue;
                }

                // longer than a whole line: break it by letters
                foreach (mb_str_split($word) as $ch) {
                    $cw = self::charPx($ch);

                    if ($used > 0 && $used + $cw > $room) {
                        $lines++;
                        $used = 0;
                    }

                    $used += $cw;
                }
            }
        }

        return max(1, $lines);
    }

    /** Width of a text in whole pixels, letter by letter. */
    private static function textPx(string $text): int
    {
        $px = 0;

        foreach (mb_str_split($text) as $ch) {
            $px += self::charPx($ch);
        }

        return $px;
    }

    /** Width of one letter in whole pixels (its proportional width, rounded like Excel draws it). */
    private static function charPx(string $ch): int
    {
        return (int) round(self::charWidth($ch) * self::FONT_PX / 1000);
    }

    private static function charWidth(string $ch): int
    {
        $code = mb_ord($ch);

        if (isset(self::TNR[$code])) {
            return self::TNR[$code];
        }

        // accented letters (ñ, Ñ, é ...): use the width of the plain letter
        if (class_exists(\Normalizer::class)) {
            $base = \Normalizer::normalize($ch, \Normalizer::FORM_D);

            if ($base !== false && $base !== '' && isset(self::TNR[mb_ord($base)])) {
                return self::TNR[mb_ord($base)];
            }
        }

        return 944; // anything else: as wide as the widest letter (W), so it can only err on the safe side
    }

    /* ------------------------------------------------------------------ */

    /**
     * Everything one page of the template holds: per cell the style index and text,
     * the merged ranges and the row heights.
     */
    private static function blueprint(Worksheet $ws): array
    {
        $cells = [];

        for ($r = 1; $r <= self::PAGE_ROWS; $r++) {
            foreach (self::COLUMNS as $col) {
                $cell = $ws->getCell($col . $r);

                $cells[$col . $r] = [
                    'col'   => $col,
                    'row'   => $r,
                    'xf'    => $cell->getXfIndex(),
                    'value' => $cell->getValue(),
                ];
            }
        }

        $merges = [];
        foreach (array_keys($ws->getMergeCells()) as $range) {
            if (preg_match('/^([A-Z]+)(\d+):([A-Z]+)(\d+)$/', $range, $m) && (int) $m[4] <= self::PAGE_ROWS) {
                $merges[] = [$m[1], (int) $m[2], $m[3], (int) $m[4]];
            }
        }

        $heights = [];
        for ($r = 1; $r <= self::PAGE_ROWS; $r++) {
            $h = $ws->getRowDimension($r)->getRowHeight();
            if ($h !== null && $h > 0) {
                $heights[$r] = $h;
            }
        }

        return compact('cells', 'merges', 'heights');
    }

    /** Is this template cell part of the changing area (data rows and the total)? */
    private static function isDataCell(string $col, int $row): bool
    {
        $inRows = $row >= self::FIRST_DATA_ROW && $row < self::FIRST_DATA_ROW + self::DATA_ROWS;

        return ($inRows && in_array($col, ['A', 'B', 'C', 'D', 'E', 'G'], true))
            || ($row === self::TOTAL_ROW && $col === 'G');
    }

    private static function copyPage(Worksheet $ws, array $blueprint, int $offset): void
    {
        foreach ($blueprint['cells'] as $c) {
            $target = $ws->getCell($c['col'] . ($c['row'] + $offset));
            $target->setXfIndex($c['xf']);

            if ($c['value'] !== null && $c['value'] !== '' && ! self::isDataCell($c['col'], $c['row'])) {
                $target->setValueExplicit((string) $c['value'], DataType::TYPE_STRING);
            }
        }

        foreach ($blueprint['merges'] as [$c1, $r1, $c2, $r2]) {
            $ws->mergeCells($c1 . ($r1 + $offset) . ':' . $c2 . ($r2 + $offset));
        }

        foreach ($blueprint['heights'] as $r => $h) {
            $ws->getRowDimension($r + $offset)->setRowHeight($h);
        }
    }

    private static function fillPage(
        Worksheet $ws,
        array $blueprint,
        int $page,
        int $pages,
        array $records,
        string $fundName,
        string $period
    ): void {
        $o = $page * self::PAGE_ROWS;

        $text = fn (string $coord, string $value) => $ws->getCell($coord)->setValueExplicit($value, DataType::TYPE_STRING);

        // Header: period, fund (exactly as typed; the template keeps it bold), certification, page number
        $text('A' . (2 + $o), $period);
        $text('B' . (5 + $o), $fundName);

        $certification = (string) $blueprint['cells']['A33']['value'];
        $text('A' . (33 + $o), str_replace('______', (string) $pages, $certification));

        $pageLabel = (string) $blueprint['cells']['E37']['value'];
        $text('E' . (37 + $o), preg_replace('/Page\s*\d+/', sprintf('Page %02d', $page + 1), $pageLabel));

        // Data rows: empty first (page 1 still holds the template's sample rows)
        for ($i = 0; $i < self::DATA_ROWS; $i++) {
            $row = self::FIRST_DATA_ROW + $i + $o;

            foreach (['A', 'B', 'C', 'D', 'E', 'G'] as $col) {
                $ws->getCell($col . $row)->setValueExplicit(null, DataType::TYPE_NULL);
            }
        }

        // Style of the changing area (everything else of the template's look stays as it is):
        //  - Payee (D) and Nature of Payment (E:F merged): wrap text on, still centered
        //  - Amount (G, and the total): centered. The template's accounting format pads the number to
        //    one side with "* ", which cannot be centered, so the same 2-decimal format is used without it.
        $firstData = self::FIRST_DATA_ROW + $o;
        $lastData  = self::FIRST_DATA_ROW + self::DATA_ROWS - 1 + $o;

        $ws->getStyle("D{$firstData}:E{$lastData}")->getAlignment()
            ->setWrapText(true)
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
            ->setVertical(Alignment::VERTICAL_CENTER);

        $amounts = "G{$firstData}:G" . (self::TOTAL_ROW + $o);
        $ws->getStyle($amounts)->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
            ->setVertical(Alignment::VERTICAL_CENTER);
        $ws->getStyle($amounts)->getNumberFormat()->setFormatCode('#,##0.00');

        // Template widths, never widened: D alone, and E + F together (merged)
        $payeeWidth  = self::columnWidth($ws, 'D');
        $natureWidth = self::columnWidth($ws, 'E') + self::columnWidth($ws, 'F');

        // This page's own total: only its amounts, nothing from earlier pages, cancelled adds nothing
        $total = 0.0;

        foreach ($records as $i => $rec) {
            $row       = self::FIRST_DATA_ROW + $i + $o;
            $cancelled = ! empty($rec['cancelled']);

            [$y, $m, $d] = array_map('intval', explode('-', substr((string) $rec['date'], 0, 10)));
            $ws->getCell('A' . $row)->setValueExplicit(Date::formattedPHPToExcel($y, $m, $d), DataType::TYPE_NUMERIC);

            $ws->getCell('B' . $row)->setValueExplicit((string) $rec['check_no'], DataType::TYPE_STRING);

            if ($cancelled) {
                // DV No., Payee, Nature of Payment and Amount read "Cancelled" (text only, not summed)
                foreach (['C', 'D', 'E', 'G'] as $col) {
                    $ws->getCell($col . $row)->setValueExplicit(self::CANCELLED_TEXT, DataType::TYPE_STRING);
                }
                continue;
            }

            $ws->getCell('C' . $row)->setValueExplicit((string) $rec['dv_number'], DataType::TYPE_STRING);
            $ws->getCell('D' . $row)->setValueExplicit((string) $rec['payee'], DataType::TYPE_STRING);
            $ws->getCell('E' . $row)->setValueExplicit((string) $rec['nature'], DataType::TYPE_STRING);
            $ws->getCell('G' . $row)->setValueExplicit(round((float) $rec['amount'], 2), DataType::TYPE_NUMERIC);

            $total += round((float) $rec['amount'], 2);

            // Row height by hand: the larger line count of Payee and Nature, 14.5 pt per line (2 lines = 29).
            // One line keeps the template's row height (14.5) untouched, with no extra padding.
            $lines = max(
                self::lineCount((string) $rec['payee'], $payeeWidth),
                self::lineCount((string) $rec['nature'], $natureWidth)
            );

            if ($lines > 1) {
                $ws->getRowDimension($row)->setRowHeight($lines * self::LINE_HEIGHT);
            }
        }

        $ws->getCell('G' . (self::TOTAL_ROW + $o))
            ->setValueExplicit(round($total, 2), DataType::TYPE_NUMERIC);
    }
}

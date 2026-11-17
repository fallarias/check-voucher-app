<?php

namespace App\Support;

/**
 * Column widths that fit the longest text, for sheets written in Times New Roman 11.
 *
 * The measuring rules are the same as the private ones in ChecksIssuedReport (which stays
 * unchanged): Times-Roman advance widths, one "character" = 6 pixels (the narrowest case),
 * 14 px of padding and 4% of safety. This class adds the Times-Bold widths, so a bold header
 * is measured as bold.
 *
 * Used by VoucherLogExportController.
 */
class ExcelColumnFit
{
    /** Excel's largest column width. */
    public const MAX_COLUMN_WIDTH = 255;

    /** Smallest width a column gets (the "#" column has very short text). */
    public const MIN_COLUMN_WIDTH = 6;

    private const PX_PER_CHAR = 6.0;
    private const FONT_PX     = 14.667; // 11 pt
    private const PAD_PX      = 14.0;
    private const SAFETY      = 1.04;

    /** Times New Roman (Times-Roman metrics) advance widths per 1000 em, ASCII 32-126. */
    private const REGULAR = [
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

    /** Times New Roman Bold (Times-Bold metrics) advance widths per 1000 em, ASCII 32-126. */
    private const BOLD = [
        32 => 250, 33 => 333, 34 => 555, 35 => 500, 36 => 500, 37 => 1000, 38 => 833, 39 => 278, 40 => 333, 41 => 333,
        42 => 500, 43 => 570, 44 => 250, 45 => 333, 46 => 250, 47 => 278, 48 => 500, 49 => 500, 50 => 500, 51 => 500,
        52 => 500, 53 => 500, 54 => 500, 55 => 500, 56 => 500, 57 => 500, 58 => 333, 59 => 333, 60 => 570, 61 => 570,
        62 => 570, 63 => 500, 64 => 930, 65 => 722, 66 => 667, 67 => 722, 68 => 722, 69 => 667, 70 => 611, 71 => 778,
        72 => 778, 73 => 389, 74 => 500, 75 => 778, 76 => 667, 77 => 944, 78 => 722, 79 => 778, 80 => 611, 81 => 778,
        82 => 722, 83 => 556, 84 => 667, 85 => 722, 86 => 722, 87 => 1000, 88 => 722, 89 => 722, 90 => 667, 91 => 333,
        92 => 278, 93 => 333, 94 => 581, 95 => 500, 96 => 333, 97 => 500, 98 => 556, 99 => 444, 100 => 556, 101 => 444,
        102 => 333, 103 => 500, 104 => 556, 105 => 278, 106 => 333, 107 => 556, 108 => 278, 109 => 833, 110 => 556,
        111 => 500, 112 => 556, 113 => 556, 114 => 444, 115 => 389, 116 => 333, 117 => 556, 118 => 500, 119 => 722,
        120 => 500, 121 => 500, 122 => 444, 123 => 394, 124 => 220, 125 => 394, 126 => 520,
    ];

    /**
     * One width per column: the widest of the header (measured bold) and every data cell
     * (measured regular), never below MIN_COLUMN_WIDTH and never above MAX_COLUMN_WIDTH.
     * A column that comes back as MAX_COLUMN_WIDTH may still be too narrow for its longest text.
     *
     * @param  array<int, string>             $headers  header labels, one per column
     * @param  array<int, array<int, string>> $rows     data rows, cells in the same column order
     * @return array<int, float>                         column index (0-based) => width
     */
    public static function fit(array $headers, array $rows): array
    {
        $widths = [];

        foreach (array_values($headers) as $i => $label) {
            $widths[$i] = self::units((string) $label, true);
        }

        foreach ($rows as $cells) {
            foreach (array_values($cells) as $i => $text) {
                $units = self::units((string) $text, false);

                if ($units > ($widths[$i] ?? 0.0)) {
                    $widths[$i] = $units;
                }
            }
        }

        return array_map(
            fn (float $w) => round(min(self::MAX_COLUMN_WIDTH, max(self::MIN_COLUMN_WIDTH, $w)), 2),
            $widths
        );
    }

    /** Width in Excel column units that one line of this text needs (Times New Roman 11). */
    public static function units(string $text, bool $bold = false): float
    {
        $em = 0.0;

        foreach (mb_str_split($text) as $ch) {
            $em += self::charWidth($ch, $bold);
        }

        return round((($em / 1000) * self::FONT_PX * self::SAFETY + self::PAD_PX) / self::PX_PER_CHAR, 2);
    }

    private static function charWidth(string $ch, bool $bold): int
    {
        $table = $bold ? self::BOLD : self::REGULAR;
        $code  = mb_ord($ch);

        if (isset($table[$code])) {
            return $table[$code];
        }

        // accented letters (ñ, Ñ, é ...): use the width of the plain letter
        if (class_exists(\Normalizer::class)) {
            $base = \Normalizer::normalize($ch, \Normalizer::FORM_D);

            if ($base !== false && $base !== '' && isset($table[mb_ord($base)])) {
                return $table[mb_ord($base)];
            }
        }

        return $bold ? 1000 : 944; // anything else: as wide as the widest letter (W), so it can only err on the safe side
    }
}

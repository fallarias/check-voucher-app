<?php

namespace App\Support;

class Names
{
    /** "juan dela cruz iii" -> "Juan Dela Cruz III" (replaces nameCase() from the PHP version) */
    public static function title(?string $s): string
    {
        $s = mb_convert_case(trim((string) $s), MB_CASE_TITLE, 'UTF-8');

        // keep roman-numeral suffixes in capitals (II, III, IV)
        return preg_replace_callback('/\b(Ii|Iii|Iv)\b/', fn ($m) => strtoupper($m[1]), $s);
    }
}

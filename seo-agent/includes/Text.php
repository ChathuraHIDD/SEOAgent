<?php

namespace SEOAgent;

/**
 * Language-agnostic text helpers (work for Latin, Cyrillic, Arabic, Sinhala, Tamil, CJK …).
 */
final class Text
{
    public static function plain(string $html): string
    {
        $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html);
        $text = html_entity_decode(wp_strip_all_tags(strip_shortcodes($html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /** Approximate word count. CJK scripts (no spaces) count ~2 characters per word. */
    public static function words(string $html): int
    {
        $text = self::plain($html);
        if ($text === '') {
            return 0;
        }
        $cjk = preg_match_all('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}]/u', $text);
        $rest = preg_replace('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}]/u', ' ', $text);
        $tokens = preg_split('/[\s\p{P}]+/u', $rest, -1, PREG_SPLIT_NO_EMPTY);
        return count($tokens) + (int) ceil($cjk / 2);
    }

    /** 64-bit SimHash of word 3-shingles, for near-duplicate detection. */
    public static function simhash(string $html): int
    {
        $tokens = preg_split('/[\s\p{P}]+/u', mb_strtolower(self::plain($html)), -1, PREG_SPLIT_NO_EMPTY);
        $v = array_fill(0, 64, 0);
        $n = count($tokens);
        for ($i = 0; $i + 2 < $n; $i++) {
            $h = unpack('J', substr(md5($tokens[$i] . ' ' . $tokens[$i + 1] . ' ' . $tokens[$i + 2], true), 0, 8))[1];
            for ($b = 0; $b < 64; $b++) {
                $v[$b] += (($h >> $b) & 1) ? 1 : -1;
            }
        }
        $hash = 0;
        for ($b = 0; $b < 64; $b++) {
            if ($v[$b] > 0) {
                $hash |= (1 << $b);
            }
        }
        return $hash;
    }

    public static function hamming(int $a, int $b): int
    {
        // Count bits with shifts: "$x & ($x - 1)" overflows to float when the sign bit is set.
        $x = $a ^ $b;
        $c = 0;
        for ($i = 0; $i < 64; $i++) {
            $c += ($x >> $i) & 1;
        }
        return $c;
    }

    public static function truncate(string $s, int $chars): string
    {
        return mb_strlen($s) > $chars ? mb_substr($s, 0, $chars) . '…' : $s;
    }
}

<?php

namespace SEOAgentApp;

/**
 * Language-agnostic text helpers (Latin, Cyrillic, Arabic, Sinhala, Tamil, CJK …).
 */
final class Text
{
    public static function plain(string $html): string
    {
        $html = preg_replace('#<(script|style|noscript)\b[^>]*>.*?</\1>#is', ' ', $html);
        $html = preg_replace('/\[[^\]]+\]/', ' ', $html); // shortcodes
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    public static function clean(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** Approximate word count. CJK scripts (no spaces) count ~2 characters per word. */
    public static function words(string $html): int
    {
        $text = self::plain($html);
        if ($text === '') {
            return 0;
        }
        $cjk = '[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}]';
        $n = preg_match_all("/$cjk/u", $text);
        $rest = preg_replace("/$cjk/u", ' ', $text);
        return count(preg_split('/[\s\p{P}]+/u', $rest, -1, PREG_SPLIT_NO_EMPTY)) + (int) ceil($n / 2);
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

    public static function normalizeUrl(string $url): string
    {
        $url = (string) strtok($url, '#');
        return mb_substr(strtolower(rtrim($url, '/')), 0, 700);
    }

    public static function host(string $url): string
    {
        return preg_replace('#^www\.#', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    }

    public static function lines(string $s): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $s))));
    }
}

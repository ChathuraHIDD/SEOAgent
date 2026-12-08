<?php

namespace SEOAgentApp\Web;

use SEOAgentApp\App;

/**
 * Layout and small HTML helpers.
 */
final class View
{
    public static function h(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function page(string $title, callable $body, bool $nav = true): void
    {
        header('Content-Type: text/html; charset=utf-8');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: same-origin');
        $flash = $_SESSION['flash'] ?? '';
        unset($_SESSION['flash']);
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
        echo '<title>' . self::h($title) . ' · SEO Agent</title><style>' . self::css() . '</style></head><body>';
        if ($nav) {
            echo '<header><a class="logo" href="?">SEO Agent</a><nav><a href="?">Websites</a><a href="?r=add">Add website</a><a href="?r=settings">Settings</a><a href="?r=logout">Sign out</a></nav></header>';
        }
        echo '<main>';
        if ($flash) {
            echo '<div class="flash">' . self::h($flash) . '</div>';
        }
        $body();
        echo '</main><footer>SEO Agent ' . App::VERSION . '</footer></body></html>';
    }

    public static function button(string $csrf, string $action, string $label, array $fields = [], string $class = '', string $confirm = ''): string
    {
        $html = '<form method="post" class="inline"' . ($confirm ? ' onsubmit="return confirm(\'' . self::h($confirm) . '\')"' : '') . '>'
            . '<input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="' . self::h($action) . '">';
        foreach ($fields as $k => $v) {
            $html .= '<input type="hidden" name="' . self::h((string) $k) . '" value="' . self::h((string) $v) . '">';
        }
        return $html . '<button class="' . self::h($class) . '">' . self::h($label) . '</button></form>';
    }

    /** Password-style input that never echoes the stored secret back to the browser. */
    public static function secret(string $key, string $label, string $help, bool $textarea = false): void
    {
        $set = (string) App::setting($key) !== '';
        $ph = $set ? '•••••••• saved – paste a new value to replace' : '';
        echo '<label>' . self::h($label);
        echo $textarea
            ? '<textarea name="' . $key . '" rows="3" placeholder="' . self::h($ph) . '" autocomplete="off"></textarea>'
            : '<input type="password" name="' . $key . '" placeholder="' . self::h($ph) . '" autocomplete="off">';
        echo '<span class="help">' . $help . ($set ? ' <label class="inline-check"><input type="checkbox" name="clear_' . $key . '" value="1"> remove</label>' : '') . '</span></label>';
    }

    public static function ago(?string $utc): string
    {
        if (!$utc) {
            return '–';
        }
        $d = time() - strtotime($utc . ' UTC');
        return match (true) {
            $d < 60 => 'just now',
            $d < 3600 => floor($d / 60) . ' min ago',
            $d < 86400 => floor($d / 3600) . ' h ago',
            default => floor($d / 86400) . ' d ago',
        };
    }

    private static function css(): string
    {
        return <<<CSS
:root{--bg:#f6f7f9;--card:#fff;--ink:#1d2330;--muted:#667085;--line:#e4e7ec;--brand:#2f5bea;--ok:#0f8a4b;--err:#c4320a;--warn:#b54708}
*{box-sizing:border-box}body{margin:0;font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:var(--bg);color:var(--ink)}
header{display:flex;justify-content:space-between;align-items:center;padding:14px 28px;background:#111827;color:#fff}header a{color:#fff;text-decoration:none;margin-left:18px;opacity:.85}
.logo{font-weight:700;margin:0!important;opacity:1!important}main{max-width:1180px;margin:0 auto;padding:24px}footer{text-align:center;color:var(--muted);font-size:12px;padding:24px}
h1{margin:.2em 0 .4em;font-size:26px}h2{font-size:18px;margin:.2em 0 .6em}h3{font-size:15px;margin:1.2em 0 .4em}a{color:var(--brand)}
.card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:20px;margin:0 0 16px}.narrow{max-width:420px;margin:60px auto}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:16px}.site{display:block;color:inherit;text-decoration:none}.site:hover{border-color:var(--brand)}
.row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}.between{justify-content:space-between}.two{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.stats{display:flex;gap:16px;flex-wrap:wrap;font-size:13px;color:var(--muted)}.stats b{color:var(--ink);font-size:16px}
.tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;margin-bottom:16px}.tile{background:#fff;border:1px solid var(--line);border-radius:12px;padding:14px}.tile b{display:block;font-size:22px}
.up{color:var(--ok)}.down{color:var(--err)}.muted{color:var(--muted)}.small{font-size:13px}.ok{color:var(--ok)}.err{color:var(--err)}
label{display:block;margin:0 0 12px;font-weight:600;font-size:14px}input,select,textarea{display:block;width:100%;margin-top:4px;padding:9px 11px;border:1px solid #cfd4dc;border-radius:8px;font:inherit;font-weight:400;background:#fff}
input[type=checkbox]{display:inline;width:auto;margin:0 6px 0 0}.inline-check{display:inline;font-weight:400}.help{display:block;font-weight:400;color:var(--muted);font-size:12.5px;margin-top:4px}
button,.btn{display:inline-block;background:var(--brand);color:#fff;border:0;border-radius:8px;padding:9px 16px;font:inherit;font-weight:600;cursor:pointer;text-decoration:none}
button.secondary,.btn.secondary{background:#fff;color:var(--ink);border:1px solid #cfd4dc}button.danger{background:var(--err)}button.big,.big{padding:12px 22px;font-size:16px}button.small{padding:5px 10px;font-size:13px}
form.inline{display:inline}.pill{padding:4px 10px;border-radius:99px;font-size:12px;font-weight:600}.pill.on{background:#dcfae6;color:var(--ok)}.pill.off{background:#f2f4f7;color:var(--muted)}
.badge{background:var(--err);color:#fff;border-radius:99px;padding:0 7px;font-size:12px}.tabs{display:flex;gap:4px;border-bottom:1px solid var(--line);margin:16px 0 20px;flex-wrap:wrap}
.tabs a{padding:9px 14px;text-decoration:none;color:var(--muted);border-bottom:2px solid transparent}.tabs a.active{color:var(--ink);border-color:var(--brand);font-weight:600}
table{width:100%;border-collapse:collapse;background:#fff;border:1px solid var(--line);border-radius:12px;overflow:hidden}th,td{padding:10px 12px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top;font-size:14px}th{background:#f9fafb;font-size:12px;text-transform:uppercase;color:var(--muted)}
.val{white-space:pre-wrap;word-break:break-word;max-height:220px;overflow:auto;font-size:13px;background:#f9fafb;border-radius:6px;padding:8px;margin:2px 0}.old{color:var(--muted);text-decoration:line-through}.new{background:#ecfdf3}
.sev-high{color:var(--err);font-weight:600}.sev-medium{color:var(--warn);font-weight:600}.sev-low{color:var(--muted)}
.notice{background:#fffaeb;border:1px solid #fedf89;padding:12px 16px;border-radius:10px;margin-bottom:16px}.flash{background:#ecfdf3;border:1px solid #abefc6;padding:12px 16px;border-radius:10px;margin-bottom:16px}
code{background:#f2f4f7;padding:1px 5px;border-radius:4px;font-size:13px}.cols{display:grid;grid-template-columns:1.2fr 1fr;gap:16px}@media(max-width:900px){.cols,.two{grid-template-columns:1fr}}
CSS;
    }
}

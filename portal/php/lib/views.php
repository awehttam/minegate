<?php
defined('MINEGATE') or exit;

function e($s): string { return htmlspecialchars((string)($s ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

const MG_CSS = <<<'CSS'
:root{--bg:#14171c;--card:#1d222a;--line:#2d3440;--fg:#e8ecf1;--mut:#97a1b0;--ac:#5ac05a;--acd:#3f9a3f;--bad:#e5645a}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--fg);font:16px/1.5 system-ui,Segoe UI,sans-serif;display:flex;justify-content:center;padding:24px}
main{width:100%;max-width:520px}main.wide{max-width:980px}
.card{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:24px;margin:16px 0}
h1{font-size:1.5rem;margin:0 0 8px}h2{font-size:1.1rem;margin:0 0 12px}p{margin:8px 0}.mut{color:var(--mut)}.err{color:var(--bad)}
a{color:var(--ac)}
.btn{display:inline-block;background:var(--ac);color:#0b1a0b;font-weight:700;border:0;border-radius:6px;padding:12px 20px;font-size:1rem;cursor:pointer;text-decoration:none}
.btn:hover{background:var(--acd)}.btn.big{font-size:1.25rem;padding:16px 28px}.btn.ghost{background:transparent;color:var(--fg);border:1px solid var(--line)}.btn.sm{padding:6px 10px;font-size:.85rem}
.btn.danger{background:var(--bad);color:#fff}
input,select{background:#10141a;color:var(--fg);border:1px solid var(--line);border-radius:6px;padding:10px;font-size:1rem;width:100%}
label{display:block;margin:10px 0 4px;color:var(--mut);font-size:.9rem}
.tos{max-height:240px;overflow:auto;background:#10141a;border:1px solid var(--line);border-radius:6px;padding:12px;white-space:pre-wrap;font-size:.9rem}
table{width:100%;border-collapse:collapse;font-size:.9rem}td,th{text-align:left;padding:8px;border-bottom:1px solid var(--line);vertical-align:middle}
.row{display:flex;gap:12px;flex-wrap:wrap;align-items:end}.row>div{flex:1;min-width:120px}
code{background:#10141a;padding:2px 6px;border-radius:4px;word-break:break-all}.qr svg{width:100%;height:auto;background:#fff;border-radius:8px;padding:8px}
.foot{text-align:center;color:var(--mut);font-size:.85rem;margin:24px 0 8px}.foot a{color:var(--mut)}
@media print{body{background:#fff;color:#000}.noprint{display:none}}
CSS;

function page(string $title, string $body, bool $wide = false, string $head = ''): string
{
    $w = $wide ? 'wide' : '';
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . $head . '<title>' . e($title) . '</title><style>' . MG_CSS . '</style></head><body><main class="' . $w . '">' . $body
        . '<footer class="foot noprint">Powered by <a href="https://github.com/awehttam/minegate" target="_blank" rel="noopener">MineGate</a></footer></main></body></html>';
}

function message(string $title, string $text, ?array $link = null): string
{
    $l = $link ? '<p><a class="btn ghost" href="' . e($link[0]) . '">' . e($link[1]) . '</a></p>' : '';
    return page($title, '<div class="card"><h1>' . e($title) . '</h1><p class="mut">' . e($text) . '</p>' . $l . '</div>');
}

<?php
declare(strict_types=1);

final class View
{
    public static function render(string $view, array $vars = []): void
    {
        extract($vars, EXTR_SKIP);
        ob_start();
        require APP_ROOT . '/app/Views/' . $view . '.php';
        $content = ob_get_clean();
        require APP_ROOT . '/app/Views/layout.php';
    }

    public static function url(array $q = []): string
    {
        $q = array_filter($q, fn($v) => $v !== null && $v !== '');
        return 'index.php' . ($q ? '?' . http_build_query($q) : '');
    }

    public static function num(int|float|null $n): string
    {
        $n = (float)$n;
        if ($n >= 1_000_000) return rtrim(rtrim(number_format($n / 1_000_000, 1), '0'), '.') . 'M';
        if ($n >= 10_000) return rtrim(rtrim(number_format($n / 1000, 1), '0'), '.') . 'k';
        return number_format($n, $n == floor($n) ? 0 : 1);
    }

    public static function duration(int|float|null $s): string
    {
        $s = (int)round((float)$s);
        if ($s < 60) return $s . 's';
        if ($s < 3600) return intdiv($s, 60) . 'm ' . str_pad((string)($s % 60), 2, '0', STR_PAD_LEFT) . 's';
        return intdiv($s, 3600) . 'h ' . str_pad((string)intdiv($s % 3600, 60), 2, '0', STR_PAD_LEFT) . 'm';
    }

    public static function ago(?int $ts): string
    {
        if (!$ts) return 'never';
        $d = time() - $ts;
        if ($d < 60) return 'just now';
        if ($d < 3600) return intdiv($d, 60) . ' min ago';
        if ($d < 86400) return intdiv($d, 3600) . ' h ago';
        return intdiv($d, 86400) . ' days ago';
    }

    /**
     * Codes that have a file in public/assets/flags/. Kept as a list rather than checked on disk, because the public
     * folder may live apart from the app (the demo, or public/ copied into the web root).
     */
    private const FLAGS = '
        ac ad ae af ag ai al am ao aq ar as at au aw ax az ba bb bd be bf bg bh bi bj bl bm bn bo bq-bo bq-sa bq-se bq
        br bs bt bv bw by bz ca cc cd cf cg ch ci ck cl cm cn co cr cu cv cw cx cy cz de dj dk dm do dz ec ee eg eh er
        es-ct es et eu fi fj fk fm fo fr ga gb-eng gb-nir gb-sct gb-wls gb gd ge gf gg gh gi gl gm gn gp gq gr gs gt
        gu gw gy hk hm hn hr ht hu ic id ie il im in io iq ir is it je jm jo jp ke kg kh ki km kn kp kr kw ky kz la lb
        lc li lk lr ls lt lu lv ly ma mc md me mf mg mh mk ml mm mn mo mp mq mr ms mt mu mv mw mx my mz na nc ne nf ng
        ni nl no np nr nu nz om pa pe pf pg ph pk pl pm pn pr ps pt pw py qa re ro rs ru rw sa sb sc sd se sg sh si sj
        sk sl sm sn so sr ss st sv sx sy sz ta tc td tf tg th tj tk tl tm tn to tr tt tv tw tz ua ug um us uy uz va vc
        ve vg vi vn vu wf ws xa xc xk xo ye yt za zm zw';

    /** Lower-case code if a flag file exists, else '' (for the real-time JSON). */
    public static function flagCode(?string $cc): string
    {
        $cc = strtolower((string)$cc);
        static $set = null;
        $set ??= array_flip(preg_split('~\s+~', trim(self::FLAGS)));
        return preg_match('~^[a-z]{2}$~', $cc) && isset($set[$cc]) ? $cc : '';
    }

    /** Flag image (bundled SVG, works on Windows too, unlike flag emojis). Unknown → neutral placeholder. */
    public static function flag(?string $cc): string
    {
        $cc = self::flagCode($cc);
        if ($cc === '') return '<span class="flag none" aria-hidden="true"></span>';
        return '<img class="flag" src="assets/flags/' . $cc . '.svg" alt="" width="18" height="12" loading="lazy">';
    }

    public static function country(?string $cc): string
    {
        if (!$cc || $cc === '??') return 'Unknown';
        if (class_exists('Locale')) {
            $n = Locale::getDisplayRegion('-' . $cc, 'en');
            if ($n && $n !== $cc) return $n;
        }
        return $cc;
    }

    public static function channel(?string $c): string
    {
        return [
            'direct' => 'Direct', 'search' => 'Organic search', 'social' => 'Social', 'referral' => 'Referral',
            'paid' => 'Paid', 'email' => 'Email', 'ai' => 'AI assistants',
        ][$c ?? ''] ?? ($c ?: 'Unknown');
    }

    /** Percentage change badge. $inverse = true when lower is better (bounce rate). */
    public static function change(float $cur, float $prev, bool $inverse = false): string
    {
        if ($prev == 0) return $cur > 0 ? '<span class="chg up">new</span>' : '<span class="chg">—</span>';
        $pct = ($cur - $prev) / $prev * 100;
        if (abs($pct) < 0.5) return '<span class="chg">0%</span>';
        $good = $inverse ? $pct < 0 : $pct > 0;
        return '<span class="chg ' . ($good ? 'up' : 'down') . '">' . ($pct > 0 ? '↑' : '↓') . ' ' . number_format(abs($pct), 0) . '%</span>';
    }

    // ------------------------------------------------------------ links & filters

    /** Current page context: p, site, range params, filters (f), tab, q. Set by the router. */
    public static array $ctx = [];

    /** URL for the current page with changes. Pass null to drop a key. */
    public static function here(array $changes = []): string
    {
        $q = array_merge(self::$ctx, $changes);
        $q = array_filter($q, fn($v) => $v !== null && $v !== '' && $v !== []);
        return 'index.php?' . http_build_query($q);
    }

    public static function addFilter(string $key, string $value, array $changes = []): string
    {
        $f = self::$ctx['f'] ?? [];
        $f[$key] = $value;
        return self::here(['f' => $f, 'q' => null] + $changes);
    }

    public static function removeFilter(string $key): string
    {
        $f = self::$ctx['f'] ?? [];
        unset($f[$key]);
        return self::here(['f' => $f]);
    }

    /** Hidden inputs that keep the current filters in GET forms. */
    public static function filterInputs(): string
    {
        $h = '';
        foreach (self::$ctx['f'] ?? [] as $k => $v) $h .= '<input type="hidden" name="f[' . h($k) . ']" value="' . h($v) . '">';
        return $h;
    }

    public static function filterLabel(string $key, string $value): string
    {
        return match ($key) {
            'country' => self::flag($value) . ' ' . h(self::country($value)),
            'channel' => h(self::channel($value)),
            'device'  => self::deviceIcon($value) . ' ' . h(ucfirst($value)),
            'goal'    => h((Goals::get((int)$value, (int)(self::$ctx['site'] ?? 0))['name'] ?? ('#' . $value))),
            default   => h($value),
        };
    }

    /** Display label for a report row. */
    public static function label(string $dim, array $r): string
    {
        $v = (string)$r['label'];
        return match ($dim) {
            'countries', 'gsccountries' => self::flag($v) . ' ' . h(self::country($v)),
            'channels'  => self::channelIcon($v) . h(self::channel($v)),
            'sources', 'referrers', 'ai', 'search', 'social' => self::sourceIcon($v) . h($v),
            'browsers', 'os' => self::uaIcon($v) . h($v),
            'devices', 'gscdevices' => self::deviceIcon($v) . ' ' . h(ucfirst(strtolower($v))),
            'gscpages'  => '<span class="mono">' . h($v) . '</span>',
            'cities'    => h($v),
            'pages', 'entry', 'exit', 'notfound', 'outbound', 'downloads', 'hostnames' => '<span class="mono">' . h($v) . '</span>',
            default     => h($v),
        };
    }

    public static function fmtValue(string $key, mixed $v): string
    {
        if (!is_numeric($v)) return h((string)$v);
        return match ($key) {
            'bounce_rate', 'scroll', 'conv' => h(number_format((float)$v, $key === 'conv' && $v < 10 ? 1 : 0)) . '%',
            'ctr' => h(number_format((float)$v, (float)$v < 10 ? 1 : 0)) . '%',
            'position' => '<span class="pos p' . min(4, (int)ceil((float)$v / 10)) . '">' . h(number_format((float)$v, 1)) . '</span>',
            'engaged', 'duration' => h(self::duration((float)$v)),
            'pps', 'apv' => h(number_format((float)$v, 1)),
            'rate' => h(number_format((float)$v, (float)$v < 10 ? 1 : 0)) . '%',
            default => h(self::num((float)$v)),
        };
    }

    /**
     * Ranked list card. Rows of a filterable dimension are links that filter the whole dashboard.
     * $opt: empty (text), more (URL for "View all"), fmt (callable row => html label)
     */
    public static function card(string $title, string $dim, array $rows, array $cols, array $opt = []): string
    {
        $filterKey = Stats::DIMS[$dim][2] ?? (SearchStats::DIMS[$dim][1] ?? null);
        if ($filterKey && isset(self::$ctx['f'][$filterKey])) $filterKey = null; // already filtered on it
        $first = array_key_first($cols);
        $max = 0;
        foreach ($rows as $r) $max = max($max, (float)$r[$first]);
        $html = '<section class="card list"><header><h3>' . h($title) . '</h3><div class="cols">';
        foreach ($cols as $c) $html .= '<span>' . h($c) . '</span>';
        $html .= '</div></header>';
        if (!$rows) {
            $html .= '<p class="empty">' . h($opt['empty'] ?? 'No data for this period.') . '</p>';
        } else {
            $html .= '<ol>';
            foreach ($rows as $r) {
                $w = $max > 0 ? round((float)$r[$first] / $max * 100, 1) : 0;
                $label = isset($opt['fmt']) ? $opt['fmt']($r) : self::label($dim, $r);
                $title2 = h(strip_tags((string)$r['label']));
                $inner = '<div class="bar" style="width:' . $w . '%"></div><span class="lbl" title="' . $title2 . '">' . $label . '</span>';
                foreach ($cols as $k => $c) $inner .= '<span class="val">' . self::fmtValue($k, $r[$k] ?? '') . '</span>';
                $html .= $filterKey && $r['label'] !== null && $r['label'] !== '(none)'
                    ? '<li><a class="row" href="' . h(self::addFilter($filterKey, (string)$r['label'])) . '" title="Filter by ' . $title2 . '">' . $inner . '</a></li>'
                    : '<li><div class="row">' . $inner . '</div></li>';
            }
            $html .= '</ol>';
        }
        if (!empty($opt['more']) && $rows) $html .= '<a class="more" href="' . h($opt['more']) . '">See all<span class="sr"> ' . h(mb_strtolower($title)) . '</span></a>';
        return $html . '</section>';
    }

    /** Old signature kept for simple lists. */
    public static function barList(string $title, array $rows, array $cols, ?callable $fmt = null, string $empty = 'No data for this period.'): string
    {
        return self::card($title, '_none', $rows, $cols, ['fmt' => $fmt ?? fn($r) => h((string)$r['label']), 'empty' => $empty]);
    }

    /** Choropleth world map (server-rendered SVG). Click a country to filter by it. */
    public static function worldMap(array $countryRows, string $metric = 'visitors'): string
    {
        static $paths = null;
        $paths ??= require APP_ROOT . '/app/Views/world_paths.php';
        $vals = [];
        foreach ($countryRows as $r) {
            $cc = $r['label'] === 'EH' ? 'MA' : $r['label'];
            $vals[$cc] = ($vals[$cc] ?? 0) + (int)$r[$metric];
        }
        $max = $vals ? max($vals) : 0;
        $canFilter = !isset(self::$ctx['f']['country']);
        $svg = '<svg class="map" viewBox="0 0 1000 520" role="group" aria-label="World map of visitors by country">';
        foreach ($paths as $cc => $d) {
            $v = $vals[$cc] ?? 0;
            $lvl = $v > 0 && $max > 0 ? max(1, (int)ceil(5 * log(1 + $v) / log(1 + $max))) : 0;
            $p = '<path d="' . $d . '" class="m' . $lvl . '" data-cc="' . $cc . '" data-name="' . h(self::country($cc)) . '" data-v="' . $v . '"/>';
            $svg .= $v > 0 && $canFilter
                ? '<a href="' . h(self::addFilter('country', $cc)) . '" aria-label="' . h(self::country($cc) . ': ' . number_format($v) . ' ' . $metric . ' — filter by this country') . '">' . $p . '</a>'
                : $p;
        }
        $svg .= '</svg>';
        $legend = '<div class="map-legend"><span>Fewer</span>';
        for ($i = 1; $i <= 5; $i++) $legend .= '<i class="m' . $i . '"></i>';
        $legend .= '<span>More ' . h($metric) . '</span></div>';
        return '<div class="map-wrap" data-metric="' . h($metric) . '">' . $svg . $legend . '</div>';
    }

    /**
     * Line chart: SVG only draws grid, area and lines (it stretches to any width); labels, dots,
     * the cursor and note flags are HTML positioned in %, so they stay crisp and readable on phones.
     */
    public static function chart(array $series, array $labels = ['Visitors', 'Pageviews'], array $notes = []): string
    {
        $n = count($series);
        if ($n === 0) return '';
        $W = 1000; $H = 300; $padT = 16;
        $ih = $H - $padT;
        $max = 0;
        foreach ($series as $p) $max = max($max, $p['visitors'], $p['pageviews']);
        $niceMax = self::niceMax((float)$max);
        $xp = fn($i) => $n === 1 ? 50.0 : $i * 100 / ($n - 1);                 // % of width
        $yv = fn($v) => $padT + $ih - ($niceMax > 0 ? $v / $niceMax * $ih : 0);  // viewBox units
        $yp = fn($v) => round($yv($v) / $H * 100, 2);                          // % of height
        $svg = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" preserveAspectRatio="none" aria-hidden="true" focusable="false">';
        $yAxis = '';
        for ($g = 0; $g <= 4; $g++) {
            $gv = $niceMax * $g / 4;
            $svg .= '<line class="grid" x1="0" x2="' . $W . '" y1="' . round($yv($gv), 1) . '" y2="' . round($yv($gv), 1) . '"/>';
            $yAxis .= '<span style="top:' . $yp($gv) . '%">' . self::num($gv) . '</span>';
        }
        $pts = fn(string $k) => implode(' ', array_map(fn($i) => round($xp($i) * $W / 100, 1) . ',' . round($yv($series[$i][$k]), 1), array_keys($series)));
        $base = round($yv(0), 1);
        $svg .= '<polygon class="area" points="0,' . $base . ' ' . $pts('visitors') . ' ' . $W . ',' . $base . '"/>';
        $svg .= '<polyline class="l-pv" points="' . $pts('pageviews') . '"/><polyline class="l-vi" points="' . $pts('visitors') . '"/>';
        $bw = $n === 1 ? $W : $W / ($n - 1);
        foreach ($series as $i => $p) {
            $svg .= '<rect class="hit" x="' . round($xp($i) * $W / 100 - $bw / 2, 1) . '" y="0" width="' . round($bw, 1) . '" height="' . $H . '"'
                . ' data-l="' . h($p['label']) . '" data-v="' . $p['visitors'] . '" data-p="' . $p['pageviews'] . '"'
                . ' data-x="' . round($xp($i), 2) . '" data-yv="' . $yp($p['visitors']) . '" data-yp="' . $yp($p['pageviews']) . '"/>';
        }
        $svg .= '</svg>';
        $every = max(1, (int)ceil($n / 10));
        $xAxis = ''; $k = 0;
        foreach ($series as $i => $p) {
            if ($i % $every !== 0) continue;
            $xAxis .= '<span class="' . ($k++ % 2 ? 'alt' : '') . '" style="left:' . round($xp($i), 2) . '%">' . h($p['label']) . '</span>';
        }
        $flags = '';
        foreach ($notes as $nt) {
            if (!isset($series[$nt['i']])) continue;
            $flags .= '<span class="note-line" style="left:' . round($xp($nt['i']), 2) . '%"></span>'
                . '<button type="button" class="note-flag" style="left:' . round($xp($nt['i']), 2) . '%" data-note="' . h($nt['text']) . '" data-l="' . h($series[$nt['i']]['label']) . '" aria-label="Note on ' . h($series[$nt['i']]['label']) . ': ' . h($nt['text']) . '">✎</button>';
        }
        $summary = $labels[0] . ' and ' . $labels[1] . ' over time; total ' . strtolower($labels[0]) . ' ' . self::num(array_sum(array_column($series, 'visitors')))
            . ', ' . strtolower($labels[1]) . ' ' . self::num(array_sum(array_column($series, 'pageviews')));
        return '<div class="chart-box" role="group" aria-label="' . h($summary) . '" data-lv="' . h(strtolower($labels[0])) . '" data-lp="' . h(strtolower($labels[1])) . '">'
            . '<div class="y-axis" aria-hidden="true">' . $yAxis . '</div>'
            . '<div class="plot">' . $svg . '<span class="cursor" hidden></span><span class="dot dv" hidden></span><span class="dot dp" hidden></span>' . $flags . '</div>'
            . '<div class="x-axis" aria-hidden="true">' . $xAxis . '</div></div>';
    }

    /** Website icon: its own favicon if fetched, otherwise a coloured initial. */
    public static function siteIcon(array $s, int $size = 18): string
    {
        if (!empty($s['favicon'])) {
            return '<img class="site-ico" src="index.php?p=favicon&amp;id=' . (int)$s['id'] . '&amp;v=' . (int)($s['favicon_at'] ?? 0) . '" width="' . $size . '" height="' . $size . '" alt="">';
        }
        $hue = hexdec(substr(md5((string)$s['domain']), 0, 2)) * 360 / 255;
        $letter = mb_strtoupper(mb_substr(preg_replace('~^www\.~', '', (string)($s['name'] ?: $s['domain'])), 0, 1));
        return '<span class="site-ico letter" style="width:' . $size . 'px;height:' . $size . 'px;background:hsl(' . round($hue) . ' 55% 42%)" aria-hidden="true">' . h($letter) . '</span>';
    }

    /** URL of a source/referrer icon, or null when there is no site behind it (direct, utm names). */
    public static function sourceIconUrl(?string $label): ?string
    {
        $d = Favicons::domainFor($label);
        return $d ? 'index.php?p=ricon&d=' . rawurlencode($d) : null;
    }

    /** Real favicon of the referring site (fetched by our server, cached); generic glyph otherwise. */
    public static function sourceIcon(?string $label): string
    {
        $u = self::sourceIconUrl($label);
        if ($u) return '<img class="src-ico" src="' . h($u) . '" width="16" height="16" alt="" loading="lazy" decoding="async">';
        return self::channelIcon(in_array($label, [null, '', 'Direct / none', '(none)'], true) ? 'direct' : 'referral');
    }

    public static function uaIconUrl(?string $label): ?string
    {
        return Favicons::productKey($label) ? 'index.php?p=uaicon&k=' . rawurlencode((string)$label) : null;
    }

    /** Real browser / OS icon (official site's favicon, cached by our server); a neutral dot otherwise. */
    public static function uaIcon(?string $label): string
    {
        $u = self::uaIconUrl($label);
        return $u ? '<img class="src-ico" src="' . h($u) . '" width="16" height="16" alt="" loading="lazy" decoding="async">'
                  : '<span class="src-ico none" aria-hidden="true"></span>';
    }

    /** "[icon] Chrome · [icon] Windows" */
    public static function uaLine(?string $browser, ?string $os): string
    {
        // Icons only (name in alt + tooltip); an unknown browser/OS falls back to its name as text.
        $out = [];
        foreach ([$browser, $os] as $name) {
            if (!$name) continue;
            $u = self::uaIconUrl($name);
            $out[] = $u ? '<img class="src-ico ua-ico" src="' . h($u) . '" width="18" height="18" alt="' . h($name) . '" title="' . h($name) . '" loading="lazy" decoding="async">'
                        : '<span class="ua">' . h($name) . '</span>';
        }
        return '<span class="ua-line">' . implode(' ', $out) . '</span>';
    }

    /** Generic channel symbols (no brand logos). */
    public static function channelIcon(?string $c): string
    {
        $paths = [
            'direct'   => '<path d="M3 13 13 3M6 3h7v7"/>',
            'search'   => '<circle cx="7" cy="7" r="4.5"/><path d="m10.5 10.5 3.5 3.5"/>',
            'social'   => '<circle cx="4" cy="8" r="2"/><circle cx="12" cy="4" r="2"/><circle cx="12" cy="12" r="2"/><path d="m5.8 7 4.4-2.2M5.8 9l4.4 2.2"/>',
            'ai'       => '<path d="M8 1.5 9.6 6.4 14.5 8 9.6 9.6 8 14.5 6.4 9.6 1.5 8 6.4 6.4Z"/>',
            'email'    => '<rect x="1.5" y="3.5" width="13" height="9" rx="1.5"/><path d="m2 4.5 6 4.5 6-4.5"/>',
            'paid'     => '<path d="M2 8.6V2.5h6.1l6 6-6.1 6.1z"/><circle cx="5.3" cy="5.6" r="1"/>',
            'referral' => '<path d="M6.5 9.5a3 3 0 0 0 4.2 0l2.6-2.6a3 3 0 0 0-4.2-4.2l-1 1M9.5 6.5a3 3 0 0 0-4.2 0L2.7 9.1a3 3 0 0 0 4.2 4.2l1-1"/>',
        ];
        $p = $paths[$c ?? ''] ?? $paths['referral'];
        return '<svg class="src-ico glyph" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">' . $p . '</svg>';
    }

    /** Generic device icon (no brand logos). */
    /** Device type icon (bold outline, Matomo-style). Same icon on every site and page. */
    public static function deviceIcon(?string $d): string
    {
        $paths = [
            'mobile'  => '<rect x="4.6" y="1.2" width="6.8" height="13.6" rx="1.5"/><path d="M7.4 3.05h1.2"/>',
            'tablet'  => '<rect x="2.6" y="1.2" width="10.8" height="13.6" rx="1.5"/><path d="M8 12.6h.01"/>',
            'desktop' => '<rect x="1.2" y="2" width="13.6" height="9" rx="1"/><path d="M8 11v2.6M4.8 14.2h6.4"/>',
        ];
        $k = strtolower((string)$d);
        $k = isset($paths[$k]) ? $k : 'desktop';
        return '<svg class="dev" viewBox="0 0 16 16" width="17" height="17" role="img" aria-label="' . h(ucfirst($k)) . '"><title>' . h(ucfirst($k)) . '</title>'
            . '<g fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">' . $paths[$k] . '</g></svg>';
    }

    /** "AI assistant: ChatGPT", "Search engine: Google", "Direct entry"… */
    public static function sourceLine(array $s): string
    {
        $src = (string)($s['source'] ?? '');
        $ch = $s['channel'] ?? 'direct';
        $icoLabel = $ch === 'referral' ? ($s['referrer_domain'] ?: $src) : ($ch === 'direct' ? '' : $src);
        $ico = $icoLabel !== '' && Favicons::domainFor($icoLabel) ? self::sourceIcon($icoLabel) : self::channelIcon($ch);
        $name = $ch === 'referral' ? (string)($s['referrer_domain'] ?: $src) : $src;
        return '<span title="' . h(self::channel($ch)) . '">' . $ico . '</span>' . match ($ch) {
            'email'    => $src !== '' ? '<b>' . h($src) . '</b> <span class="sub">(email)</span>' : 'Email',
            'paid'     => $src !== '' ? '<b>' . h($src) . '</b> <span class="sub">(paid)</span>' : 'Paid',
            'direct'   => ($s['ref_kind'] ?? '') === 'self' ? 'Direct entry <span class="sub">(came from one of your own pages)</span>' : 'Direct entry',
            default    => $name !== '' ? '<b>' . h($name) . '</b>' : h(self::channel($ch)),
        } . (!empty($s['utm_campaign']) ? ' · campaign <b>' . h($s['utm_campaign']) . '</b>' : '');
    }

    /** Tiny inline trend line (no axes). */
    public static function sparkline(array $values, int $w = 140, int $h = 34): string
    {
        $n = count($values);
        if ($n < 2) return '';
        $max = max(1, max($values));
        $pts = [];
        foreach ($values as $i => $v) $pts[] = round($i * ($w - 2) / ($n - 1) + 1, 1) . ',' . round($h - 2 - ($v / $max) * ($h - 4), 1);
        $area = '1,' . ($h - 1) . ' ' . implode(' ', $pts) . ' ' . ($w - 1) . ',' . ($h - 1);
        return '<svg class="spark-svg" viewBox="0 0 ' . $w . ' ' . $h . '" width="' . $w . '" height="' . $h . '" aria-hidden="true">'
            . '<polygon points="' . $area . '"/><polyline points="' . implode(' ', $pts) . '"/></svg>';
    }

    private static function niceMax(float $v): float
    {
        if ($v <= 4) return 4;
        $exp = 10 ** floor(log10($v));
        foreach ([1, 2, 2.5, 5, 10] as $m) if ($m * $exp >= $v) return $m * $exp;
        return 10 * $exp;
    }

    public static function flash(?string $msg = null, string $type = 'ok'): ?array
    {
        if ($msg !== null) { $_SESSION['flash'] = [$type, $msg]; return null; }
        $f = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        return $f;
    }
}

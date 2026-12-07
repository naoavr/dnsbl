<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/** Caminho suave (Catmull-Rom convertido em Bézier), limitado verticalmente. */
function chart_smooth_path(array $pts, float $minY, float $maxY): string
{
    $n = count($pts);
    if ($n === 0) {
        return '';
    }
    $d = sprintf('M%.1f %.1f', $pts[0][0], $pts[0][1]);
    for ($i = 0; $i < $n - 1; $i++) {
        $p0 = $pts[max(0, $i - 1)];
        $p1 = $pts[$i];
        $p2 = $pts[$i + 1];
        $p3 = $pts[min($n - 1, $i + 2)];
        $c1x = $p1[0] + ($p2[0] - $p0[0]) / 6;
        $c1y = min($maxY, max($minY, $p1[1] + ($p2[1] - $p0[1]) / 6));
        $c2x = $p2[0] - ($p3[0] - $p1[0]) / 6;
        $c2y = min($maxY, max($minY, $p2[1] - ($p3[1] - $p1[1]) / 6));
        $d .= sprintf(' C%.1f %.1f %.1f %.1f %.1f %.1f', $c1x, $c1y, $c2x, $c2y, $p2[0], $p2[1]);
    }
    return $d;
}

/** Gráfico de linha com eixos, no estilo do painel. */
function chart_line(array $values, array $labels, string $title): string
{
    $w = 1000; $h = 300;
    $padL = 52; $padR = 20; $padT = 18; $padB = 44;
    $plotW = $w - $padL - $padR;
    $plotH = $h - $padT - $padB;
    $n = count($values);
    $max = $n ? max($values) : 0;
    $top = max(2, (int)ceil($max * 1.1));
    if ($top % 2 === 1) {
        $top++;
    }
    $base = $padT + $plotH;

    $pts = [];
    foreach (array_values($values) as $i => $v) {
        $x = $padL + ($n > 1 ? $i * $plotW / ($n - 1) : $plotW / 2);
        $y = $base - ($v / $top) * $plotH;
        $pts[] = [$x, $y, $v];
    }

    $svg = '<svg class="chart" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . h($title) . '">';
    foreach ([0, $top / 2, $top] as $g) {
        $y = $base - ($g / $top) * $plotH;
        $svg .= sprintf('<line class="chart-grid" x1="%d" y1="%.1f" x2="%d" y2="%.1f"/>', $padL, $y, $w - $padR, $y);
        $svg .= sprintf('<text class="chart-ylabel" x="%d" y="%.1f">%s</text>', $padL - 14, $y + 5, h(fmt_num($g)));
    }
    $stepM = 2 * max(1, (int)ceil($n / 16));
    if ($pts) {
        $line = chart_smooth_path($pts, $padT, $base);
        $area = $line . sprintf(' L%.1f %.1f L%.1f %.1f Z', end($pts)[0], $base, $pts[0][0], $base);
        $svg .= '<path class="chart-area" d="' . $area . '"/>';
        $svg .= '<path class="chart-line" d="' . $line . '"/>';
        foreach ($pts as $i => $p) {
            $svg .= sprintf('<circle class="chart-dot" cx="%.1f" cy="%.1f" r="5"><title>%s: %s</title></circle>',
                $p[0], $p[1], h($labels[$i] ?? ''), h(fmt_num($p[2])));
            if (($n - 1 - $i) % 2 === 0) {
                // No telemóvel só ficam visíveis os rótulos marcados com chart-xlabel-m (no máximo ~8)
                $m = (($n - 1 - $i) % $stepM === 0) ? ' chart-xlabel-m' : '';
                $svg .= sprintf('<text class="chart-xlabel%s" x="%.1f" y="%d">%s</text>', $m, $p[0], $h - 12, h($labels[$i] ?? ''));
            }
        }
    }
    return $svg . '</svg>';
}

/** Pequena área para o cartão de destaque. */
function chart_spark(array $values): string
{
    $w = 400; $h = 110;
    $n = count($values);
    $max = max(1, $n ? max($values) : 1);
    $pts = [];
    foreach (array_values($values) as $i => $v) {
        $pts[] = [($n > 1 ? $i * $w / ($n - 1) : $w / 2), $h - 4 - ($v / $max) * ($h - 14), $v];
    }
    $line = chart_smooth_path($pts, 4, $h - 4);
    $area = $line . sprintf(' L%.1f %d L0 %d Z', $w, $h, $h);
    return '<svg class="spark" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none" aria-hidden="true">'
        . '<path class="spark-area" d="' . $area . '"/><path class="spark-line" d="' . $line . '"/></svg>';
}

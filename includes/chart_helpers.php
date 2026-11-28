<?php

if (!function_exists('bloodsync_render_grouped_bar_chart')) {
    function bloodsync_render_grouped_bar_chart(array $categories, array $series, string $ariaLabel): string
    {
        if (!$categories || !$series) {
            return '<p style="margin:0; color:#64748b; font-size:13px;">No data available for this chart.</p>';
        }

        $categories = array_slice(array_values($categories), 0, 12);
        $series = array_values($series);
        $maximum = 1;
        foreach ($series as $seriesItem) {
            foreach (array_slice((array)($seriesItem['values'] ?? []), 0, count($categories)) as $value) {
                if (is_numeric($value)) {
                    $maximum = max($maximum, (float)$value);
                }
            }
        }

        $width = 760;
        $left = 180;
        $right = 58;
        $plotWidth = $width - $left - $right;
        $groupHeight = max(36, count($series) * 19 + 8);
        $plotTop = 48;
        $plotBottom = $plotTop + count($categories) * $groupHeight;
        $height = $plotBottom + 26;
        $escape = function ($value) {
            return htmlspecialchars((string)$value, ENT_QUOTES | ENT_XML1, 'UTF-8');
        };
        $shortLabel = function ($label) {
            $label = (string)$label;
            if (function_exists('mb_strimwidth')) {
                return mb_strimwidth($label, 0, 26, '...', 'UTF-8');
            }
            return strlen($label) > 26 ? substr($label, 0, 23) . '...' : $label;
        };

        $svg = '<div style="overflow-x:auto;"><svg role="img" aria-label="' . $escape($ariaLabel) . '" viewBox="0 0 ' . $width . ' ' . $height . '" style="display:block; width:100%; min-width:620px; height:auto; font-family:Arial,sans-serif;">';
        $svg .= '<title>' . $escape($ariaLabel) . '</title>';
        $legendX = $left;
        foreach ($series as $seriesItem) {
            $color = preg_match('/^#[0-9a-f]{6}$/i', (string)($seriesItem['color'] ?? ''))
                ? $seriesItem['color']
                : '#8b0000';
            $label = $escape($seriesItem['label'] ?? 'Series');
            $svg .= '<rect x="' . $legendX . '" y="13" width="10" height="10" rx="2" fill="' . $color . '"></rect>';
            $svg .= '<text x="' . ($legendX + 15) . '" y="22" fill="#475569" font-size="12">' . $label . '</text>';
            $legendX += 28 + min(140, strlen(strip_tags((string)($seriesItem['label'] ?? 'Series'))) * 7);
        }

        for ($step = 0; $step <= 4; $step++) {
            $x = $left + ($plotWidth * $step / 4);
            $axisValue = (int)round($maximum * $step / 4);
            $svg .= '<line x1="' . $x . '" y1="' . $plotTop . '" x2="' . $x . '" y2="' . $plotBottom . '" stroke="#e2e8f0" stroke-width="1"></line>';
            $svg .= '<text x="' . $x . '" y="' . ($plotBottom + 17) . '" text-anchor="middle" fill="#64748b" font-size="10">' . $axisValue . '</text>';
        }

        foreach ($categories as $categoryIndex => $category) {
            $groupTop = $plotTop + $categoryIndex * $groupHeight;
            $svg .= '<text x="' . ($left - 10) . '" y="' . ($groupTop + $groupHeight / 2 + 4) . '" text-anchor="end" fill="#334155" font-size="11"><title>' . $escape($category) . '</title>' . $escape($shortLabel($category)) . '</text>';

            foreach ($series as $seriesIndex => $seriesItem) {
                $values = array_values((array)($seriesItem['values'] ?? []));
                $value = isset($values[$categoryIndex]) && is_numeric($values[$categoryIndex])
                    ? max(0, (float)$values[$categoryIndex])
                    : 0;
                $barY = $groupTop + 4 + $seriesIndex * 19;
                $barWidth = $value > 0 ? max(1, $plotWidth * $value / $maximum) : 0;
                $color = preg_match('/^#[0-9a-f]{6}$/i', (string)($seriesItem['color'] ?? ''))
                    ? $seriesItem['color']
                    : '#8b0000';
                $seriesLabel = $escape($seriesItem['label'] ?? 'Series');
                $svg .= '<rect x="' . $left . '" y="' . $barY . '" width="' . $barWidth . '" height="12" rx="3" fill="' . $color . '"><title>' . $escape($category) . ' — ' . $seriesLabel . ': ' . $escape(number_format($value)) . '</title></rect>';
                $svg .= '<text x="' . min($width - 30, $left + $barWidth + 6) . '" y="' . ($barY + 10) . '" fill="#334155" font-size="10">' . $escape(number_format($value)) . '</text>';
            }
        }

        return $svg . '</svg></div>';
    }
}

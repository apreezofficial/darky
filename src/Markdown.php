<?php
declare(strict_types=1);

namespace Darky;

final class Markdown
{
    public static function render(string $markdown): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $markdown);
        $lines = explode("\n", $text);
        $html = [];
        $count = count($lines);
        $i = 0;

        while ($i < $count) {
            $line = $lines[$i];

            if (trim($line) === '') {
                $i++;
                continue;
            }

            // Fenced code blocks
            if (preg_match('/^```([a-zA-Z0-9_-]*)[^`]*$/', $line, $m)) {
                $lang = $m[1] !== '' ? ' class="language-' . self::esc($m[1]) . '"' : '';
                $codeLines = [];
                $i++;
                while ($i < $count && !preg_match('/^```\s*$/', $lines[$i])) {
                    $codeLines[] = $lines[$i];
                    $i++;
                }
                $i++; // consume closing ```
                $html[] = '<pre><code' . $lang . '>' . self::esc(implode("\n", $codeLines)) . '</code></pre>';
                continue;
            }

            // Horizontal rule
            if (preg_match('/^\s*(?:-{3,}|\*{3,})\s*$/', $line)) {
                $html[] = '<hr>';
                $i++;
                continue;
            }

            // Headings
            if (preg_match('/^(#{1,4})\s+(.+?)\s*#*$/', $line, $m)) {
                $level = strlen($m[1]);
                $html[] = "<h{$level}>" . self::inline($m[2]) . "</h{$level}>";
                $i++;
                continue;
            }

            // Blockquote
            if (preg_match('/^>\s?(.*)$/', $line)) {
                $quoteLines = [];
                while ($i < $count && preg_match('/^>\s?(.*)$/', $lines[$i], $qm)) {
                    $quoteLines[] = self::inline($qm[1]);
                    $i++;
                }
                $html[] = '<blockquote><p>' . implode('<br>', $quoteLines) . '</p></blockquote>';
                continue;
            }

            // Unordered list
            if (preg_match('/^\s*[-*]\s+(.+)$/', $line)) {
                $items = [];
                while ($i < $count && preg_match('/^\s*[-*]\s+(.+)$/', $lines[$i], $lm)) {
                    $items[] = '<li>' . self::inline($lm[1]) . '</li>';
                    $i++;
                }
                $html[] = '<ul>' . implode('', $items) . '</ul>';
                continue;
            }

            // Ordered list
            if (preg_match('/^\s*\d+\.\s+(.+)$/', $line)) {
                $items = [];
                while ($i < $count && preg_match('/^\s*\d+\.\s+(.+)$/', $lines[$i], $lm)) {
                    $items[] = '<li>' . self::inline($lm[1]) . '</li>';
                    $i++;
                }
                $html[] = '<ol>' . implode('', $items) . '</ol>';
                continue;
            }

            // Paragraph. Always takes the current line, so a bare marker like "- " cannot stall the loop.
            $paraLines = [self::inline(trim($line))];
            $i++;
            while (
                $i < $count &&
                trim($lines[$i]) !== '' &&
                !preg_match('/^(?:```|#{1,4}\s|>\s?|\s*[-*]\s+|\s*\d+\.\s+|\s*(?:-{3,}|\*{3,})\s*$)/', $lines[$i])
            ) {
                $paraLines[] = self::inline(trim($lines[$i]));
                $i++;
            }
            $html[] = '<p>' . implode(' ', $paraLines) . '</p>';
        }

        return implode("\n", $html);
    }

    private static function inline(string $text): string
    {
        // Split around inline code spans first so formatting inside `...` is not parsed.
        $parts = preg_split('/(`[^`]+`)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return self::esc($text);
        }

        $out = '';
        foreach ($parts as $part) {
            if (strlen($part) >= 2 && $part[0] === '`' && $part[-1] === '`') {
                $out .= '<code>' . self::esc(substr($part, 1, -1)) . '</code>';
                continue;
            }

            $escaped = self::esc($part);

            // Links [text](url)
            $escaped = preg_replace_callback(
                '/\[([^\]]+)\]\(([^)]+)\)/',
                static function (array $m): string {
                    $label = $m[1];
                    $rawUrl = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $safeUrl = self::sanitizeUrl($rawUrl);
                    if ($safeUrl === null) {
                        return $label;
                    }
                    $rel = str_starts_with($safeUrl, 'http') ? ' rel="noopener noreferrer"' : '';
                    return '<a href="' . self::esc($safeUrl) . '"' . $rel . '>' . $label . '</a>';
                },
                $escaped
            ) ?? $escaped;

            // Bold **text**
            $escaped = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $escaped) ?? $escaped;

            // Italic *text*
            $escaped = preg_replace('/(?<!\*)\*([^*]+)\*(?!\*)/', '<em>$1</em>', $escaped) ?? $escaped;

            $out .= $escaped;
        }

        return $out;
    }

    private static function sanitizeUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }
        if (
            str_starts_with($url, '/') ||
            str_starts_with($url, './') ||
            str_starts_with($url, '../') ||
            str_starts_with($url, '?') ||
            str_starts_with($url, '#')
        ) {
            return $url;
        }
        if (preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }
        return null;
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

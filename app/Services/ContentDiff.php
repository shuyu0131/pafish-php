<?php

declare(strict_types=1);

namespace Pafish\Services;

use Pafish\Services\Blocks\Document;
use Pafish\Services\Blocks\Exporter;

/** 修订对比：把正文转成按行文本并做行级 LCS 对比。 */
final class ContentDiff
{
    private const MAX_LINES = 1200;
    private const MAX_LINE_CHARS = 500;

    /** 把正文按格式转成便于对比的多行文本。 */
    public static function textFor(string $content, string $format): string
    {
        if ($format === 'blocks') {
            try {
                return Exporter::toMarkdown(Document::parse($content));
            } catch (\Throwable) {
                return '';
            }
        }
        if ($format === 'html') {
            $text = (string) preg_replace('/<\/(?:p|div|li|tr|h[1-6]|blockquote|pre)>|<br\s*\/?>/i', "\n", $content);
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return trim((string) preg_replace("/[ \t]+/", ' ', $text));
        }
        return $content;
    }

    /** @return list<string> */
    public static function split(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (trim($text) === '') {
            return [];
        }
        $lines = explode("\n", $text);
        $out = [];
        foreach ($lines as $line) {
            if (mb_strlen($line) > self::MAX_LINE_CHARS) {
                $line = mb_substr($line, 0, self::MAX_LINE_CHARS) . '…';
            }
            $out[] = $line;
        }
        return $out;
    }

    /**
     * 行级对比：same 表示两边相同，del 表示旧内容（当前内容）有而修订没有，add 表示修订有而当前没有。
     * 参数顺序：$current（当前内容）与 $revision（历史修订）。
     *
     * @return list<array{type:string,text:string}>
     */
    public static function lines(string $current, string $revision): array
    {
        $a = self::split($current);
        $b = self::split($revision);
        $n = count($a);
        $m = count($b);
        if ($n > self::MAX_LINES || $m > self::MAX_LINES) {
            $ops = [];
            foreach ($a as $line) {
                $ops[] = ['type' => 'del', 'text' => $line];
            }
            foreach ($b as $line) {
                $ops[] = ['type' => 'add', 'text' => $line];
            }
            return $ops;
        }
        $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $dp[$i][$j] = $a[$i] === $b[$j]
                    ? $dp[$i + 1][$j + 1] + 1
                    : max($dp[$i + 1][$j], $dp[$i][$j + 1]);
            }
        }
        $ops = [];
        $i = 0;
        $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $ops[] = ['type' => 'same', 'text' => $a[$i]];
                $i++;
                $j++;
            } elseif ($dp[$i + 1][$j] >= $dp[$i][$j + 1]) {
                $ops[] = ['type' => 'del', 'text' => $a[$i]];
                $i++;
            } else {
                $ops[] = ['type' => 'add', 'text' => $b[$j]];
                $j++;
            }
        }
        while ($i < $n) {
            $ops[] = ['type' => 'del', 'text' => $a[$i++]];
        }
        while ($j < $m) {
            $ops[] = ['type' => 'add', 'text' => $b[$j++]];
        }
        return $ops;
    }

    /** @param list<array{type:string,text:string}> $ops */
    public static function changedCount(array $ops): int
    {
        $changed = 0;
        foreach ($ops as $op) {
            if ($op['type'] !== 'same') {
                $changed++;
            }
        }
        return $changed;
    }
}

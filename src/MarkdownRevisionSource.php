<?php
declare(strict_types=1);

namespace MDAWiki;

final class MarkdownRevisionSource
{
    private const LEGACY_LANGUAGE = 'mdawiki-legacy';

    public static function fromWiki(string $source): string
    {
        try {
            $markdown = (new LegacyMarkdownConverter())->convert($source);
            if (strlen($markdown) <= 500000) return rtrim($markdown, "\n");
        } catch (\RuntimeException) {
            // Preserve historical markup the converter cannot represent safely.
        }
        return self::wrapWiki($source);
    }

    public static function wrapWiki(string $source): string
    {
        preg_match_all('/~+/', $source, $runs);
        $fence = str_repeat('~', max([2, ...array_map('strlen', $runs[0])]) + 1);
        return $fence . self::LEGACY_LANGUAGE . "\n" . $source . "\n" . $fence;
    }

    public static function legacySource(string $markdown): ?string
    {
        return preg_match('/\A(~{3,})' . self::LEGACY_LANGUAGE . "\n(.*)\n\\1\\z/s", $markdown, $match)
            ? $match[2] : null;
    }
}

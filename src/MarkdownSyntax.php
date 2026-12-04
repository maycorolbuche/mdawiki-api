<?php
declare(strict_types=1);

namespace MDAWiki;

final class MarkdownSyntax
{
    /** Applies a line transformation outside fenced code, including nested fences. */
    public static function lines(string $source, callable $transform): string
    {
        $fence = null;
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $source));
        foreach ($lines as &$line) {
            if (preg_match('/^[ \t]*(`{3,}|~{3,})(.*)$/D', $line, $match)) {
                if ($fence === null) {
                    $fence = $match[1];
                    continue;
                }
                if ($match[1][0] === $fence[0] && strlen($match[1]) >= strlen($fence) && trim($match[2]) === '') {
                    $fence = null;
                }
                continue;
            }
            if ($fence === null) $line = $transform($line);
        }
        return implode("\n", $lines);
    }

    public static function normalizeWikiLinks(string $source, callable $resolve): string
    {
        if (!str_contains($source, '[[')) return $source;
        return self::lines($source, static function (string $line) use ($resolve): string {
            if (preg_match('/^(?: {4}|\t)/', $line)) return $line;
            return preg_replace_callback(
                <<<'REGEX'
~(?<!`)(`+)(?!`).*?(?<!`)\1(?!`)(*SKIP)(*F)|(?<!\\)(?<!\[)\[\[([^\[\]]+)\]\](?!\]|\()~u
REGEX,
                static function (array $match) use ($resolve): string {
                    try {
                        return LegacyMarkdownConverter::wikiLink($match[2], $resolve);
                    } catch (\InvalidArgumentException) {
                        return $match[0];
                    }
                },
                $line
            );
        });
    }

    public static function section(string $source, string $section, bool $markdown, bool $includeSubsections = true): string
    {
        if ($section === '') return $source;
        $level = null;
        $inside = $section === '!';
        $done = false;
        $result = [];
        $pattern = $markdown ? '/^ {0,3}(#{1,6})[ \t]+(.+?)\s*#*\s*$/u' : '/^(={2,6})([^=]+)\1\s*$/u';
        $mark = bin2hex(random_bytes(10));
        $marked = self::lines($source, static fn (string $line): string =>
            preg_match($pattern, $line) ? $mark . $line : $line);
        foreach (explode("\n", $marked) as $line) {
            if (str_starts_with($line, $mark)) {
                $line = substr($line, strlen($mark));
                preg_match($pattern, $line, $heading);
                if ($inside && ($level === null || !$includeSubsections || strlen($heading[1]) <= $level)) {
                    $done = true;
                    break;
                }
                if (!$inside && Database::id(rawurldecode($section)) === Database::id(trim($heading[2]))) {
                    $inside = true;
                    $level = strlen($heading[1]);
                    continue;
                }
            }
            if ($inside) $result[] = $line;
        }
        return $inside || $done ? implode("\n", $result) : '';
    }

    public static function video(string $url): ?string
    {
        $parts = parse_url($url);
        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || (isset($parts['user']) || isset($parts['pass'])) || isset($parts['port'])) return null;
        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';
        parse_str($parts['query'] ?? '', $query);
        $id = match (true) {
            $host === 'youtu.be' => ltrim($path, '/'),
            in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'www.youtube-nocookie.com'], true)
                => $path === '/watch' ? ($query['v'] ?? '') : (preg_match('~^/(?:embed|shorts)/([^/]+)$~', $path, $m) ? $m[1] : ''),
            default => '',
        };
        return is_string($id) && preg_match('/^[A-Za-z0-9_-]{11}$/D', $id) ? $id : null;
    }
}

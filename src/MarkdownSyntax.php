<?php
declare(strict_types=1);

namespace MDAWiki;

use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use League\CommonMark\Parser\MarkdownParser;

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
                        return self::wikiLink($match[2], $resolve);
                    } catch (\InvalidArgumentException) {
                        return $match[0];
                    }
                },
                $line
            );
        });
    }

    /** Unwrap inline links, keeping the original Markdown label. */
    public static function unlink(string $source, callable $matches): string
    {
        if (!str_contains($source, '](')) return $source;
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        require_once $autoload;
        $converter = new GithubFlavoredMarkdownConverter();
        $document = (new MarkdownParser($converter->getEnvironment()))->parse($source);
        $walker = $document->walker();
        $protectedLines = [];
        while ($event = $walker->next()) {
            $node = $event->getNode();
            if ($event->isEntering() && ($node instanceof FencedCode || $node instanceof IndentedCode || $node instanceof HtmlBlock)) {
                for ($line = $node->getStartLine(); $line <= $node->getEndLine(); $line++) $protectedLines[$line] = true;
            }
        }

        $parts = preg_split('/(\r\n|\n|\r)/', $source, -1, PREG_SPLIT_DELIM_CAPTURE);
        for ($index = 0; $index < count($parts); $index += 2) {
            if (isset($protectedLines[intdiv($index, 2) + 1])) continue;
            $parts[$index] = preg_replace_callback(
                <<<'REGEX'
~(?<!`)(`+)(?!`).*?(?<!`)\1(?!`)(*SKIP)(*F)|(?<![!\\])\[(?<label>(?:\\.|[^\[\]\\]|\[(?&label)\])*)\]\(\h*(?:<(?<angled>[^<>]+)>|(?<bare>[^\s<>()]+))(?:\h+(?:"[^"]*"|'[^']*'|\([^()]*\)))?\h*\)~u
REGEX,
                static function (array $link) use ($matches): string {
                    return $matches($link['angled'] ?: $link['bare'])
                        ? $link['label'] : $link[0];
                },
                $parts[$index]
            ) ?? $parts[$index];
        }
        return implode('', $parts);
    }

    private static function wikiLink(string $value, callable $resolve): string
    {
        [$target, $label] = array_pad(explode('|', $value, 2), 2, '');
        return '[' . str_replace(['[', ']'], ['\\[', '\\]'], $label !== '' ? $label : $target)
            . '](' . self::linkDestination($target, $resolve) . ')';
    }

    private static function linkDestination(string $target, callable $resolve): string
    {
        $target = trim($target);
        if (preg_match('~^https?://~i', $target)) return '<' . str_replace([' ', '<', '>'], ['%20', '%3C', '%3E'], $target) . '>';
        if (preg_match('~^(?:imagem@|/?i/)(.+)$~iu', $target, $match)) {
            try {
                return '/i/' . PageSlugs::fromTitle($match[1], '')[0];
            } catch (\RuntimeException $error) {
                throw new \InvalidArgumentException('Destino de imagem inválido.', previous: $error);
            }
        }
        [$name, $fragment] = array_pad(explode('#', $target, 2), 2, '');
        return ($name === '' ? '' : '/' . $resolve($name))
            . ($fragment === '' ? '' : '#' . rawurlencode(Database::id($fragment)));
    }

    public static function withoutTextSize(string $source): string
    {
        if (stripos($source, 'tamanho') === false) return $source;
        return self::lines($source, static function (string $line): string {
            $line = preg_replace('~(\x60+).*?\1(*SKIP)(*F)|\{\{(?:TamanhoTexto:[^{}\r\n]*|/TamanhoTexto)\}\}~iu', '', $line);
            if (stripos($line, '{tamanho=') === false) return $line;
            do {
                $line = preg_replace('~(\x60+).*?\1(*SKIP)(*F)|(?<!\\\\)\[((?:[^\[\]\\\\]++|\\\\.|(?&brackets))*)\]\{tamanho=[1-7]\}(?(DEFINE)(?<brackets>\[(?:[^\[\]\\\\]++|\\\\.|(?&brackets))*\]))~iu', '$2', $line, -1, $removed);
            } while ($removed > 0);
            return $line;
        });
    }

    public static function section(string $source, string $section, bool $includeSubsections = true): string
    {
        if ($section === '') return $source;
        $level = null;
        $inside = $section === '!';
        $done = false;
        $result = [];
        $pattern = '/^ {0,3}(#{1,6})[ \t]+(.+?)\s*#*\s*$/u';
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

<?php

declare(strict_types=1);

namespace MDAWiki;

use DOMDocument;
use DOMElement;
use DOMXPath;
use League\CommonMark\GithubFlavoredMarkdownConverter;

final class MarkdownRenderer
{
    private NormalizedArticleHtml $article;

    public function __construct(private Database $db, private array $config)
    {
        $this->article = new NormalizedArticleHtml(
            $db,
            (int) $config['public_max_level'],
            $config['media_public_url'],
            $config['frontend_url']
        );
    }

    public static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function previewHtml(string $html): string
    {
        return $this->article->decorate($html, imageLinksOnly: true)['html'];
    }

    public function render(string $source, string $slug, array $templates = [], array $stack = []): array
    {
        $id = Database::id($slug);
        if (in_array($id, $stack, true) || count($stack) > 8) {
            throw new HttpError(422, 'include_cycle', 'Inclusão circular ou profunda demais: ' . $slug);
        }
        $stack[] = $id;
        $source = MarkdownSyntax::withoutTextSize($source);
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        if (is_file($autoload)) require_once $autoload;
        $converter = new GithubFlavoredMarkdownConverter([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 50,
            'max_delimiters_per_line' => 500,
        ]);
        $prefix = 'mdawiki' . bin2hex(random_bytes(12));
        $operations = [];
        $stash = static function (string $kind, string $value) use (&$operations, $prefix): string {
            $token = $prefix . count($operations) . 'x';
            $operations[$token] = [$kind, $value];
            return $token;
        };
        $alphabeticalItemIndent = null;
        $source = MarkdownSyntax::lines($source, static function (string $line) use ($stash, &$alphabeticalItemIndent): string {
            if ($alphabeticalItemIndent !== null && trim($line) !== '') {
                $indent = strspn($line, ' ');
                if ($indent === $alphabeticalItemIndent - 1 && preg_match('/^ *[-+*][ \t]+\S/', $line)) {
                    // Accept a bullet aligned under the space after the alphabetical marker.
                    $line = ' ' . $line;
                } elseif ($indent < $alphabeticalItemIndent) {
                    $alphabeticalItemIndent = null;
                }
            }
            if (preg_match('/^( *)([a-z]+|[IVXLCDM]+)\.(?:[ \t]+(\S.*))?[ \t]*$/D', $line, $m)) {
                $roman = ctype_upper($m[2]);
                $start = $roman ? self::roman($m[2]) : self::alphabeticalPosition($m[2]);
                if ($start > 0) {
                    $alphabeticalItemIndent = !$roman && $m[1] !== '' ? strlen($m[1]) + strlen($m[2]) + 2 : null;
                    $marker = '1' . str_repeat('0', $roman ? 0 : max(0, strlen($m[2]) - 4)) . ')';
                    $line = $m[1] . $marker . str_repeat(' ', max(1, strlen($m[2]) + 2 - strlen($marker)))
                        . $stash($roman ? 'roman' : 'alpha', (string) $start) . ($m[3] ?? '');
                }
            }
            if (preg_match('/^\s*::(video|incluir)\[([^\]]+)\](?:\{([^}]+)\})?\s*$/uD', $line, $m)) {
                return "\n" . $stash($m[1], $m[2] . "\n" . ($m[3] ?? '')) . "\n";
            }
            if (preg_match('/^\s*:::(?:(galeria|veja-tambem|alinhamento|colunas|cor)(?:\{([^}]+)\})?)?\s*$/D', $line, $m)) {
                return "\n" . $stash($m[1] ?? 'close', $m[2] ?? '') . "\n";
            }
            if (preg_match('/^\s*<!--.*-->\s*$/D', $line)) return '';
            if (preg_match('/^\h*\|/', $line)) {
                $line = preg_replace_callback(
                    '/(?<=\|)\h*::video\[([^\]|\n]+)\](?:\{([^}|\n]+)\})?\h*(?=\||$)/',
                    static fn(array $m): string => ' ' . $stash('video', $m[1] . "\n" . ($m[2] ?? '')) . ' ',
                    $line
                );
            }
            // Protect wiki attributes from Markdown emphasis without rewriting code spans.
            return preg_replace_callback(
                '/(`+)(.*?)\1|\{(align|width|height|caption|link|cor|alinhamento)=([^{}]+)\}|\{(sub|sup|sublinhado|quebra)\}/u',
                static fn(array $m): string => $m[0][0] === '`' ? $m[0]
                    : $stash('attribute', substr($m[0], 1, -1)),
                $line
            );
        });
        $body = (string) $converter->convert($source);
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="markdown-root">' . $body . '</div>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $root = $doc->getElementById('markdown-root');
        $xpath = new DOMXPath($doc);
        $meta = [
            'markdown' => true,
            'categories' => [],
            'links' => [],
            'external_links' => [],
            'includes' => [],
            'templates' => [],
            'images' => [],
            'image_refs' => [],
            'videos' => [],
            'headings' => [],
            'redirect' => null
        ];
        $chunks = [];
        foreach (iterator_to_array($xpath->query('.//li/descendant::text()[normalize-space()][1]', $root)) as $text) {
            if (!preg_match('/^' . $prefix . '\d+x/', $text->data, $m)) continue;
            [$kind, $start] = $operations[$m[0]];
            $li = $text->parentNode;
            while ($li instanceof DOMElement && $li->tagName !== 'li') $li = $li->parentNode;
            if (!$li instanceof DOMElement || $li->parentNode->nodeName !== 'ol') continue;
            $ol = $li->parentNode;
            if ($li === $ol->firstElementChild) {
                $ol->setAttribute('type', $kind === 'alpha' ? 'a' : 'I');
                $ol->setAttribute('start', $start);
            }
            $text->data = substr($text->data, strlen($m[0]));
        }
        foreach ($xpath->query('.//h1|.//h2|.//h3|.//h4|.//h5|.//h6', $root) as $heading) {
            $title = $heading->textContent;
            $anchor = Database::id($title);
            $heading->setAttribute('id', $anchor);
            $meta['headings'][] = ['title' => $title, 'id' => $anchor, 'level' => (int) $heading->tagName[1]];
        }
        $blocks = [];
        foreach ($xpath->query('.//p|.//a[img]', $root) as $node) {
            if ($node->tagName === 'p') {
                $kind = $operations[$node->textContent][0] ?? null;
                if ($kind === 'close') {
                    array_pop($blocks);
                } elseif (in_array($kind, ['galeria', 'veja-tambem', 'alinhamento', 'colunas', 'cor'], true)) {
                    $blocks[] = $kind;
                }
            } elseif (in_array('galeria', $blocks, true)) {
                $node->setAttribute('class', 'wiki-gallery-item');
            }
        }
        foreach ($xpath->query('.//td|.//th', $root) as $cell) {
            $token = $cell->textContent;
            if (($operations[$token][0] ?? null) !== 'video') continue;
            $cell->textContent = '';
            $cell->appendChild($doc->createElement('p', $token));
        }
        foreach (iterator_to_array($xpath->query('.//img', $root)) as $image) {
            $this->image($image, $meta, $operations, $prefix, $converter);
        }
        foreach (iterator_to_array($xpath->query('.//a', $root)) as $link) {
            if ($link->hasAttribute('data-image-click')) {
                $link->removeAttribute('data-image-click');
                continue;
            }
            $this->link($link, $slug, $meta);
        }
        $indexRoot = $root->cloneNode(true);
        $index = new DOMXPath($doc);
        foreach (iterator_to_array($index->query('.//*[contains(concat(" ", normalize-space(@class), " "), " wiki-image-caption ") or contains(concat(" ", normalize-space(@class), " "), " wiki-gallery-item ")]', $indexRoot)) as $caption) {
            $caption->parentNode->removeChild($caption);
        }
        $text = $this->inlineAttributes($indexRoot->textContent, $operations, $prefix, plain: true);

        $blocks = [];
        foreach (iterator_to_array($xpath->query('.//p', $root)) as $p) {
            $token = $p->textContent;
            if (!isset($operations[$token])) continue;
            [$kind, $value] = $operations[$token];
            [$target, $options] = array_pad(explode("\n", $value, 2), 2, '');
            if ($kind === 'video') {
                if (($video = MarkdownSyntax::video($target)) === null) throw new HttpError(422, 'invalid_video', 'Vídeo não reconhecido.');
                $meta['videos'][] = $target;
                $dimensions = ['width' => 560, 'height' => 315];
                foreach (preg_split('/\s+/', $options, -1, PREG_SPLIT_NO_EMPTY) as $option) {
                    if (!preg_match('/^(width|height)=([1-9]\d{0,3})$/D', $option, $dimension)) {
                        throw new HttpError(422, 'invalid_video', 'Dimensão de vídeo inválida.');
                    }
                    $dimensions[$dimension[1]] = (int) $dimension[2];
                }
                $chunks[$token] = '<iframe width="' . $dimensions['width'] . '" height="' . $dimensions['height']
                    . '" src="https://www.youtube-nocookie.com/embed/' . $video
                    . '" title="Vídeo do YouTube" loading="lazy" allowfullscreen></iframe>';
            } elseif ($kind === 'incluir') {
                $chunks[$token] = $this->include($target, $options, $meta, $stack);
            } elseif ($kind === 'close') {
                if ($blocks === []) throw new HttpError(422, 'invalid_block', 'Fechamento de bloco sem abertura.');
                $chunks[$token] = '</' . array_pop($blocks) . '>';
            } else {
                [$tag, $class, $style] = match ($kind) {
                    'galeria' => ['div', 'imagens wiki-gallery', ''],
                    'veja-tambem' => ['aside', 'wiki-related', ''],
                    'alinhamento' => ['div', '', 'text-align:' . match ($target) {
                        'lado=direita' => 'right',
                        'lado=centro' => 'center',
                        default => 'left',
                    }],
                    'cor' => ['div', '', preg_match('/^valor=(#[0-9a-f]{3,8}|[a-z]{1,20})$/iD', $target, $color)
                        ? 'color:' . $color[1] : ''],
                    'colunas' => ['div', 'colunas', 'column-count:' . max(1, min(6, (int) substr($target, 11)))],
                    default => throw new HttpError(422, 'invalid_block', 'Bloco Markdown inválido.'),
                };
                $blocks[] = $tag;
                $chunks[$token] = '<' . $tag . ' class="' . $class . '" style="' . $style . '">';
            }
            $p->parentNode->replaceChild($doc->createComment($token), $p);
        }
        if ($blocks !== []) throw new HttpError(422, 'invalid_block', 'Há um bloco Markdown sem fechamento.');
        $html = '';
        foreach ($root->childNodes as $node) $html .= $doc->saveHTML($node);
        $html = preg_replace_callback('/<!--(' . $prefix . '\d+x)-->/', static fn(array $m): string => $chunks[$m[1]], $html);
        $html = $this->inlineAttributes($html, $operations, $prefix);
        $html = preg_replace_callback('/' . $prefix . '\d+x/', static function (array $match) use ($operations): string {
            [$kind, $value] = $operations[$match[0]];
            if ($kind !== 'attribute') return '';
            return $value === 'quebra' ? '<br>' : self::e('{' . $value . '}');
        }, $html);
        $cardMeta = ['links' => [], 'images' => [], 'image_refs' => [], 'templates' => []];
        $cardHtml = PageTemplateHtml::render($templates, $slug,
            function (string $name, string $width, bool $template = false) use (&$cardMeta): string {
                [$name] = PageSlugs::fromTitle($name, '');
                $file = $this->article->image($name);
                $url = rtrim($this->config['media_public_url'], '/') . '/' . ($file['storage_key'] ?? Media::MISSING_IMAGE);
                $cardMeta['images'][] = $url;
                $cardMeta['image_refs'][] = ['name' => $name, 'url' => $url, 'image_id' => $file['image_id'] ?? null,
                    'template' => $template ? 'S' : 'N'];
                $cardMeta['templates'][] = 'Imagem:' . $name;
                $href = '/i/' . rawurlencode($file['slug'] ?? $name);
                $size = $width === '100%' ? ' style="width:100%;max-width:100%;height:auto"' : ' width="' . $width . '"';
                return '<a href="' . self::e($href) . '"><img src="' . self::e($url) . '" alt="'
                    . self::e($name) . '"' . $size . '></a>';
            },
            function (string $name, string $label) use (&$cardMeta): string {
                try {
                    [$slug, $identifier] = PageSlugs::fromTitle($name, '');
                } catch (\RuntimeException) {
                    return self::e($label);
                }
                $page = NormalizedPageRepository::lookup($this->db, $slug);
                $target = $page['slug'] ?? $slug;
                $cardMeta['links'][] = ['id' => $identifier, 'slug' => $target, 'title' => $label, 'hash' => ''];
                $class = $page ? '' : ' class="link_nok text-danger"';
                return '<a' . $class . ' href="' . self::e(rtrim($this->config['frontend_url'], '/')
                    . '/' . rawurlencode($target) . '/') . '">' . self::e($label) . '</a>';
            }
        );
        $this->merge($meta, $cardMeta, true);
        return $meta + ['html' => $cardHtml . $html, 'text' => trim(preg_replace('/' . $prefix . '\d+x/', '', $text))];
    }

    private static function alphabeticalPosition(string $label): int
    {
        $position = 0;
        foreach (str_split($label) as $letter) {
            $digit = ord($letter) - ord('a') + 1;
            if ($position > intdiv(PHP_INT_MAX - $digit, 26)) return 0;
            $position = $position * 26 + $digit;
        }
        return $position;
    }

    private static function roman(string $marker): int
    {
        if (!preg_match('/^M{0,3}(?:CM|CD|D?C{0,3})(?:XC|XL|L?X{0,3})(?:IX|IV|V?I{0,3})$/D', $marker)) return 0;
        $values = ['I' => 1, 'V' => 5, 'X' => 10, 'L' => 50, 'C' => 100, 'D' => 500, 'M' => 1000];
        $total = 0;
        $previous = 0;
        foreach (str_split(strrev($marker)) as $letter) {
            $value = $values[$letter];
            $total += $value < $previous ? -$value : $value;
            $previous = $value;
        }
        return $total;
    }

    private function include(string $target, string $options, array &$meta, array $stack): string
    {
        [$path, $fragment] = array_pad(explode('#', ltrim($target, '/'), 2), 2, '');
        $name = rawurldecode($path);
        $row = NormalizedPageRepository::lookup($this->db, $name);
        $redirects = new PageRedirects($this->db);
        $visited = [];
        while ($row && $row['is_searchable'] && $row['kind'] === 'article' && trim($row['source'] ?? '') === '') {
            if (isset($visited[$row['id']])) {
                $row = null;
                break;
            }
            $visited[$row['id']] = true;
            $destination = $redirects->destination((int) $row['id']);
            if ($destination === null) break;
            $row = NormalizedPageRepository::lookup($this->db, $destination['slug']);
        }
        if (!$row || !$row['is_searchable'] || $row['kind'] === 'system' || $row['kind'] === 'image') {
            return '<strong>Página incluída não encontrada: ' . self::e($name) . '</strong>';
        }
        $section = $options === 'parte=introducao' ? '!' : $fragment;
        $meta['includes'][] = [$row['slug'], $section];
        $source = MarkdownSyntax::section($row['source'] ?? '', $section, includeSubsections: $options !== 'subsecoes=nao');
        $templates = $section === '' || $section === '!' ? (new PageTemplates($this->db))->load((int) $row['id']) : [];
        $included = $this->render($source, $row['slug'], $templates, $stack);
        $this->merge($meta, $included);
        return $included['html'];
    }

    private function merge(array &$meta, ?array $rendered, bool $prepend = false): void
    {
        foreach (['links', 'external_links', 'templates', 'images', 'image_refs', 'videos', 'headings'] as $key) {
            if ($prepend) {
                $meta[$key] = [...($rendered[$key] ?? []), ...$meta[$key]];
            } else {
                array_push($meta[$key], ...($rendered[$key] ?? []));
            }
        }
    }

    private function isWikiHost(string $host): bool
    {
        return in_array(strtolower($host), [
            'mda.wiki.br', 'www.mda.wiki.br', strtolower((string) parse_url($this->config['frontend_url'], PHP_URL_HOST)),
        ], true);
    }

    public function unlinkMissing(string $source, string $href): string
    {
        return MarkdownSyntax::unlink($source, function (string $destination) use ($href): bool {
            $parts = parse_url(html_entity_decode($destination, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($parts === false || (isset($parts['host']) && !$this->isWikiHost($parts['host']))
                || (isset($parts['scheme']) && !in_array(strtolower($parts['scheme']), ['http', 'https'], true))) return false;
            $path = rawurldecode(trim($parts['path'] ?? '', '/'));
            return $path !== '' && PageRelations::missingHref($path) === $href;
        });
    }

    private function link(DOMElement $link, string $slug, array &$meta): void
    {
        $href = $link->getAttribute('href');
        $parts = parse_url($href);
        if ($parts === false) return;
        if (isset($parts['host']) && !$this->isWikiHost($parts['host'])) {
            if (in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
                $meta['external_links'][] = ['url' => $href, 'title' => $link->textContent];
            }
            return;
        }
        if (isset($parts['scheme']) && !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) return;
        $path = rawurldecode(trim($parts['path'] ?? '', '/'));
        $fragment = rawurldecode($parts['fragment'] ?? '');
        if ($path === '' && $fragment === '') return;
        if ($path === '' && isset($parts['host'])) return;
        if (str_starts_with($path, 'i/') || str_contains($path, '/')) return;
        try {
            [$canonical, $identifier] = PageSlugs::fromTitle($path !== '' ? $path : $slug, '');
        } catch (\RuntimeException) {
            return;
        }
        $page = NormalizedPageRepository::lookup($this->db, $canonical);
        $name = $page['slug'] ?? $canonical;
        $meta['links'][] = ['id' => $identifier, 'slug' => $name, 'title' => $link->textContent, 'hash' => $fragment];
        $link->setAttribute('href', ($path === '' ? '' : $this->config['frontend_url'] . '/' . rawurlencode($name))
            . ($fragment === '' ? '' : '#' . rawurlencode(Database::id($fragment))));
    }

    private function image(DOMElement $image, array &$meta, array $operations, string $prefix, GithubFlavoredMarkdownConverter $converter): void
    {
        $src = $image->getAttribute('src');
        if (!preg_match('~^/i/([^/?#]+)$~D', $src, $match)) {
            $meta['images'][] = $src;
            return;
        }
        $name = rawurldecode($match[1]);
        $file = $this->article->image($name);
        $url = rtrim($this->config['media_public_url'], '/') . '/' . ($file['storage_key'] ?? Media::MISSING_IMAGE);
        $meta['image_refs'][] = ['name' => $name, 'url' => $url, 'image_id' => $file['image_id'] ?? null, 'template' => 'N'];
        $meta['templates'][] = 'Imagem:' . $name;
        $image->setAttribute('src', $url);
        $attributes = [];
        $next = $image->nextSibling;
        if ($next instanceof \DOMText) {
            $rest = $next->data;
            while (preg_match('/^' . $prefix . '\d+x/', $rest, $m)) {
                [, $value] = $operations[$m[0]];
                [$key, $value] = array_pad(explode('=', $value, 2), 2, '');
                $attributes[$key] = rawurldecode($value);
                $rest = substr($rest, strlen($m[0]));
            }
            $next->data = $rest;
        }
        $doc = $image->ownerDocument;
        $figure = $doc->createElement('span');
        $align = $attributes['align'] ?? '';
        $figure->setAttribute('class', 'wiki-image' . (in_array($align, ['left', 'right', 'center'], true) ? ' wiki-image-' . $align : ''));
        foreach (['width', 'height'] as $dimension) {
            if (preg_match('/^[1-9]\d{0,3}$/D', $attributes[$dimension] ?? '')) $image->setAttribute($dimension, $attributes[$dimension]);
        }
        if (!isset($attributes['width'])) $image->setAttribute('style', 'max-width:150px');
        $parent = $image->parentNode;
        $parent->replaceChild($figure, $image);
        $link = $attributes['link'] ?? '/i/' . rawurlencode($file['slug'] ?? $name);
        if ($parent->nodeName !== 'a' && $link !== '-' && !preg_match('/[\x00-\x20\x7f]/', $link) && preg_match('~^(?:/(?![/\\\\])|https?://)~i', $link)) {
            $anchor = $doc->createElement('a');
            $anchor->setAttribute('href', $link);
            $anchor->setAttribute('data-image-click', '1');
            $figure->appendChild($anchor)->appendChild($image);
        } else {
            $figure->appendChild($image);
        }
        if (isset($attributes['caption'])) {
            $caption = $doc->createElement('span');
            $caption->setAttribute('class', 'wiki-image-caption');
            $captionDoc = new DOMDocument();
            $captionDoc->loadHTML(
                '<?xml encoding="UTF-8"><div id="caption-root">' . $converter->convert($attributes['caption']) . '</div>',
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
            );
            $paragraph = $captionDoc->getElementById('caption-root')->firstElementChild;
            if ($paragraph?->tagName === 'p') {
                foreach ($paragraph->childNodes as $child) $caption->appendChild($doc->importNode($child, true));
            } else {
                $caption->appendChild($doc->createTextNode($attributes['caption']));
            }
            $figure->appendChild($caption);
        }
    }

    private function inlineAttributes(string $html, array $operations, string $prefix, bool $plain = false): string
    {
        return preg_replace_callback('/\[([^\[\]\n]+)\](' . $prefix . '\d+x)/', static function (array $m) use ($operations, $plain): string {
            [, $attribute] = $operations[$m[2]];
            [$key, $value] = array_pad(explode('=', $attribute, 2), 2, '');
            $rendered = match (true) {
                $key === 'sub' || $key === 'sup' => '<' . $key . '>' . $m[1] . '</' . $key . '>',
                $key === 'alinhamento' && in_array($value, ['centro', 'direita'], true)
                    => '<span class="d-block ' . ($value === 'centro' ? 'text-center' : 'text-end') . '">' . $m[1] . '</span>',
                $key === 'sublinhado' => '<u>' . $m[1] . '</u>',
                $key === 'cor' && preg_match('/^(?:#[0-9a-f]{3,8}|[a-z]{1,20})$/iD', $value) => '<span style="color:' . $value . '">' . $m[1] . '</span>',
                default => $m[0],
            };
            return $plain && $rendered !== $m[0] ? $m[1] : $rendered;
        }, $html);
    }
}

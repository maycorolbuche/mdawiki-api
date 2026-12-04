<?php
declare(strict_types=1);

namespace MDAWiki;

final class LegacyMarkdownConverter
{
    public function convert(string $source): string
    {
        $source = str_replace(["\r\n", "\r"], "\n", $source);
        $tokens = [];
        $codeBlocks = [];
        $prefix = 'mdaconverter' . bin2hex(random_bytes(8));
        $protect = static function (string $value, bool $code = false) use (&$tokens, &$codeBlocks, $prefix): string {
            $token = $prefix . (count($tokens) + count($codeBlocks)) . 'x';
            if ($code) $codeBlocks[$token] = $value;
            else $tokens[$token] = $value;
            return $token;
        };
        $source = preg_replace_callback('~\[codigo\](.*?)\[/codigo\]|/\*(.*?)\*/~isu', static function (array $m) use ($protect): string {
            if (isset($m[2])) return "\n" . $protect('<!-- ' . str_replace(['--', "\n"], ['–', ' '], trim($m[2])) . ' -->') . "\n";
            preg_match_all('/`+/', $m[1], $runs);
            $fence = str_repeat('`', max([2, ...array_map('strlen', $runs[0])]) + 1);
            return "\n\n" . $protect($fence . "\n" . trim($m[1], "\n") . "\n" . $fence, true) . "\n\n";
        }, $source);
        if (preg_match('/<\/?[a-z][a-z0-9]*(?:\s|>)/i', $source)) {
            throw new \RuntimeException('HTML no conteúdo requer revisão.');
        }
        $source = preg_replace_callback('/\{\{(Imagem|Incluir|Video|Refer[eê]ncias|Mais Links):\s*(.*?)\}\}/isu',
            function (array $m) use ($protect): string {
                $name = Database::id($m[1]);
                $value = trim($m[2]);
                return match ($name) {
                    'imagem' => $protect($this->image($value)),
                    'incluir' => "\n\n" . $protect($this->include($value)) . "\n\n",
                    'video' => "\n\n" . $protect($this->video($value)) . "\n\n",
                    'referencias' => "\n\n" . $protect($this->references($value)) . "\n\n",
                    'mais_links' => '',
                };
            }, $source);
        $source = self::withoutLegacyTextSize($source);
        $source = preg_replace('~\{\{(?:Cor:[^{}\n]*|/Cor)\}\}~iu', '', $source);
        $source = preg_replace_callback('/\{\{(Imagens|Centro|Direita|Colunas:\d+)\}\}|\{\{\/(Imagens|Centro|Direita|Colunas)\}\}/iu',
            static function (array $m) use ($protect): string {
                $name = mb_strtolower($m[1]);
                $directive = match ($name) {
                    'imagens' => ':::galeria',
                    'centro' => ':::alinhamento{lado=centro}',
                    'direita' => ':::alinhamento{lado=direita}',
                    '' => ':::',
                    default => ':::colunas{quantidade=' . substr($name, 8) . '}',
                };
                return "\n\n" . $protect($directive) . "\n\n";
            }, $source);
        $tables = [];
        $source = preg_replace_callback('/(?:(^\h*\{\|([^|]*(?:\|(?!\})[^|]*)*)\|\}\h*$)|\{\|([^|]*(?:\|(?!\})[^|]*)*)\|\})/msu',
            function (array $m) use ($protect, &$tables, &$tokens): string {
                $token = $protect($this->table($m[3] ?? $m[2], $tokens));
                if ($m[1] !== '') {
                    $tables[$token] = true;
                    return $token;
                }
                return "\n\n" . $token . "\n\n";
            }, $source);
        $source = preg_replace("/^;((?:\[\[[^\]\n]+\]\]|[^:\n])+):\h*(.*)$/m", "*'''$1''' $2", $source);
        $source = preg_replace("/^;([^:\n]+)$/m", "\n'''$1'''\n", $source);
        $source = preg_replace('/^:\h*(\S.*)$/m', "\n$1\n", $source);
        // Keep a prose introduction inside the active requirement when it precedes a third-level list.
        $source = preg_replace_callback(
            '/^([#@%*][^\n]*)\n(\h*(?![#@%*=]|\[\[[#@%]=|---\h*$|' . $prefix . ')\S[^\n]*)\n'
            . '(?=([#@%*])[#@%*]{2}(?![#@%*]))/mu',
            static fn (array $m): string => $m[1] . "\n" . $m[3] . '*' . trim($m[2]) . "\n",
            $source
        );
        // Recover a missing top-level item from the text introducing its sublist.
        $source = preg_replace_callback(
            '/^(\h*(?![#@%*=]|\[\[[#@%]=|---\h*$|' . $prefix . ')\S[^\n]*)\n(?:\h*\n)*'
            . '([#@%*][#@%*](?![#@%*])[^\n]*(?:\n[#@%*](?=[#@%*]|\[\[[#@%]=)[^\n]*)*)/mu',
            static fn (array $m): string => '*' . trim($m[1]) . "\n" . preg_replace('/^[#@%*]/m', '*', $m[2]),
            $source
        );
        $source = preg_replace("/^\h*'''(={2,6}[^=\n]+={2,6})'''\h*$/mu", '$1', $source);
        $source = preg_replace('/^---(?=[^\s-])/m', "---\n\n", $source);
        $source = preg_replace('/^\h*(={2,6})([^=\n]+)\1(?=\S)/mu', "$0\n\n", $source);
        $counters = [];
        $previous = '';
        $result = [];
        $plain = false;
        $itemIndent = '';
        foreach (explode("\n", $source) as $line) {
            if (isset($tables[$line])) {
                if ($previous === '' && $result !== [] && end($result) !== '') $result[] = '';
                if ($previous !== '') {
                    $tokens[$line] = str_replace("\n", "\n" . $itemIndent, $tokens[$line]);
                }
                $result[] = ($previous !== '' ? $itemIndent : '') . $line;
                if ($previous === '') $result[] = '';
                $plain = false;
                continue;
            }
            if (preg_match('/^([#@%*]*)(?:\[\[([#@%])=?(\d+)\]\])?(.*)$/u', $line, $list) && ($list[1] !== '' || $list[2] !== '')) {
                $plain = false;
                $levels = $list[1] . $list[2];
                $depth = strlen($levels) - 1;
                if ($depth > strlen($previous)) throw new \RuntimeException('Lista com salto de nível: ' . $levels);
                // The open parent items determine indentation, even if legacy prefixes disagree.
                $levels = substr($previous, 0, $depth) . $levels[$depth];
                if ($previous === '' && $result !== [] && end($result) !== '') $result[] = '';
                $counters = array_slice($counters, 0, $depth + 1);
                $number = $list[3] !== '' ? (int) $list[3] : (($previous[$depth] ?? '') === $levels[$depth] ? ($counters[$depth] ?? 0) + 1 : 1);
                if ($depth > 0 && !isset($counters[$depth - 1])) throw new \RuntimeException('Sublista sem item pai.');
                $indent = '';
                for ($i = 0; $i < $depth; $i++) $indent .= str_repeat(' ', strlen(self::marker($levels[$i], $counters[$i])) + 1);
                $counters[$depth] = $number;
                $marker = self::marker($levels[$depth], $number);
                $itemIndent = $indent . str_repeat(' ', strlen($marker) + 1);
                $content = preg_replace('/^(\d{1,9})([.)])(?=\h)/', '$1\\\\$2', trim($list[4]));
                if ($marker === '-' && $content === '') {
                    // An empty dash immediately after text can become a Setext heading.
                    $content = '<!-- -->';
                }
                $result[] = $indent . $marker . ($content !== '' ? ' ' . $this->inline($content) : '');
                $previous = $levels;
                continue;
            }
            if ($previous !== '' && trim($line) !== '') $result[] = '';
            $previous = '';
            $counters = [];
            if (preg_match('/^\s*(={2,6})([^=]+)\1\s*$/u', $line, $m)) {
                $result[] = str_repeat('#', strlen($m[1])) . ' ' . $this->inline(trim($m[2]));
            } elseif (trim($line) === '---') {
                array_push($result, '', '---', '');
            } else {
                $isPlain = trim($line) !== '' && !str_starts_with(ltrim($line), $prefix);
                if ($isPlain && $plain) $result[array_key_last($result)] .= '\\';
                $plain = $isPlain;
                if ($isPlain) {
                    $line = preg_replace('/(?<![\x27*\\\\])\*([^\s*\x27\n](?:[^*\n]*?[^\s*\n])?)\*(?!\x27)/u', '\\\\*$1\\\\*', ltrim($line, " \t"));
                }
                $result[] = $this->inline($line);
                continue;
            }
            $plain = false;
        }
        $output = implode("\n", $result);
        // Markdown emphasis must close at each paragraph boundary, even when the wiki span continues.
        $continuation = '(?:\x5c\n|\n\h*\n(?!' . $prefix . '|[#*>\x27]|\d+[.)]\h|\s))';
        $output = preg_replace_callback('/(?<!\x27)(\x27{2,3})(?!\x27|\s)([^\n]*' . $continuation
            . '(?:[^\n]*' . $continuation . ')*[^\n]*?\S)\1(?!\x27)/u',
            static function (array $m): string {
                $marker = str_repeat('*', strlen($m[1]) - 1);
                $paragraphs = preg_split('/\n\h*\n/', $m[2]);
                return $marker . implode($marker . "\n\n" . $marker, array_map('trim', $paragraphs)) . $marker;
            }, $output);
        if (preg_match('/\{\{[^}\r\n]{0,80}|\[\[[^\]\r\n]{0,80}|\{\||\[\/?codigo\]/iu', $output, $m)) {
            throw new \RuntimeException('Marcação wiki sem conversão: ' . $m[0]);
        }
        $output = strtr($output, $tokens);
        $output = preg_replace_callback('/^:::galeria\h*\n(.*?)^:::\h*$/ms', function (array $gallery): string {
            $items = trim($gallery[1], "\n");
            $items = preg_replace_callback('/^(!\[[^\n]*?\]\([^\s()]+\))((?:\{[^{}\n]+\})+)$/m',
                static function (array $image): string {
                    preg_match_all('/\{(link|caption)=([^{}\n]+)\}/', $image[2], $attributes);
                    $options = array_combine($attributes[1], $attributes[2]);
                    if (!isset($options['link'], $options['caption'])) return $image[0];
                    $destination = rawurldecode($options['link']);
                    if (!preg_match('~^/[\p{L}\p{M}\p{N}/_-]+$~uD', $destination)) return $image[0];

                    $caption = rawurldecode($options['caption']);
                    $label = preg_replace_callback('/\[([^\]\n]+)\]\(([^()\n]+)\)/', static function (array $link) use ($destination): string {
                        return Database::id(rawurldecode($link[2])) === Database::id($destination) ? $link[1] : $link[0];
                    }, $caption);
                    if ($label === $caption || preg_match('/(?<!\\\\)[\[\]]/', $label)) return $image[0];
                    if (str_starts_with($destination, '/Especialidade-')) {
                        $label = str_replace("**\\\n", '**', $label);
                    }
                    $layout = preg_replace('/\{(?:link|caption)=[^{}\n]+\}/', '', $image[2]);
                    return '[' . $image[1] . $layout . $label . '](' . $destination . ')';
                }, $items);
            return ":::galeria\n" . $items . "\n:::";
        }, $output);
        $output = preg_replace('/\n(?:\h*\n){2,}/', "\n\n", $output);
        $output = self::compactAlignmentBlocks($output);
        $output = trim(strtr($output, $codeBlocks));
        return $output === '' ? '' : $output . "\n";
    }

    private static function compactAlignmentBlocks(string $output): string
    {
        $lines = explode("\n", $output);
        $blocks = [];
        $result = [];
        foreach ($lines as $i => $line) {
            if (preg_match('/^:::(alinhamento|galeria|veja-tambem|colunas|cor)(?:\{[^}]*\})?\h*$/D', $line, $block)) {
                $blocks[] = $block[1];
            } elseif (trim($line) === ':::') {
                array_pop($blocks);
            } elseif (trim($line) === '') {
                $previous = $lines[$i - 1] ?? '';
                $next = $lines[$i + 1] ?? '';
                if (str_starts_with($previous, '::incluir[') && str_starts_with($next, ':::alinhamento{')) continue;
                if (end($blocks) === 'alinhamento'
                    && (str_starts_with($previous, ':::alinhamento') || trim($next) === ':::')) continue;
            }
            $result[] = $line;
        }
        return implode("\n", $result);
    }

    private static function marker(string $style, int $number): string
    {
        return match ($style) {
            '*' => '-',
            '@' => self::alphabetical($number) . '.',
            '%' => self::roman($number) . '.',
            default => $number . '.',
        };
    }

    private static function alphabetical(int $number): string
    {
        if ($number < 1) throw new \RuntimeException('Posição alfabética inválida.');
        $label = '';
        while ($number > 0) {
            $number--;
            $label = chr(ord('a') + $number % 26) . $label;
            $number = intdiv($number, 26);
        }
        return $label;
    }

    private static function roman(int $number): string
    {
        if ($number < 1 || $number > 3999) throw new \RuntimeException('Número romano fora do intervalo.');
        $result = '';
        foreach ([1000=>'M', 900=>'CM', 500=>'D', 400=>'CD', 100=>'C', 90=>'XC', 50=>'L', 40=>'XL', 10=>'X', 9=>'IX', 5=>'V', 4=>'IV', 1=>'I'] as $value => $symbol) {
            $result .= str_repeat($symbol, intdiv($number, $value));
            $number %= $value;
        }
        return $result;
    }

    private function inline(string $value): string
    {
        // GFM autolinks treat an encoded ampersand as part of the URL.
        $value = preg_replace_callback('~https?://[^\s<>\[\]"\x27]+~iu',
            static fn (array $url): string => str_ireplace('&amp;', '&', $url[0]), $value);
        $value = preg_replace_callback('/\[\[([^\[\]]+)\]\]/u',
            static fn (array $m): string => self::wikiLink($m[1]), $value);
        // Asterisks used as note markers must not form Markdown emphasis delimiters.
        $value = preg_replace_callback("/'''(\h*)(\*+)(\h*)'''|''(\h*)(\*+)(\h*)''/u", static function (array $m): string {
            $offset = isset($m[4]) ? 4 : 1;
            return $m[$offset] . str_replace('*', '\\*', $m[$offset + 1]) . $m[$offset + 2];
        }, $value);
        $value = preg_replace_callback("/'''(\h*)(\S(?:.*?\S)?)(\h*)'''([\p{L}\p{N}]?)/u", static function (array $m): string {
            $space = $m[4] !== '' && $m[3] === '' && preg_match('/\p{P}$/u', $m[2]) ? ' ' : '';
            return $m[1] . '**' . $m[2] . '**' . $m[3] . $space . $m[4];
        }, $value);
        $value = preg_replace("/''(\h*)(\S(?:.*?\S)?)(\h*)''/u", '$1*$2*$3', $value);
        $value = preg_replace('/__(.+?)__/u', '[$1]{sublinhado}', $value);
        $value = preg_replace('/\{\{(Sup|Sub)\}\}(.+?)\{\{\/\1\}\}/iu', '[$2]{$1}', $value);
        // A trailing legacy break would become a literal backslash at the end of a Markdown block.
        $value = preg_replace('~(?:-//-\h*)+$~D', '', $value);
        return str_replace(['{Sup}', '{Sub}', '-//-'], ['{sup}', '{sub}', "\\\n"], $value);
    }

    public static function wikiLink(string $value, ?callable $resolve = null): string
    {
        [$target, $label] = array_pad(explode('|', $value, 2), 2, '');
        return '[' . str_replace(['[', ']'], ['\\[', '\\]'], $label !== '' ? $label : $target)
            . '](' . self::destination($target, $resolve) . ')';
    }

    private static function destination(string $target, ?callable $resolve = null): string
    {
        $target = trim($target);
        if (preg_match('~^https?://~i', $target)) return '<' . str_replace([' ', '<', '>'], ['%20', '%3C', '%3E'], $target) . '>';
        if (preg_match('~^(?:imagem@|/?i/)(.+)$~iu', $target, $match)) {
            try {
                return '/i/' . PageSlugs::fromTitle($match[1], '')[0];
            } catch (\RuntimeException $error) {
                if ($resolve === null) throw $error;
                throw new \InvalidArgumentException('Destino de imagem inválido.', previous: $error);
            }
        }
        [$name, $fragment] = array_pad(explode('#', $target, 2), 2, '');
        return ($name === '' ? '' : '/' . ($resolve === null ? PageSlugs::fromTitle($name, '')[0] : $resolve($name)))
            . ($fragment === '' ? '' : '#' . rawurlencode(Database::id($fragment)));
    }

    private function image(string $value): string
    {
        $items = preg_split('/\[\[[^\]]+\]\](*SKIP)(*F)|\|/u', $value);
        $name = trim(array_shift($items));
        $attributes = '';
        foreach ($items as $item) {
            $item = trim($item);
            if (!str_contains($item, '=')) {
                // In the legacy template, the last positional image name wins.
                if ($item !== '') $name = $item;
                continue;
            }
            [$key, $option] = explode('=', $item, 2);
            $key = Database::id($key);
            $attributes .= match ($key) {
                'alinhamento' => '{align=' . strtolower(trim($option)) . '}',
                'largura' => '{width=' . trim($option) . '}',
                'altura' => '{height=' . trim($option) . '}',
                'legenda' => '{caption=' . rawurlencode($this->inline($option)) . '}',
                'link' => '{link=' . rawurlencode(in_array($option, ['*', '-'], true) ? '-' : trim(self::destination($option), '<>')) . '}',
                default => throw new \RuntimeException('Opção de imagem sem conversão: ' . $key),
            };
        }
        return '![' . str_replace(['[', ']'], ['\\[', '\\]'], $name) . '](' . self::destination('imagem@' . $name) . ')' . $attributes;
    }

    private function include(string $value): string
    {
        if (str_ends_with($value, '#!')) return '::incluir[' . self::destination(substr($value, 0, -2)) . ']{parte=introducao}';
        return '::incluir[' . self::destination($value) . ']' . (str_contains($value, '#') ? '{subsecoes=nao}' : '');
    }

    private function video(string $url): string
    {
        $parts = explode('|', $url);
        $url = trim(array_shift($parts));
        if (MarkdownSyntax::video($url) === null) throw new \RuntimeException('Formato de vídeo sem conversão.');
        $options = [];
        foreach ($parts as $part) {
            [$key, $width] = array_pad(explode('=', $part, 2), 2, '');
            $name = ['largura'=>'width', 'altura'=>'height'][Database::id($key)] ?? null;
            if (!$name || !preg_match('/^[1-9]\d{0,3}$/D', trim($width))) throw new \RuntimeException('Dimensão de vídeo inválida.');
            $options[] = $name . '=' . trim($width);
        }
        return '::video[' . $url . ']' . ($options === [] ? '' : '{' . implode(' ', $options) . '}');
    }

    private function table(string $table, array $tokens): string
    {
        if (preg_match('/^\|!(?!class="backg[12]"!-)[^!\n]+!/m', $table)) {
            throw new \RuntimeException('Tabela de imagens ou com estilo próprio requer conferência do layout.');
        }
        [$options, $body] = array_pad(explode("\n", $table, 2), 2, '');
        $options = trim($options);
        $rows = preg_split('/^\|(?:![^!\n]*!)?-\h*$/m', $body, -1, PREG_SPLIT_NO_EMPTY);
        $rows = array_values(array_filter($rows, static fn (string $row): bool => trim($row) !== ''));
        if ($rows === []) return '';
        if ($options !== '' && !preg_match('/^class="tabela-(?:artigo|dados|imgs)"(?:\s+style="width:\s*(?:(?:100|[1-9]\d?)%|[1-9]\d*px);")?$/iD', $options)) {
            throw new \RuntimeException('Tabela com opções que exigem revisão.');
        }
        $cells = [];
        foreach ($rows as $row) {
            $columns = preg_split('/^\|/m', trim($row));
            if (trim(array_shift($columns)) !== '' || $columns === []) throw new \RuntimeException('Tabela fora do padrão de linhas.');
            $cells[] = array_map(static fn (string $cell): string => trim(preg_replace('/^---(?!-)\h*/m', '', $cell)), $columns);
        }
        $width = count($cells[0] ?? []);
        if (!$width || count(array_filter($cells, static fn (array $row): bool => count($row) !== $width))) {
            throw new \RuntimeException('Tabela com número variável de colunas.');
        }
        array_splice($cells, 1, 0, [array_fill(0, $width, '---')]);
        return implode("\n", array_map(function (array $row) use ($tokens): string {
            $cells = array_map(function (string $cell) use ($tokens): string {
                // Preserve explicit line breaks and stanza gaps in verse cells.
                if (preg_match('/ {2,}\n/', $cell)) {
                    $cell = preg_replace('/\h*\n\h*\n(?:\h*\n)*/', ' {quebra}{quebra} ', $cell);
                    $cell = preg_replace('/ {2,}\n/', ' {quebra} ', $cell);
                }
                // A GFM table row must occupy one source line.
                $cell = preg_replace('/\n\h*[#@%*]++\h*(?=[^\s#@%*.,;:])/', ' {quebra} ', "\n" . $cell);
                $cell = preg_replace('/^\h*\{quebra\}\h*/', '', $cell);
                $cell = $this->inline(preg_replace('/\h*\n\h*/', ' ', trim($cell)));
                $cell = strtr($cell, $tokens);
                if (preg_match('/^\s*:::alinhamento\{lado=(centro|direita)\}\s*(.*?)\s*:::\s*$/sD', $cell, $alignment)) {
                    $cell = '[' . $alignment[2] . ']{alinhamento=' . $alignment[1] . '}';
                }
                return str_replace(["\\\n", "\n", '|'], [' ', ' ', '\\|'], $cell);
            }, $row);
            return '| ' . implode(' | ', $cells) . ' |';
        }, $cells));
    }

    public static function withoutLegacyTextSize(string $source): string
    {
        return preg_replace('~\[codigo\].*?\[/codigo\](*SKIP)(*F)|/\*.*?\*/(*SKIP)(*F)|\{\{(?:TamanhoTexto:[^{}\r\n]*|/TamanhoTexto)\}\}~isu', '', $source);
    }

    public static function withoutMarkdownTextSize(string $source): string
    {
        if (stripos($source, 'tamanho') === false) return $source;
        return MarkdownSyntax::lines($source, static function (string $line): string {
            $line = preg_replace('~(\x60+).*?\1(*SKIP)(*F)|\{\{(?:TamanhoTexto:[^{}\r\n]*|/TamanhoTexto)\}\}~iu', '', $line);
            if (stripos($line, '{tamanho=') === false) return $line;
            do {
                $line = preg_replace('~(\x60+).*?\1(*SKIP)(*F)|(?<!\\\\)\[((?:[^\[\]\\\\]++|\\\\.|(?&brackets))*)\]\{tamanho=[1-7]\}(?(DEFINE)(?<brackets>\[(?:[^\[\]\\\\]++|\\\\.|(?&brackets))*\]))~iu', '$2', $line, -1, $removed);
            } while ($removed > 0);
            return $line;
        });
    }

    public static function withoutMarkdownColors(string $source): string
    {
        $blocks = [];
        $changed = false;
        $result = MarkdownSyntax::lines($source, static function (string $line) use (&$blocks, &$changed): string {
            if (preg_match('/^\h*:::([a-z][a-z-]*)(?:\{[^}]*\})?\h*$/iD', $line, $block)) {
                $blocks[] = $block[1];
                if ($block[1] !== 'cor') return $line;
                $changed = true;
                return '';
            }
            if (trim($line) === ':::') {
                if (array_pop($blocks) !== 'cor') return $line;
                $changed = true;
                return '';
            }
            $clean = preg_replace_callback('/(\x60+)(.*?)\1|\[([^\[\]\n]+)\]\{cor=[^{}\n]+\}|\{\{(?:Cor:[^{}\n]*|\/Cor)\}\}/iu',
                static fn (array $match): string => $match[0][0] === "\x60" ? $match[0] : ($match[3] ?? ''), $line);
            $changed = $changed || $clean !== $line;
            return $clean;
        });
        return $changed ? ltrim($result, "\n") : $source;
    }

    public static function withoutEditorialTemplates(string $source): string
    {
        return preg_replace('~\[codigo\].*?\[/codigo\](*SKIP)(*F)|/\*.*?\*/(*SKIP)(*F)|\{\{(?:Refer[eê]ncias|Mais Links):.*?\}\}~isu', '', $source);
    }

    private function references(string $value): string
    {
        $title = 'Referências';
        $level = 2;
        $items = [];
        $pending = null;
        foreach (preg_split('/\[\[[^\]]+\]\](*SKIP)(*F)|\|/u', $value, -1, PREG_SPLIT_NO_EMPTY) as $part) {
            $part = trim($part);
            [$key, $entry] = str_contains($part, '=') ? explode('=', $part, 2) : ['texto', $part];
            $entry = trim($entry);
            switch (Database::id(trim($key))) {
                case 'titulo':
                    if (preg_match('/^(={2,6})(.+?)\1$/u', $entry, $heading)) {
                        $level = strlen($heading[1]);
                        $entry = trim($heading[2]);
                    }
                    if ($entry !== '') $title = $this->inline($entry);
                    break;
                case 'texto':
                    if ($pending !== null) $items[] = $pending;
                    $pending = $entry === '' ? null : $this->inline($entry);
                    break;
                case 'link':
                    if ($entry === '') break;
                    if (preg_match('~^https?://~i', $entry)) {
                        $destination = str_replace([' ', '(', ')', '<', '>'], ['%20', '%28', '%29', '%3C', '%3E'], $entry);
                        $items[] = $pending === null ? '<' . $destination . '>' : '[' . $pending . '](' . $destination . ')';
                    } else {
                        $items[] = ($pending === null ? '' : $pending . ' — ') . $this->inline($entry);
                    }
                    $pending = null;
                    break;
                case '': break;
                default: throw new \RuntimeException('Referência com parâmetro desconhecido.');
            }
        }
        if ($pending !== null) $items[] = $pending;
        return str_repeat('#', $level) . ' ' . $title . "\n" . implode("\n", array_map(static fn (string $item): string => '- ' . $item, $items));
    }
}

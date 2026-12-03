<?php
declare(strict_types=1);
namespace MDAWiki;
final class WikiRenderer
{
    public function __construct(private Database $db, private array $config) { require_once __DIR__.'/wiki-presentation.php'; }
    public static function e(string $v): string { return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    public function mediaUrl(string $value): string {
        return Media::rewrite($value,$this->config);
    }
    public function urls(string $html): string {
        $html=$this->mediaUrl($html);
        $html=str_replace('{{{url_site}}}',rtrim($this->config['frontend_url'],'/').'/',$html);
        return preg_replace_callback('~(href=[\'"])(?:https?://mda\.wiki\.br)/([^\'"<>]*)~i',fn($m)=>$m[1].rtrim($this->config['frontend_url'],'/').'/'.$m[2],$html);
    }
    public function previewHtml(string $html): string
    {
        $article = new NormalizedArticleHtml($this->db, (int) $this->config['public_max_level'],
            $this->config['media_public_url'], rtrim($this->config['frontend_url'], '/'));
        return $article->decorate($html, imageLinksOnly: true)['html'];
    }

    public function image(string $name): array {
        if ($this->config['normalized_editor'] ?? false) {
            $file = (new NormalizedArticleHtml($this->db, (int) $this->config['public_max_level'],
                $this->config['media_public_url'], $this->config['frontend_url']))
                ->image('imagem@' . preg_replace('/!tmpl$/', '', $name));
            $key = $file['storage_key'] ?? Media::MISSING_IMAGE;
            $bytes = isset($file['storage_key'], $this->config['media_root'])
                ? (new MediaStorage($this->config))->read($key) : null;
            $size = $bytes === null ? false : @getimagesizefromstring($bytes);
            return ['IMAGEM' => json_encode(array_fill_keys(['url', 'url_mini', 'url_cp'], $key)
                + ['w' => $size[0] ?? 100, 'h' => $size[1] ?? 100], JSON_THROW_ON_ERROR), 'image_id' => $file['image_id'] ?? null];
        }
        $row=$this->db->one("SELECT CONTEUDO FROM PAGINAS WHERE IDENT = ? AND COALESCE(NIVEL,1) <= ?",['imagem@'.Database::id(preg_replace('/!tmpl$/','',$name)),(int)$this->config['public_max_level']]);
        $file=json_decode($row['CONTEUDO'] ?? '',true);
        if (!is_array($file) || empty($file['url'])) return [];
        foreach (['url','url_mini','url_cp'] as $key) if (!empty($file[$key])) { $file[$key]=$this->mediaUrl($file[$key]);$base=rtrim($this->config['media_public_url'],'/').'/';if (str_starts_with($file[$key],$base)) $file[$key]=substr($file[$key],strlen($base)); }
        return ['IMAGEM'=>json_encode($file,JSON_UNESCAPED_UNICODE)];
    }
    public function markdownForNewPages(): bool
    {
        return (bool) ($this->config['markdown_new_pages'] ?? true);
    }

    public function renderMarkdown(string $source, string $slug, array $templates = [], array $stack = []): array
    {
        return (new MarkdownRenderer($this->db, $this->config, $this))->render($source, $slug, $templates, $stack);
    }

    public function includes(string $source, array $stack=[], array &$biographies = [], array &$markdown = []): string {
        if (count($stack)>8) throw new HttpError(422,'include_depth','Limite de páginas incluídas excedido.');
        return preg_replace_callback('~{{Incluir:([^{}]+)}}~iu',function($m) use($stack, &$biographies, &$markdown) {
            [$name,$section]=array_pad(explode('#',trim($m[1]),2),2,''); $id=Database::id($name);
            if (in_array($id,$stack,true)) throw new HttpError(422,'include_cycle','Inclusão circular: '.$name);
            if ($this->config['normalized_editor'] ?? false) {
                $row = NormalizedPageRepository::lookup($this->db, $name);
                $p = $row && $row['is_searchable']
                    && $row['kind'] !== 'system' ? ['CONTEUDO_CODE' => $row['source']] : null;
            } else {
                $p=$this->db->one("SELECT CONTEUDO_CODE FROM PAGINAS WHERE IDENT = ? AND BUSCA = 'S' AND COALESCE(NIVEL,1) <= ? AND IDENT NOT LIKE 'page@%'",[$id,(int)$this->config['public_max_level']]);
            }
            if (!$p) return '<strong>Página incluída não encontrada: '.self::e($name).'</strong>';
            $text=$p['CONTEUDO_CODE'] ?? '';
            if (($row['source_format'] ?? 'wiki') === 'markdown') {
                $token = 'mdawikiinclude' . bin2hex(random_bytes(12));
                $templates = $section === '' || $section === '!' ? (new PageTemplates($this->db))->load((int) $row['id']) : [];
                $markdown[$token] = $this->renderMarkdown(MarkdownSyntax::section($text, $section, true, includeSubsections: false), $row['slug'], $templates, $stack);
                return $token;
            }
            if ($section==='!') $text=explode('==',$text,2)[0];
            elseif ($section!=='') { $parts=explode('=='.$section.'==',$text,2); $text=explode('==',$parts[1] ?? '',2)[0]; }
            if (isset($row['id']) && ($section === '' || $section === '!')) {
                $text = PageTemplates::renderSource((new PageTemplates($this->db))->load((int) $row['id']), $biographies, $row['slug']) . $text;
            }
            return $this->includes($text,[...$stack,$id], $biographies, $markdown);
        },$source);
    }
    public const CATEGORY_MARKUP = '~{{Categorias?:([^{}]*)}}~iu';

    public static function withoutCategoryMarkup(string $source): string
    {
        return preg_replace(self::CATEGORY_MARKUP, '', $source);
    }

    public static function legacyCategories(string $source): array
    {
        preg_match_all(self::CATEGORY_MARKUP, $source, $matches);
        $categories = [];
        foreach ($matches[1] ?? [] as $values) {
            foreach (explode(',', $values) as $value) {
                $value = trim($value);
                if ($value !== '') {
                    $id = Database::id($value);
                    $categories[$id] = ['id' => $id, 'slug' => str_replace(' ', '_', $value),
                        'title' => str_replace('_', ' ', $value)];
                }
            }
        }
        return $categories;
    }

    public function render(string $source, string $slug, bool $rawHtml=false, ?int $pageId = null, array $templates = [], array $includeStack = []): array
    {
        $biographies = [];
        $source = PageTemplates::renderSource($templates, $biographies, $slug) . $source;
        $rendered = $this->renderDocument($source, $slug, $rawHtml, $pageId, $biographies, $includeStack);
        $textSource = self::withoutStyles(str_replace(array_keys($biographies), '', $source));
        // Remove macros before rendering so their generated tables and included pages stay out of the index.
        do {
            $textSource = preg_replace('~{{{[^{}]*}}}|{{[^{}]*}}~u', '', $textSource, -1, $removed) ?? $textSource;
        } while ($removed > 0);
        if ($textSource !== $source) {
            $rendered['text'] = $this->renderDocument($textSource, $slug, $rawHtml, includeStack: $includeStack)['text'];
        }
        return $rendered;
    }

    private static function withoutStyles(string $html): string
    {
        return preg_replace('~<style\b[^>]*>.*?(?:</style\s*>|$)~is', '', $html) ?? $html;
    }

    private function renderDocument(string $source, string $slug, bool $rawHtml=false, ?int $pageId = null, array $biographies = [], array $includeStack = []): array {
        $source=str_replace(["\r\n","\r"],"\n",$source);
        $id = Database::id($slug);
        if (in_array($id, $includeStack, true)) throw new HttpError(422, 'include_cycle', 'Inclusão circular: ' . $slug);
        $markdown = [];
        $source=LegacyMarkdownConverter::withoutLegacyTextSize(
            $this->includes($source,[...$includeStack, $id], $biographies, $markdown)
        );
        $meta=['categories'=>[],'links'=>[],'external_links'=>[],'includes'=>[],'templates'=>[],'images'=>[],'image_refs'=>[],'videos'=>[],'headings'=>[],'redirect'=>null];
        $meta['categories'] = self::legacyCategories($source);
        preg_match_all('~{{([^{}]+)}}~u',$source,$templates); $meta['templates']=$templates[1];
        preg_match_all('~{{Video:([^|}]+)~iu',$source,$videos); $meta['videos']=$videos[1];
        if (preg_match('~{{{Redirecionar:([^{}]+)}}}~iu',$source,$redirect)) $meta['redirect']=str_replace(' ','_',trim($redirect[1]));
        $html=preg_replace('~{{Categorias?:[^{}]*}}|{{{Redirecionar:[^{}]+}}}~iu','',$source);
        $html=preg_replace('~/\*.*?\*/~s','',$html);
        // Existing TAGS rules remain data, never PHP/eval. Invalid rules fail saves.
        foreach (['PRE','POS'] as $position) {
            if ($position==='POS' && !$rawHtml) {
                $GLOBALS['mdawiki_image_resolver']=function($name) use (&$meta) {
                    $result=$this->image($name);$file=json_decode($result['IMAGEM'] ?? '',true) ?: [];
                    $title=preg_replace('/!tmpl$/','',$name);$url=$file['url'] ?? '';
                    if ($url!=='' && !preg_match('~^https?://~',$url)) $url=rtrim($this->config['media_public_url'],'/').'/'.ltrim($url,'/');
                    $meta['image_refs'][]=['name'=>$title,'id'=>Database::id($title),'url'=>$url,'template'=>str_ends_with($name,'!tmpl')?'S':'N','image_id'=>$result['image_id'] ?? null];
                    return $result;
                };
                // Insert generated HTML after PRE rules have processed the wiki source.
                $biographyLink = function (string $escapedTarget, string $escapedLabel) use (&$meta): string {
                    $name = html_entity_decode($escapedTarget, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    try {
                        [$slug, $identifier] = PageSlugs::fromTitle($name, '');
                    } catch (\RuntimeException) {
                        return '';
                    }
                    $page = NormalizedPageRepository::lookup($this->db, $slug);
                    $target = $page['slug'] ?? $slug;
                    $meta['links'][] = ['id' => $identifier, 'slug' => $target, 'title' => $name, 'hash' => ''];
                    $class = $page ? '' : ' class="link_nok text-danger"';
                    return '<a' . $class . ' href="' . self::e($this->config['frontend_url'] . '/' . rawurlencode($target) . '/')
                        . '">' . $escapedLabel . '</a>';
                };
                foreach ($biographies as &$biography) {
                    $biography = preg_replace_callback('~<dd class="biography-person-link">([^<]+)</dd>~u',
                        static function (array $match) use ($biographyLink): string {
                            $link = $biographyLink($match[1], $match[1]);
                            return $link === '' ? $match[0] : '<dd class="col-7">' . $link . '</dd>';
                        }, $biography);
                    $biography = preg_replace_callback('~<dd class="col-7 biography-position-title">([^<]*)</dd>~u',
                        static function (array $match) use ($biographyLink): string {
                            // The title has already been HTML-escaped, including wiki delimiters.
                            $title = preg_replace_callback('~&#91;&#91;((?:(?!&#91;|&#93;|&#124;).)+)(?:&#124;((?:(?!&#91;|&#93;).)+))?&#93;&#93;~u',
                                static function (array $link) use ($biographyLink): string {
                                    $target = trim($link[1]);
                                    return $biographyLink($target, $link[2] ?? $target) ?: $link[0];
                                }, $match[1]);
                            return '<dd class="col-7">' . $title . '</dd>';
                        }, $biography);
                }
                unset($biography);
                $html = strtr($html, $biographies);
                foreach ($biographies as $biography) {
                    if (preg_match('~{{(Imagem:[^{}]+)}}~u', $biography, $photo)) {
                        $meta['templates'][] = $photo[1];
                    }
                }
                $html=\MDAWiki\Wiki\page_tabelas($html);
                $html=\MDAWiki\Wiki\page_templates($html,'');
                $html=\MDAWiki\Wiki\page_lista_marcadores($html);
                $html=preg_replace_callback('~(={2,6})([^=\n]+)\1~u',function($m) use(&$meta) { $level=min(6,strlen($m[1])); $title=trim($m[2]);$id=Database::id(strip_tags($title));$meta['headings'][]=['title'=>strip_tags($title),'id'=>$id,'level'=>$level];return '<h'.$level.' id="'.self::e($id).'">'.$title.'</h'.$level.'>'; },$html);
                $html=preg_replace("/'''(.*?)'''/s",'<strong>$1</strong>',$html);
                $html=preg_replace("/''(.*?)''/s",'<em>$1</em>',$html);
                $html=preg_replace_callback('~\[codigo\](.*?)\[/codigo\]~si',fn($m)=>'<pre><code>'.self::e($m[1]).'</code></pre>',$html);
                $html=preg_replace_callback('~\[\[([^\]]+)\]\]~u',function($m) use(&$meta,$slug) {
                    [$target,$title]=array_pad(explode('|',$m[1],2),2,'');$target=trim($target);$title=$title!==''?$title:$target;
                    if (preg_match('~^https?://~i',$target)) { $meta['external_links'][]=['url'=>$target,'title'=>strip_tags($title)]; return '<a href="'.self::e($target).'" target="_blank" rel="noopener noreferrer">'.$title.'</a>'; }
                    [$name,$hash]=array_pad(explode('#',$target,2),2,'');$name=str_replace(' ','_',$name);$name=$name===''?$slug:$name;
                    if (($this->config['normalized_editor'] ?? false) && preg_match('~^(?:imagem@|/?i/)(.+)$~iu', $name, $image)) {
                        $record = (new NormalizedImages($this->db, $this->config))->lookup($image[1]);
                        return '<a href="'.self::e($this->config['frontend_url'].'/i/'.rawurlencode($record['slug'] ?? $image[1])).'">'.$title.'</a>';
                    }
                    $meta['links'][]=['id'=>Database::id($name),'slug'=>$name,'title'=>strip_tags($title),'hash'=>$hash];
                    return '<a href="'.self::e($this->config['frontend_url'].'/'.rawurlencode($name).'/'.($hash!==''?'#'.rawurlencode(Database::id($hash)):'' )).'">'.$title.'</a>';
                },$html);
                $html=str_replace(['{{Imagens}}','{{/Imagens}}'],['<div class="wiki-gallery">','</div>'],$html);
            }
            $sql = ($this->config['normalized_editor'] ?? false)
                ? 'SELECT rule_key AS ID, source_pattern AS PARAM_CODE, html_pattern AS PARAM_HTML
                    FROM wiki_markup_rules WHERE scope = ? AND handler = ? ORDER BY position, rule_key'
                : 'SELECT ID,PARAM_CODE,PARAM_HTML FROM TAGS WHERE POSICAO = ? AND FUNCAO = ? ORDER BY ORDEM';
            foreach ($this->db->rows($sql, [$position, 'preg_replace']) as $rule) {
                $invalidRule='Regra inválida na tabela TAGS (ID: '.($rule['ID'] ?? '?').'; posição: '.$position.').';
                $pattern=$rule['PARAM_CODE'];
                if (!is_string($pattern) || trim($pattern)==='') throw new HttpError(422,'invalid_wiki_rule',$invalidRule.' Expressão regular ausente.');
                // Legacy nvl(PARAM_HTML) treats SQL NULL as an empty replacement.
                $next=@preg_replace($pattern,$rule['PARAM_HTML'] ?? '',$html);
                if ($next===null) throw new HttpError(422,'invalid_wiki_rule',$invalidRule); $html=$next;
            }
        }
        $html=$this->urls($html);
        if ($pageId !== null && ($this->config['normalized_editor'] ?? false)) {
            $html = $this->refreshLinkedMedia($html, $pageId, $meta);
        }

        preg_match_all('~<img[^>]+src=[\'"]([^\'"<>]+)[\'"]~i',$html,$images); $meta['images']=$images[1];
        // Dynamic list macros are links to the new live catalog, never old PHP.
        $html=(new PublicLists($this->db,$this->config))->render($html);
        $text = html_entity_decode(strip_tags(self::withoutStyles($html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        foreach ($markdown as $token => $included) {
            $html = str_replace($token, $included['html'], $html);
            $text = str_replace($token, '', $text);
            foreach (['links', 'external_links', 'templates', 'images', 'image_refs', 'videos', 'headings'] as $key) {
                array_push($meta[$key], ...($included[$key] ?? []));
            }
        }
        return $meta + ['html' => $html, 'text' => trim(str_replace("\u{00a0}", ' ', $text))];
    }
    private function refreshLinkedMedia(string $html, int $pageId, array &$meta): string
    {
        $base = rtrim($this->config['media_public_url'], '/') . '/';
        $generated = array_fill_keys(array_column($meta['image_refs'] ?? [], 'url'), true);
        return preg_replace_callback('~(<img\b[^>]*?\s+src\s*=\s*)(["\x27])(.*?)\2~is',
            function (array $image) use ($pageId, $base, $generated, &$meta): string {
                $url = html_entity_decode($image[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                [$urlWithoutQuery] = explode('?', $url, 2);
                if (!str_starts_with($urlWithoutQuery, $base) || isset($generated[$urlWithoutQuery])) {
                    return $image[0];
                }
                $key = substr($urlWithoutQuery, strlen($base));
                if (!preg_match('~^articles/[a-f0-9]{64}\.[a-z0-9]+$~D', $key)) return $image[0];
                $matches = $this->db->rows('SELECT DISTINCT i.id, current_file.storage_key
                    FROM page_images m JOIN images i ON i.id = m.image_id LEFT JOIN files current_file ON current_file.id = i.file_id
                    JOIN files referenced ON referenced.storage_key = ?
                    WHERE m.page_id = ? AND i.access_level_id <= ? AND (i.file_id = referenced.id OR EXISTS
                        (SELECT 1 FROM image_revisions r WHERE r.image_id = i.id AND r.file_id = referenced.id
                            AND r.access_level_id <= ?)) LIMIT 2',
                    [$key, $pageId, $this->config['public_max_level'], $this->config['public_max_level']]);
                if (count($matches) !== 1) return $image[0];
                $url = $base . ($matches[0]['storage_key'] ?? Media::MISSING_IMAGE);
                $meta['image_refs'][] = ['image_id' => $matches[0]['id'], 'url' => $url, 'template' => 'N'];
                return $matches[0]['storage_key'] === $key ? $image[0] : $image[1] . '"' . self::e($url) . '"';
            }, $html) ?? $html;
    }

}


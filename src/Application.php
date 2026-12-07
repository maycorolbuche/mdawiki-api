<?php
declare(strict_types=1);

namespace MDAWiki;

use Closure;
use Throwable;

final class Application
{
    /** @param Closure(): PageRepository $repository */
    public function __construct(private readonly Closure $repository, private readonly array $config, private readonly ?Closure $features = null)
    {
    }

    private function allowsOrigin(string $origin): bool
    {
        if (in_array($origin, $this->config['origins'], true)) {
            return true;
        }
        if (($this->config['app_env'] ?? 'production') !== 'local'
            || !preg_match('~\Ahttps?://(?<host>localhost|\[::1\]|[0-9.]+)(?::[0-9]{1,5})?\z~i', $origin, $parts)) {
            return false;
        }
        $host = strtolower($parts['host']);
        if ($host === 'localhost' || $host === '[::1]') {
            return true;
        }

        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && preg_match('~\A(?:127\.|10\.|192\.168\.|172\.(?:1[6-9]|2[0-9]|3[01])\.)~', $host) === 1;
    }

    public function handle(string $method, string $path, array $query, string $origin = '', array $body = [], string $csrf = '', string $ip = ''): Response
    {
        $headers = $origin !== '' ? ['Vary' => 'Origin'] : [];
        if ($origin !== '') {
            if (!$this->allowsOrigin($origin)) {
                return new Response(403, ['error' => ['code' => 'origin_not_allowed', 'message' => 'Origem não autorizada.']], $headers);
            }
            $headers['Access-Control-Allow-Origin'] = $origin;
            $headers['Access-Control-Allow-Credentials'] = 'true';
        }
        if ($method === 'OPTIONS') {
            return new Response(204, [], $headers + ['Access-Control-Allow-Methods' => 'GET, POST, PUT, OPTIONS', 'Access-Control-Allow-Headers' => 'Accept, Content-Type, X-CSRF-Token']);
        }
        $normalized = $this->config['normalized_read_only'] ?? false;
        $previewAccountRoute = ($method === 'GET' && in_array($path, ['/v1/auth/session', '/v1/profile'], true))
            || ($method === 'PUT' && $path === '/v1/profile')
            || ($method === 'POST' && in_array($path, ['/v1/auth/login', '/v1/auth/logout', '/v1/auth/register', '/v1/auth/activate', '/v1/auth/resend'], true))
            || ($method === 'GET' && preg_match('~^/v1/view/[^/]+$~D', $path))
            || ($method === 'GET' && $path === '/v1/catalog' && ($query['type'] ?? null) === 'atualizar'
                && ($this->config['normalized_editor'] ?? false));
        $normalizedPageRoute = ($this->config['normalized_editor'] ?? false) && (
            ($method === 'GET' && preg_match('~^/v1/pages/[^/]+/(editor|history)$~D', $path))
            || ($method === 'POST' && preg_match('~^/v1/pages/[^/]+/(preview|restore|rebuild)$~D', $path))
            || ($method === 'PUT' && preg_match('~^/v1/pages/[^/]+$~D', $path)));
        $aiRoute = $method === 'POST' && $path === '/v1/ai/page-suggestion';
        $previewAccountRoute = $previewAccountRoute || $normalizedPageRoute || $aiRoute
            || ($normalized && $method === 'GET' && preg_match('~^/v1/public-users/[a-f0-9]{32}$~D', $path))
            || ($normalized && $method === 'POST' && in_array($path, ['/v1/profile/photo', '/v1/visits'], true))
            || ($normalized && in_array($method, ['GET', 'PUT'], true) && preg_match('~^/v1/images/[^/]+$~D', $path));
        $adminRoute = ($this->config['normalized_editor'] ?? false) && in_array($path, ['/v1/admin/files', '/v1/admin/users', '/v1/admin/pages', '/v1/admin/images', '/v1/admin/non-existent-images', '/v1/admin/non-existent-pages', '/v1/admin/disambiguations'], true);
        $previewAccountRoute = $previewAccountRoute || $adminRoute
            || ($normalized && $method === 'GET' && preg_match('~^/v1/disambiguations/[^/]+$~D', $path));
        if ($normalized && !$previewAccountRoute
            && ($method !== 'GET' || !preg_match('~^/(?:health|v1/(?:home|search|statistics|catalog)|v1/pages(?:/[^/]+)?|media/.*)?$~D', $path))) {
            return new Response(501, ['error' => ['code' => 'read_only_preview', 'message' => 'A base migrada está em prévia de leitura pública.']], $headers);
        }
        if ($this->features !== null && ($aiRoute || $adminRoute || ($normalized ? $previewAccountRoute : (preg_match('~^/v1/(auth/|profile(?:/|$)|media$|search$|catalog$|statistics$|home$|visits$|view/|users(?:/|$))~', $path) || preg_match('~^/v1/pages/[^/]+/(editor|history|preview|restore|rebuild)$~D', $path) || ($method === 'PUT' && str_starts_with($path, '/v1/pages/')))))) {
            if ($method !== 'GET' && $origin === '') return new Response(403, ['error'=>['code'=>'origin_required','message'=>'Origem da solicitação ausente.']], $headers);
            try {
                $dispatch = fn () => (($this->features)())->handle($method, $path, $query, $body, $csrf, $ip);
                $mediaWrite = $method !== 'GET' && preg_match('~^/v1/(admin/(?:files|users|pages|non-existent-images|disambiguations)$|media$|profile/photo$|pages/|images/)~', $path);
                $response = $mediaWrite ? MediaStorage::withWriteLock($this->config['storage_dir'], $dispatch) : $dispatch();
                return new Response($response->status,$response->body,$headers+$response->headers,$response->rawBody);
            } catch (HttpError $error) {
                return new Response($error->status, ['error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]], $headers);
            } catch (Throwable $error) {
                $id=bin2hex(random_bytes(8));error_log('['.$id.'] '.$error);
                return new Response(503,['error'=>['code'=>'service_unavailable','message'=>'Falha ao processar a solicitação.','request_id'=>$id,'details'=>ErrorDetails::describe($error,'feature_request',(bool)($this->config['debug'] ?? false),$this->config)]],$headers);
            }
        }
        if ($method !== 'GET') {
            return new Response(405, ['error' => ['code' => 'method_not_allowed', 'message' => 'Método não permitido.']], $headers + ['Allow' => 'GET, OPTIONS']);
        }
        if ($path === '/health') {
            return new Response(200, ['status' => 'ok', 'service' => 'mdawiki-api', 'version' => '1', 'database' => 'not_checked'], $headers);
        }
        if ($path === '/') {
            return new Response(200, ['service' => 'mdawiki-api', 'version' => '1', 'database' => 'not_checked', 'routes' => $this->routes()], $headers);
        }
        $stage = 'routing';
        $debug = (bool) ($this->config['debug'] ?? false);
        try {
            if (($this->config['normalized_read_only'] ?? false) && in_array($path, ['/v1/home', '/v1/search', '/v1/statistics', '/v1/catalog'], true)) {
                $repository = ($this->repository)();
                try {
                    $data = match ($path) {
                        '/v1/home' => $repository->home(),
                        '/v1/catalog' => $repository->catalog($query),
                        '/v1/search' => $repository->search($query),
                        '/v1/statistics' => $repository->statistics(),
                    };
                    return new Response(200, ['data' => $data], $headers);
                } catch (HttpError $error) {
                    return new Response($error->status, ['error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]], $headers);
                }
            }
            if ($path === '/v1/pages') {
                $limit = filter_var($query['limit'] ?? 100, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
                if ($limit === false || !is_string($query['after'] ?? '')) {
                    return new Response(400, ['error' => ['code' => 'invalid_pagination', 'message' => 'Paginação inválida.']], $headers);
                }
                $after = $query['after'] ?? '';
                if (mb_strlen($after) > 250) {
                    return new Response(400, ['error' => ['code' => 'invalid_pagination', 'message' => 'Cursor inválido.']], $headers);
                }
                $stage = 'database_connection';
                $repository = ($this->repository)();
                $stage = 'page_export_query';
                $rows = $repository->list($limit + 1, $after);
                $hasMore = count($rows) > $limit;
                $rows = array_slice($rows, 0, $limit);
                return new Response(200, ['data' => array_map($this->present(...), $rows), 'next_cursor' => $hasMore ? end($rows)['id'] : null], $headers);
            }
            if (str_starts_with($path, '/v1/pages/')) {
                $slug = rawurldecode(substr($path, strlen('/v1/pages/')));
                if ($slug === '' || mb_strlen($slug) > 250 || strpbrk($slug, "/\\\0") !== false || preg_match('/[\x00-\x1f\x7f]/', $slug)) {
                    return new Response(400, ['error' => ['code' => 'invalid_slug', 'message' => 'Endereço inválido.']], $headers);
                }
                $stage = 'database_connection';
                $repository = ($this->repository)();
                $stage = 'page_lookup_query';
                $row = $repository->find($slug);
                if ($row !== null) {
                    return new Response(200, ['data' => $this->present($row)], $headers);
                }
                $details = ['layer' => 'article', 'stage' => $stage, 'database' => 'query_succeeded', 'lookup_field' => ($this->config['normalized_read_only'] ?? false) ? 'identifier' : 'NOME_URL', 'reason' => 'not_found_or_not_public'];
                if ($debug) {
                    $details['slug'] = $slug;
                    if ($repository instanceof DiagnosablePageRepository) {
                        $stage = 'page_diagnostic_query';
                        $details['lookup'] = $repository->diagnose($slug);
                    }
                }
                $error = ['code' => 'not_found', 'message' => 'Artigo não encontrado ou não disponível para consulta pública.', 'details' => $details];
                if ($repository instanceof NormalizedPageRepository) $error['page'] = $repository->missingPage($slug);
                return new Response(404, ['error' => $error], $headers);
            }
            return new Response(404, ['error' => ['code' => 'route_not_found', 'message' => 'Rota da API não encontrada. O banco de dados não foi consultado.', 'details' => ['layer' => 'routing', 'method' => $method, 'path' => $path, 'database' => 'not_checked', 'routes' => $this->routes()]]], $headers);
        } catch (HttpError $error) {
            return new Response($error->status, ['error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]], $headers);
        } catch (Throwable $error) {
            $id = bin2hex(random_bytes(8));
            error_log('[' . $id . '] ' . $error);
            $details = ErrorDetails::describe($error, $stage, $debug, $this->config);
            return new Response(503, ['error' => ['code' => 'service_unavailable', 'message' => $details['layer'] === 'database' ? 'Falha no acesso ao banco de dados.' : 'Falha ao processar a consulta.', 'request_id' => $id, 'details' => $details]], $headers);
        }
    }

    private function routes(): array
    {
        return ['GET /health', 'GET /v1/catalog', 'GET /v1/pages', 'GET /v1/pages/{NOME_URL}'];
    }

    public function present(array $row): array
    {
        $slug = $row['slug'];
        $rawHtml=isset($this->config['media_public_url'])?Media::rewrite($row['html'] ?? '',$this->config):($row['html'] ?? '');
        $html = str_replace(['{{{url_site}}}', '{{{url_diretorio}}}'], [$this->config['frontend_url'] . '/', ($this->config['media_public_url'] ?? $this->config['media_url']) . '/'], $rawHtml);
        if (isset($this->config['media_public_url'])) {
            $media=rtrim($this->config['media_public_url'],'/');
            $html=str_replace(['https://mda.wiki.br/site/@imgs_wiki/','http://mda.wiki.br/site/@imgs_wiki/','https://mda.wiki.br/site/@imgs_user/','https://mda.wiki.br/site/@imgs/',$media.'/@imgs_wiki/',$media.'/@imgs_user/',$media.'/@imgs/'],[$media.'/wiki/',$media.'/wiki/',$media.'/users/',$media.'/assets/',$media.'/wiki/',$media.'/users/',$media.'/assets/'],$html);
            if (str_starts_with(strtolower($row['id']),'imagem@')) {
                $file=json_decode($html,true);
                if (is_array($file) && !empty($file['url'])) { $url=$file['url'];if (!preg_match('~^https?://~',$url)) $url=$media.'/'.ltrim(str_replace('@imgs_wiki/','wiki/',$url),'/');$html='<figure><img src="'.htmlspecialchars($url,ENT_QUOTES,'UTF-8').'" alt="'.htmlspecialchars($row['title'] ?? '',ENT_QUOTES,'UTF-8').'"></figure>'; }
                elseif (is_array($file) || $html==='') $html='<p>Esta página está sem imagem.</p>';
            }
            $html=preg_replace_callback('~(href=[\'"])(?:https?://mda\.wiki\.br)/([^\'"<>]*)~i',fn($m)=>$m[1].$this->config['frontend_url'].'/'.$m[2],$html);
        }
        return [
            'id' => $row['id'], 'slug' => $slug, 'title' => html_entity_decode($row['title'] ?? $slug, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'html' => $html,
            'study_material_url' => (new StudyMaterial($this->config['storage_dir'] ?? dirname(__DIR__) . '/var'))->lookup($rawHtml),
            'description' => PageSummary::shorten(html_entity_decode(strip_tags($row['text'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 240),
            'image' => $row['image'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
            'canonical_url' => $this->config['frontend_url'] . '/' . rawurlencode($slug) . '/',
            'categories' => $row['categories'] ?? [],
            'disambiguations' => $row['disambiguations'] ?? [],
            'mentions' => $row['mentions'] ?? [],
            'related_pages' => $row['related_pages'] ?? [],
            'category_members' => $row['category_members'] ?? [],
            'missing_links' => $row['missing_links'] ?? [],
            'redirect_slug' => $row['redirect_slug'] ?? null,
            'redirect_title' => isset($row['redirect_title']) ? html_entity_decode($row['redirect_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null,
            'image_usage' => $row['image_usage'] ?? [],
            ...(($this->config['normalized_read_only'] ?? false) ? ['read_only' => !($this->config['normalized_editor'] ?? false) || ($row['kind'] ?? '') === 'image'] : []),
        ];
    }
}




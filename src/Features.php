<?php
declare(strict_types=1);
namespace MDAWiki;
use Closure;
final class Features
{
    private Accounts $accounts;
    private MarkdownRenderer $renderer;
    private RateLimiter $rate;
    private WikiMail $notifications;
    public function __construct(private Database $db, private Session $session, private array $config, Closure $mail) {
        $this->notifications=new WikiMail($config,$mail);$this->accounts=new Accounts($db,$session,$config,$mail,$this->notifications);$this->renderer=new MarkdownRenderer($db,$config);$this->rate=new RateLimiter($config['storage_dir'].'/rates');
    }
    private function normalizedPages(): NormalizedPages
    {
        return new NormalizedPages($this->db, $this->accounts, $this->renderer, $this->notifications);
    }

    public function handle(string $method,string $path,array $query,array $body,string $csrf,string $ip): Response {
        try {
            if (!in_array($method,['GET','POST','PUT'],true)) throw new HttpError(405,'method_not_allowed','Método não permitido.');
            if ($method!=='GET') {
                $this->session->csrf($csrf);
                $auth=str_starts_with($path,'/v1/auth/');
                $this->rate->check(($auth?'auth:':'write:').$ip,$auth?20:100);
                if ($auth) $this->rate->check('account:'.hash('sha256',strtolower(is_string($body['email'] ?? null)?$body['email']:$ip)),20);
            }
            if ($method === 'GET' && DeveloperExports::supports($path)) {
                return (new DeveloperExports($this->db, $this->config))->download(
                    $path, $this->accounts->current(), $query['format'] ?? null,
                );
            }
            if ($path === '/v1/admin/comments' || preg_match('~^/v1/pages/([^/]+)/comments$~D', $path, $match)) {
                $comments = new PageComments($this->db, $this->config, $this->notifications);
                if ($path === '/v1/admin/comments') {
                    $user = $this->accounts->current(true);
                    if (($user['role'] ?? null) !== 'admin') throw new HttpError(403, 'permission_denied', 'Acesso restrito a administradores.');
                    if ($method !== 'GET') throw new HttpError(405, 'method_not_allowed', 'Método não permitido.');
                    $data = $comments->adminList($query);
                } else {
                    $slug = $this->slug(rawurldecode($match[1]));
                    $data = match ($method) {
                        'GET' => $comments->list($slug, $query, $this->accounts->current()),
                        'POST' => $comments->write($slug, $body, $this->accounts->current(true)),
                        default => throw new HttpError(405, 'method_not_allowed', 'Método não permitido.'),
                    };
                }
                return new Response(200, ['data' => $data], ['Cache-Control' => 'private, no-store']);
            }
            if (in_array($path, ['/v1/admin/subscribers', '/v1/admin/statistics', '/v1/admin/files', '/v1/admin/users', '/v1/admin/pages', '/v1/admin/images', '/v1/admin/non-existent-images', '/v1/admin/non-existent-pages', '/v1/admin/disambiguations'], true)) {
                $user = $this->accounts->current(true);
                if (($user['role'] ?? null) !== 'admin') throw new HttpError(403, 'permission_denied', 'Acesso restrito a administradores.');
                if ($method === 'PUT') throw new HttpError(405, 'method_not_allowed', 'Método não permitido.');
                if ($path === '/v1/admin/subscribers') {
                    $subscribers = new AdminSubscribers($this->db);
                    $data = $method === 'POST' ? $subscribers->update($body) : $subscribers->list($query);
                } elseif ($path === '/v1/admin/statistics') {
                    if ($method !== 'GET') throw new HttpError(405, 'method_not_allowed', 'Método não permitido.');
                    $data = NormalizedPageRepository::forPublicRequests($this->db, $this->config)->statistics();
                } elseif ($path === '/v1/admin/disambiguations') {
                    $groups = new Disambiguations($this->db);
                    $data = $method !== 'POST' ? $groups->list()
                        : (($body['action'] ?? null) === 'delete' ? $groups->remove($body) : $groups->save($body));
                } elseif ($path === '/v1/admin/images') {
                    if ($method !== 'GET') throw new HttpError(405, 'method_not_allowed', 'Método não permitido.');
                    $images = new AdminImages($this->db, $this->config);
                    if (isset($query['original'])) return $images->original($query['original']);
                    $data = $images->list($query);
                } elseif ($path === '/v1/admin/non-existent-images') {
                    $files = new AdminFiles($this->db, $this->config, $this->normalizedPages());
                    $data = $method === 'POST' ? $files->removeMissingImage($body) : $files->missingImages($query);
                } elseif ($path === '/v1/admin/non-existent-pages') {
                    $data = $method === 'POST' ? $this->normalizedPages()->unlinkMissing($body['href'] ?? null, $user)
                        : NormalizedPageRepository::forPublicRequests($this->db, $this->config)->adminMissingPages($query);
                } elseif ($path === '/v1/admin/pages') {
                    $pages = new AdminPages($this->db);
                    $data = $method === 'POST' ? $pages->remove($body) : $pages->list($query);
                } elseif ($path === '/v1/admin/users') {
                    $users = new AdminUsers($this->db, $this->config);
                    $data = $method === 'POST' ? $users->change((int) $user['ID'], $body) : $users->list($query);
                } else {
                    $files = new AdminFiles($this->db, $this->config, $this->normalizedPages());
                    $data = $method === 'POST' ? $files->remove($body)
                        : (isset($query['media_key']) ? $files->preview($query) : $files->audit());
                }
                return new Response(200, ['data' => $data],
                    ['Cache-Control' => 'private, no-store']);
            }
            $data=match (true) {
                $method === 'GET'
                    && preg_match('~^/v1/disambiguations/([^/]+)$~D', $path, $m) === 1
                    => (new Disambiguations($this->db))->show(rawurldecode($m[1])),
                $method === 'GET'
                    && preg_match('~^/v1/public-users/([a-f0-9]{32})$~D', $path, $m) === 1 => $this->accounts->publicProfile($m[1], max(0, (int) (filter_var($query['edits_offset'] ?? 0, FILTER_VALIDATE_INT) ?: 0))),
                in_array($method, ['GET', 'PUT'], true) && preg_match('~^/v1/images/([^/]+)$~D', $path, $m) === 1
                    => $this->image($method, $this->slug(rawurldecode($m[1])), $body),
                $method==='GET' && $path==='/v1/auth/session' => $this->accounts->session(),
                $method==='POST' && $path==='/v1/auth/login' => $this->accounts->login($body),
                $method==='POST' && $path==='/v1/auth/logout' => $this->accounts->logout(),
                $method==='POST' && $path==='/v1/auth/register' => $this->accounts->register($body),
                $method==='POST' && $path==='/v1/auth/activate' => $this->accounts->activation($body),
                $method==='POST' && $path==='/v1/auth/resend' => $this->accounts->resend($body),
                $method==='POST' && $path==='/v1/auth/forgot' => $this->accounts->forgotPassword($body),
                $method==='POST' && $path==='/v1/auth/reset' => $this->accounts->resetPassword($body),
                $method==='GET' && $path==='/v1/plus' => (new PlusCheckout($this->db, $this->config))->dashboard((int) $this->accounts->current(true)['ID']),
                $method==='POST' && $path==='/v1/plus' => $this->startPlusCheckout($body['plan'] ?? null),
                $method==='GET' && $path==='/v1/profile' => $this->accounts->profile($this->accounts->current(true)),
                $method==='PUT' && $path==='/v1/profile' => $this->accounts->update($body),
                $method==='POST' && $path==='/v1/profile/email' => $this->accounts->changeEmail($body),
                $method==='POST' && $path==='/v1/profile/password' => $this->accounts->changePassword($body),
                $method==='POST' && $path==='/v1/profile/photo' => $this->photo($body),
                $method === 'GET' && $path === '/v1/image-suggestions'
                    => $this->imageSuggestions($query),
                $method==='GET' && $path==='/v1/catalog' && ($query['type'] ?? null) === 'atualizar' => $this->catalog($query),
                $method==='POST' && $path==='/v1/visits' => $this->visit($body),
                $method==='GET' && preg_match('~^/v1/view/([^/]+)$~D',$path,$m)===1 => $this->view(rawurldecode($m[1])),
                $method==='POST' && $path==='/v1/ai/page-suggestion' => $this->suggestPage($body),
                preg_match('~^/v1/pages/([^/]+)/(editor|history|preview|restore|rebuild)$~D',$path,$m)===1 => $this->pageAction($method,rawurldecode($m[1]),$m[2],$query,$body),
                $method==='PUT' && preg_match('~^/v1/pages/([^/]+)$~D',$path,$m)===1 => $this->normalizedPages()->save($this->slug(rawurldecode($m[1])), $body),
                default => throw new HttpError(404,'route_not_found','Rota não encontrada.'),
            };
            $headers = (str_starts_with($path, '/v1/auth/') || in_array($path, ['/v1/profile/email', '/v1/plus'], true)) ? ['Cache-Control' => 'private, no-store'] : [];
            return new Response(200, ['data' => $data], $headers);
        } catch (HttpError $e) { return new Response($e->status,['error'=>['code'=>$e->errorCode,'message'=>$e->getMessage()] + $e->context]); }
    }
    private function startPlusCheckout(mixed $plan): array
    {
        $user = $this->accounts->current(true);
        return (new PlusCheckout($this->db, $this->config))->start((int) $user['ID'], (string) $user['EMAIL'], $plan);
    }

    private function slug(string $slug): string {
        if ($slug==='' || mb_strlen($slug)>250 || preg_match('~[/\\\\\x00-\x1f\x7f?#]~',$slug)) throw new HttpError(422,'invalid_slug','Endereço inválido.'); return $slug;
    }
    private function view(string $slug): array {
        $slug = $this->slug($slug);
        $this->accounts->current(true);
        $repo = NormalizedPageRepository::forPublicRequests($this->db, $this->config);
        $row = $repo->find($slug);
        if ($row === null) throw new HttpError(404, 'not_found', 'Página não encontrada.', ['page' => $repo->missingPage($slug)]);
        return (new Application(static fn () => $repo, $this->config))->present($row) + ['is_public' => true];
    }

    private function pageAction(string $method,string $slug,string $action,array $query,array $body): array {
        $slug=$this->slug($slug);
        if ($method === 'GET' && $action === 'editor') {
            if (array_key_exists('title', $query)) {
                return $this->normalizedPages()->editorDestination($slug, $query['title']);
            }
            $editor = $this->normalizedPages()->editor($slug);
            $ai = new PageAi($this->config['ai'] ?? []);
            $editor['ai_available'] = $ai->configured() && empty($editor['media'])
                && empty($editor['redirect_slug']) && ($editor['format'] ?? null) === 'markdown'
                && $ai->allows($this->accounts->current(true));
            return $editor;
        }
        $pages = $this->normalizedPages();
        return match ([$method, $action]) {
            ['GET', 'history'] => $pages->history($slug, $this->integer($query['before'] ?? PHP_INT_MAX, 1, PHP_INT_MAX),
                isset($query['revision']) ? $this->integer($query['revision'], 1, PHP_INT_MAX) : null),
            ['POST', 'preview'] => $pages->preview($slug, $body),
            ['POST', 'restore'] => $pages->save($slug, $body, $this->integer($body['revision'] ?? 0, 1, PHP_INT_MAX)),
            ['POST', 'rebuild'] => $pages->save($slug, [], rebuild: true),
            default => throw new HttpError(405, 'method_not_allowed', 'Método não permitido.'),
        };
    }

    private function suggestPage(array $body): array
    {
        $user = $this->accounts->current(true);
        $ai = new PageAi($this->config['ai'] ?? []);
        if (!$ai->allows($user)) {
            throw new HttpError(403, 'permission_denied', 'Acesso à IA restrito à conta autorizada.');
        }
        if (!$ai->configured()) {
            throw new HttpError(503, 'ai_unavailable', 'As sugestões de IA estão desativadas ou indisponíveis.');
        }
        $slug = $this->slug(is_string($body['slug'] ?? null) ? $body['slug'] : '');
        $editor = $this->pageAction('GET', $slug, 'editor', [], []);
        if (!$editor['ai_available']) {
            throw new HttpError(422, 'ai_page_unsupported', 'As sugestões estão disponíveis para artigos em Markdown.');
        }
        $this->rate->check('page-ai:' . $user['ID'], 10, 60);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        return $ai->suggest($editor, $body);
    }

    private function integer(mixed $value,int $min,int $max): int { $n=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]]);if ($n===false) throw new HttpError(422,'invalid_pagination','Paginação inválida.');return $n; }
    private function bounds(array $q): array {return [$this->integer($q['limit'] ?? 50,1,100),$this->integer($q['offset'] ?? 0,0,1000000)];}
    private function imageSuggestions(array $query): array
    {
        $this->accounts->current(true);
        $term = $query['q'] ?? '';
        if (!is_string($term) || mb_strlen($term) > 100) throw new HttpError(422, 'invalid_search', 'Busca inválida.');
        if (mb_strlen(trim($term)) < 2) return ['items' => []];
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($term)) . '%';
        return ['items' => $this->db->rows("SELECT slug, COALESCE(title, slug) AS title FROM images
            WHERE access_level_id <= ? AND (title LIKE ? ESCAPE '!' OR slug LIKE ? ESCAPE '!')
            ORDER BY title, id LIMIT 8", [(int) $this->config['public_max_level'], $like, $like])];
    }

    private function catalog(array $query): array
    {
        [$limit, $offset] = $this->bounds($query);
        $type = 'atualizar';
        $user = $this->accounts->current(true);
        if ($user['role'] !== 'admin') {
            throw new HttpError(403, 'permission_denied', 'Acesso restrito a administradores.');
        }
        $rows = $this->db->rows("SELECT p.id, p.slug, COALESCE(p.title, p.slug) AS title
            FROM page_rebuild_queue q JOIN pages p ON p.id = q.page_id
            WHERE p.kind <> 'image' AND p.kind <> 'system'
            ORDER BY title, p.id LIMIT ? OFFSET ?", [$limit + 1, $offset]);
        return ['type' => $type, 'items' => array_slice($rows, 0, $limit),
            'next_offset' => count($rows) > $limit ? $offset + $limit : null];
    }

    private function visit(array $body): array
    {
        $slug = $this->slug(is_string($body['slug'] ?? null) ? $body['slug'] : '');
        $repository = new NormalizedPageRepository($this->db, (int) $this->config['public_max_level'], $this->config['media_public_url']);
        return ['counted' => $repository->recordVisit($slug, $this->session)];
    }

    private function image(string $method, string $slug, array $body): array
    {
        $images = new NormalizedImages($this->db, $this->config, $method === 'GET' ? null : $this->normalizedPages(), $this->notifications);
        if ($method === 'GET') return $images->show($slug);
        $user = $this->accounts->current(true);
        if ((int) $user['NIVEL'] < 1) throw new HttpError(403, 'permission_denied', 'Você não pode enviar imagens.');
        $this->rate->check('media-user:' . $user['ID'], 20, 3600);
        if (($body['clear'] ?? false) === true) return $images->clear($slug, $body, $user);
        return array_key_exists('revision_id', $body)
            ? $images->restore($slug, $body, $user)
            : $images->save($slug, $body, $user);
    }

    private function photo(array $body): array
    {
        $user = $this->accounts->current(true);
        if (($body['clear'] ?? false) === true) {
            if ($user['FOTO'] !== null) {
                $this->db->run('UPDATE users SET avatar_filename = NULL, updated_at = NOW() WHERE id = ?', [(int) $user['ID']]);
                $this->accounts->notifyProfile((int) $user['ID']);
            }
            return ['url' => null];
        }
        $file = (new Media($this->config))->upload($body, 'users', true);
        $this->db->run('UPDATE users SET avatar_filename = ?, updated_at = NOW() WHERE id = ?', [$file['filename'], (int) $user['ID']]);
        $this->accounts->notifyProfile((int) $user['ID']);
        return $file;
    }
}

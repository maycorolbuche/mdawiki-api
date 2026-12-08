<?php
declare(strict_types=1);

use MDAWiki\Application;
use MDAWiki\PageRepository;

require dirname(__DIR__) . '/config/bootstrap.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$repo = new class implements PageRepository {
    public function list(int $limit, string $after): array
    {
        return array_slice(array_values(array_filter([
            ['id' => 'a', 'slug' => 'Especialidade_de_Cães', 'title' => 'Cães', 'html' => '<a href="{{{url_site}}}Artigo">Artigo</a>', 'text' => 'Texto da página'],
            ['id' => 'b', 'slug' => 'Outro', 'title' => 'Outro', 'html' => '<p>Outro</p>'],
        ], static fn ($row) => $row['id'] > $after)), 0, $limit);
    }

    public function find(string $slug): ?array
    {
        foreach ($this->list(100, '') as $row) {
            if ($row['slug'] === $slug) {
                return $row;
            }
        }
        return null;
    }
};
$config = ['origins' => ['https://mda.wiki.br'], 'frontend_url' => 'https://mda.wiki.br', 'media_public_url' => 'https://api.mda.wiki.br/media'];
$app = new Application(static fn () => $repo, $config);
$lanOrigin = 'http://192.168.56.1:5173';
$local = new Application(static fn () => $repo, ['app_env' => 'local'] + $config);
foreach (['GET', 'OPTIONS'] as $method) {
    $response = $local->handle($method, '/v1/pages', [], $lanOrigin);
    check($response->status === ($method === 'OPTIONS' ? 204 : 200), 'Local LAN origin accepted');
    check($response->headers['Access-Control-Allow-Origin'] === $lanOrigin, 'Local origin echoed');
    check($response->headers['Access-Control-Allow-Credentials'] === 'true', 'Local credentials supported');
}
check($local->handle('GET', '/v1/pages', [], 'https://evil.test')->status === 403, 'Local public origin still requires allowlist');
check($app->handle('OPTIONS', '/v1/pages', [], $lanOrigin)->status === 403, 'Production LAN preflight requires allowlist');
check($app->handle('GET', '/health', [])->status === 200, 'Health must work without database');
$page = $app->handle('GET', '/v1/pages/Especialidade_de_C%C3%A3es', []);
check($page->status === 200 && $page->body['data']['title'] === 'Cães', 'Legacy accented slug');
check(str_contains($page->body['data']['html'], 'https://mda.wiki.br/Artigo'), 'URL placeholder');
check(!isset($page->body['data']['text']), 'Do not expose storage columns');
$first = $app->handle('GET', '/v1/pages', ['limit' => '1']);
check(count($first->body['data']) === 1 && $first->body['next_cursor'] === 'a', 'Pagination cursor');
$second = $app->handle('GET', '/v1/pages', ['limit' => '1', 'after' => 'a']);
check($second->body['next_cursor'] === null && $second->body['data'][0]['id'] === 'b', 'Last page');
check($app->handle('GET', '/v1/pages', ['limit' => '501'])->status === 400, 'Bound export size');
check($app->handle('GET', '/v1/pages', ['after' => ['sql']])->status === 400, 'Reject array cursor');
check($app->handle('GET', '/v1/pages/Missing', [])->status === 404, 'Missing article');
check($app->handle('GET', '/v1/pages/a%2Fb', [])->status === 400, 'Reject slash in slug');
check($app->handle('POST', '/v1/pages', [])->status === 405, 'Read-only foundation');
check($app->handle('OPTIONS', '/v1/pages', [], 'https://mda.wiki.br')->status === 204, 'Allowed preflight');
check($app->handle('GET', '/v1/pages', [], 'https://evil.test')->status === 403, 'Reject unlisted CORS origin');
check($app->handle('GET', '/v1/pages', [], 'https://mda.wiki.br')->headers['Access-Control-Allow-Origin'] === 'https://mda.wiki.br', 'Explicit origin');
$broken = new Application(static fn () => throw new RuntimeException('DB unavailable'), $config);
check($broken->handle('GET', '/v1/pages', [])->status === 503, 'Database failure must not become 404');

$untouched = new Application(static fn () => throw new RuntimeException('Must not connect for invalid routes'), $config);
$invalidRoute = $untouched->handle('GET', '/pages', []);
check($invalidRoute->status === 404 && $invalidRoute->body['error']['code'] === 'route_not_found', 'Route error differs from article absence');
check($invalidRoute->body['error']['details']['database'] === 'not_checked', 'Route error must explicitly report no database query');
check(in_array('GET /v1/pages/{slug}', $invalidRoute->body['error']['details']['routes'], true), 'Show correct article route');
check($untouched->handle('GET', '/', [])->status === 200, 'Root identifies API, not missing article');
check($untouched->handle('GET', '/health', [])->body['database'] === 'not_checked', 'Health must not claim DB availability');

foreach ([['28000', 1045, 'database_access_denied'], ['42000', 1049, 'database_not_found'], ['42S02', 1146, 'database_table_not_found'], ['42S22', 1054, 'database_column_not_found'], ['HY000', 2002, 'database_connection_failed']] as [$state, $driver, $reason]) {
    $error = new PDOException('Original database error password=secretValue');
    $error->errorInfo = [$state, $driver, $error->getMessage()];
    $faulty = new Application(static fn () => throw $error, $config + ['debug' => true, 'db' => ['password' => 'secretValue']]);
    $result = $faulty->handle('GET', '/v1/pages/Caes', []);
    $details = $result->body['error']['details'];
    check($result->status === 503 && $details['layer'] === 'database', 'Classify database exception');
    check($details['stage'] === 'database_connection' && $details['reason'] === $reason, 'Database failure stage/reason');
    check($details['sqlstate'] === $state && $details['driver_code'] === $driver, 'Preserve database error codes');
    check(str_contains($details['message'], 'Original database error') && !str_contains($details['message'], 'secretValue'), 'Original message without password');
    $withoutDebug = new Application(static fn () => throw $error, $config);
    check(!isset($withoutDebug->handle('GET', '/v1/pages', [])->body['error']['details']['message']), 'Raw errors require server-side APP_DEBUG');
}

echo "API contract checks passed.\n";
require __DIR__ . '/study-material.inc.php';


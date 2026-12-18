<?php

declare(strict_types=1);

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$server = 'mysql:host=127.0.0.1;port=3306;charset=utf8mb4';
$db = new PDO($server, 'root', 'test', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE DATABASE normalized_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->exec('USE normalized_test');
$schema = file_get_contents(__DIR__ . '/../migrations/001_database.sql');
$db->exec($schema);

$rulesTable = "SELECT TABLE_NAME FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wiki_markup_rules'";
check($db->query($rulesTable)->fetchColumn() === false,
    'Instalações novas não devem criar a tabela de regras wiki.');
$db->exec("CREATE TABLE wiki_markup_rules (rule_key VARCHAR(50) PRIMARY KEY) ENGINE=InnoDB");
$db->exec("INSERT INTO wiki_markup_rules (rule_key) VALUES ('TAMANHO')");
$dropWikiRules = file_get_contents(__DIR__ . '/../migrations/013_drop_wiki_markup_rules.sql');
$db->exec($dropWikiRules);
$db->exec($dropWikiRules);
check($db->query($rulesTable)->fetchColumn() === false,
    'A migration deve remover a tabela antiga e permitir reexecução.');

check($db->query("SHOW COLUMNS FROM pages LIKE 'source_format'")->fetchColumn() === false,
    'O schema novo deve funcionar sem a coluna de formato.');
$markdownBackupsTable = "SELECT TABLE_NAME FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'page_markdown_backups'";
check($db->query($markdownBackupsTable)->fetchColumn() === false,
    'Instalações novas não devem criar a tabela de backup da conversão.');
$db->exec(file_get_contents(__DIR__ . '/../migrations/008_page_source_format.sql'));

$a = 'data:image/gif;base64,R0lGODlhAQABAIAAAP///////yH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';
$gif = base64_decode(explode(',', $a, 2)[1], true);
$b = 'data:image/gif;base64,' . base64_encode($gif . "\0");
$root = sys_get_temp_dir() . '/mdawiki-normalized-' . bin2hex(random_bytes(8));
mkdir($root . '/articles', 0700, true);
mkdir($root . '/users', 0700);
$hash = hash('sha256', $gif);
$key = 'articles/' . $hash . '.gif';
$avatar = $hash . '.gif';
file_put_contents($root . '/' . $key, $gif);
file_put_contents($root . '/users/' . $avatar, $gif);
$publicId = str_repeat('a', 32);
$db->prepare("INSERT INTO users (id, email, name, password_hash, is_active, public_id, avatar_filename)
    VALUES (100, 'migrated@example.test', 'Editor', ?, 1, ?, ?)")->execute([md5('legacy-password'), $publicId, $avatar]);
$db->prepare("INSERT INTO files (id, sha256, storage_key, mime_type, size_bytes) VALUES (1, ?, ?, 'image/gif', ?)")
    ->execute([$hash, $key, strlen($gif)]);
check($db->query("SHOW COLUMNS FROM images LIKE 'legacy_identifier'")->fetchColumn() === false,
    'Instalações novas não devem criar a coluna antiga de imagens.');
$db->exec('ALTER TABLE images ADD COLUMN legacy_identifier VARCHAR(250)
    CHARACTER SET utf8mb4 COLLATE utf8mb4_bin UNIQUE');
$db->exec("INSERT INTO images (identifier, slug, title, meta, file_id, legacy_identifier, access_level_id, created_by, created_at)
    VALUES ('sample', 'Sample', 'Imagem', '{\"width\":1}', 1, 'imagem@nome_antigo', 1, 100, '2020-01-01')");
$db->exec("INSERT INTO image_revisions (image_id, file_id, created_by, created_at)
    VALUES (1, 1, 100, '2020-01-01'), (1, 1, 100, '2020-01-02'), (1, 1, 100, '2020-01-03'), (1, 1, 100, '2020-01-04')");
$imageSnapshot = 'SELECT id, identifier, slug, file_id, meta FROM images ORDER BY id';
$beforeDropImageIdentifier = $db->query($imageSnapshot)->fetchAll(PDO::FETCH_ASSOC);
$dropImageIdentifier = file_get_contents(__DIR__ . '/../migrations/015_drop_images_legacy_identifier.sql');
$db->exec($dropImageIdentifier);
$db->exec($dropImageIdentifier);
check($db->query("SHOW COLUMNS FROM images LIKE 'legacy_identifier'")->fetchColumn() === false
    && $db->query($imageSnapshot)->fetchAll(PDO::FETCH_ASSOC) === $beforeDropImageIdentifier,
    'A migration deve preservar a imagem, remover a coluna antiga e permitir reexecução.');
$db->exec("INSERT INTO pages (id, legacy_identifier, identifier, slug, title, source, rendered_html, is_searchable, kind)
    VALUES (1, 'article', 'especialidade-teste', 'EspéciAlidade-Teste', 'EspéciAlidade Teste', 'Editado', '<p>Editado</p>', 1, 'article')");
$db->exec("INSERT INTO page_revisions (page_id, revision_number, slug, source, source_format, rendered_html, created_by, created_at)
    VALUES (1, 1, 'EspéciAlidade-Teste', '{{Imagem:Sample}}', 'wiki', '<p>Histórico</p>', 100, '2026-12-01'),
           (1, 2, 'EspéciAlidade-Teste', '**Markdown**', 'markdown', '<p><strong>Markdown</strong></p>', 100, '2026-12-02')");
$revisionSnapshot = 'SELECT id, page_id, revision_number, source, rendered_html, created_by, created_at
    FROM page_revisions ORDER BY id';
$beforeDrop = $db->query($revisionSnapshot)->fetchAll(PDO::FETCH_ASSOC);
$dropRevisionFormat = file_get_contents(__DIR__ . '/../migrations/012_drop_page_revisions_source_format.sql');
$db->exec($dropRevisionFormat);
$db->exec($dropRevisionFormat);
check($db->query("SHOW COLUMNS FROM page_revisions LIKE 'source_format'")->fetchColumn() === false
    && $db->query($revisionSnapshot)->fetchAll(PDO::FETCH_ASSOC) === $beforeDrop,
    'A migration deve remover apenas o formato, preservando o histórico wiki e Markdown, e permitir reexecução.');
$db->prepare('INSERT INTO page_markdown_backups (page_id, wiki_source, markdown_hash) VALUES (1, ?, ?)')
    ->execute(['{{Imagem:Sample}}', hash('sha256', 'Editado')]);
$dropMarkdownBackups = file_get_contents(__DIR__ . '/../migrations/014_drop_page_markdown_backups.sql');
$db->exec($dropMarkdownBackups);
$db->exec($dropMarkdownBackups);
check($db->query($markdownBackupsTable)->fetchColumn() === false
    && $db->query('SELECT source FROM pages WHERE id = 1')->fetchColumn() === 'Editado'
    && $db->query($revisionSnapshot)->fetchAll(PDO::FETCH_ASSOC) === $beforeDrop,
    'A migration deve remover o backup da conversão, preservar a página e suas revisões e permitir reexecução.');
$db->exec('DELETE FROM page_revisions WHERE page_id = 1');
$importedPage = ['id' => 1];
$db->exec($schema);
check($db->query('SELECT role FROM users WHERE id = 100')->fetchColumn() === 'user',
    'O schema deve preservar a conta existente e usar o papel user por padrão.');
check($db->query('SELECT source FROM pages WHERE id = 1')->fetchColumn() === 'Editado',
    'Reaplicar o schema não deve apagar páginas.');
$db->exec(file_get_contents(__DIR__ . '/../migrations/002_drop_pages_legacy_identifier.sql'));
$db->exec('INSERT INTO page_media (page_id, image_id, position, is_template) VALUES (1, 1, 7, 1)');
$db->exec(file_get_contents(__DIR__ . '/../migrations/005_rename_page_media_to_page_images.sql'));
check((int) $db->query('SELECT position FROM page_images WHERE page_id = 1 AND image_id = 1 AND is_template = 1')->fetchColumn() === 7,
    'Renomear a tabela deve preservar os vínculos, suas posições e a marcação de template.');
check($db->query("SHOW TABLES WHERE Tables_in_normalized_test = 'page_markup_index'")->fetchColumn() === false,
    'Uma instalação nova não deve criar o índice legado.');
$db->exec("CREATE TABLE page_markup_index (
    page_id BIGINT UNSIGNED NOT NULL,
    template_key VARCHAR(250),
    FOREIGN KEY (page_id) REFERENCES pages (id)
) ENGINE=InnoDB");
$db->exec("INSERT INTO page_markup_index (page_id, template_key) VALUES (1, 'imagem:sample')");
$dropMarkupIndex = file_get_contents(__DIR__ . '/../migrations/010_drop_page_markup_index.sql');
$db->exec($dropMarkupIndex);
$db->exec($dropMarkupIndex);
check($db->query("SHOW TABLES WHERE Tables_in_normalized_test = 'page_markup_index'")->fetchColumn() === false,
    'A migration deve remover a tabela antiga e permitir reexecução.');
check($db->query('SELECT source FROM pages WHERE id = 1')->fetchColumn() === 'Editado'
    && (int) $db->query('SELECT COUNT(*) FROM page_images WHERE page_id = 1 AND image_id = 1')->fetchColumn() === 1,
    'Remover o índice legado deve preservar a página e o vínculo de imagem.');
$db->exec("UPDATE pages SET source_format = 'markdown' WHERE id = 1");
$dropSourceFormat = file_get_contents(__DIR__ . '/../migrations/011_drop_pages_source_format.sql');
$db->exec($dropSourceFormat);
$db->exec($dropSourceFormat);
check($db->query("SHOW COLUMNS FROM pages LIKE 'source_format'")->fetchColumn() === false
    && $db->query('SELECT source FROM pages WHERE id = 1')->fetchColumn() === 'Editado'
    && (int) $db->query('SELECT COUNT(*) FROM page_images WHERE page_id = 1 AND image_id = 1')->fetchColumn() === 1,
    'A migration deve preservar o conteúdo e os vínculos e permitir reexecução.');
$db->exec('DELETE FROM page_images WHERE page_id = 1 AND image_id = 1');
require dirname(__DIR__) . '/config/bootstrap.php';
$normalized = new MDAWiki\NormalizedPageRepository(new MDAWiki\Database($db), 1, 'https://api.example.test/media');
$db->beginTransaction();
$db->exec("INSERT INTO pages (id, identifier, slug, title, is_searchable, kind) VALUES
    (201, 'categoria-catalogo', 'Categoria-Catalogo', 'Categoria catálogo', 1, 'article'),
    (202, 'oculta-catalogo', 'Oculta-Catalogo', 'Oculta catálogo', 0, 'article'),
    (203, '@listas', '@Listas', 'Lista legada', 1, 'article')");
$db->exec('INSERT INTO page_categories (page_id, category_id, position) VALUES (1, 201, 1)');
$db->exec("INSERT INTO page_missing_links (page_id, href, position, link_text) VALUES (1, '/nao-criada', 1, 'Não criada')");
$db->exec("INSERT INTO page_videos (page_id, position, url) VALUES (1, 1, 'https://www.youtube.com/watch?v=example')");
$db->exec("INSERT INTO images (identifier, slug, title, meta, access_level_id) VALUES
    ('faltando', 'Faltando', 'Imagem ausente', '{}', 1), ('privada', 'Privada', 'Imagem privada', '{}', 5)");
foreach ([
    'paginas' => ['Categoria-Catalogo', 'EspéciAlidade-Teste'],
    'categorias' => ['Categoria-Catalogo'],
    'paginas_sem_categoria' => [],
    'imagens' => ['Sample', 'Faltando'],
    'imagens_inexistentes' => ['Faltando'],
    'links_inexistentes' => ['Não-criada'],
    'videos' => ['EspéciAlidade-Teste'],
] as $type => $expected) {
    $result = $normalized->catalog(['type' => $type]);
    $actual = array_column($result['items'], 'slug');
    sort($expected);
    sort($actual);
    check($actual === $expected, 'Resultados inesperados no catálogo ' . $type);
}
$db->exec('SAVEPOINT uncategorized_catalog');
$db->exec("UPDATE pages SET source = 'Texto de categoria' WHERE id = 201");
$db->exec("INSERT INTO pages (id, identifier, slug, title, is_searchable, kind, source) VALUES
    (204, 'artigo-sem-categoria', 'Artigo-Sem-Categoria', 'Artigo sem categoria', 1, 'article', 'Texto'),
    (205, 'atalho-sem-categoria', 'Atalho-Sem-Categoria', 'Atalho sem categoria', 1, 'article', 'Texto de redirecionamento'),
    (206, 'vazia-sem-categoria', 'Vazia-Sem-Categoria', 'Vazia sem categoria', 1, 'article', CONCAT(CHAR(9), CHAR(10), ' '))");
$db->exec('INSERT INTO page_redirects (page_id, target_page_id, position) VALUES (205, 204, 1)');
$publicUncategorized = $normalized->catalog(['type' => 'paginas_sem_categoria']);
$adminUncategorized = (new MDAWiki\AdminPages(new MDAWiki\Database($db)))->list(['uncategorized' => '1']);
check(array_column($publicUncategorized['items'], 'slug') === ['Artigo-Sem-Categoria']
    && array_column($adminUncategorized['items'], 'slug') === ['Artigo-Sem-Categoria'],
    'As listas devem excluir categorias, artigos categorizados, redirecionamentos e fontes vazias.');
$db->exec('ROLLBACK TO SAVEPOINT uncategorized_catalog');
$db->exec("INSERT INTO page_links (page_id, target_page_id, position) VALUES (1, 202, 1)");
$db->exec("INSERT INTO page_missing_links (page_id, href, position, link_text)
    VALUES (202, '/nao-criada', 1, 'Não criada'), (1, '/oculta-catalogo', 2, 'Oculta')");
$missingPage = $normalized->missingPage('Não-criada');
check($missingPage['title'] === 'Não criada' && array_column($missingPage['mentions'], 'slug') === ['EspéciAlidade-Teste'],
    'Página sem registro deve usar o título do slug e receber apenas menções públicas.');
$missingPage = $normalized->missingPage('Oculta-Catalogo');
check($missingPage['title'] === 'Oculta catálogo' && array_column($missingPage['mentions'], 'slug') === ['EspéciAlidade-Teste'],
    'Página indisponível deve usar o título cadastrado e reunir menções sem duplicar artigos.');
check($normalized->catalog(['type' => 'paginas', 'limit' => 1])['next_offset'] === 1, 'Paginar o catálogo público.');
$publicImages = array_column($normalized->catalog(['type' => 'imagens'])['items'], null, 'slug');
check($publicImages['Sample']['image'] === 'https://api.example.test/media/' . $key
    && $publicImages['Sample']['width'] === 1 && $publicImages['Sample']['extension'] === 'gif'
    && $publicImages['Faltando']['image'] === null, 'Catálogo público sem dados da galeria.');
$db->exec("INSERT INTO pages (identifier, slug, title, plain_text, is_searchable, kind) VALUES
    ('alfa-conteudo', 'Alfa-Conteudo', 'Alfa conteúdo', 'Inclui o termo Navegação.', 1, 'article'),
    ('guia-navegacao', 'Guia-Navegacao', 'Guia de Navegação', '', 1, 'article')");
$db->exec("INSERT INTO page_images (page_id, image_id, position)
    SELECT id, 1, 1 FROM pages WHERE identifier = 'guia-navegacao'");
$firstSearchPage = $normalized->search(['q' => 'navegacao', 'limit' => 1]);
$secondSearchPage = $normalized->search(['q' => 'navegacao', 'limit' => 1, 'offset' => $firstSearchPage['next_offset']]);
check(array_column($firstSearchPage['items'], 'slug') === ['Guia-Navegacao'] && $firstSearchPage['next_offset'] === 1
    && array_column($secondSearchPage['items'], 'slug') === ['Alfa-Conteudo'] && $secondSearchPage['next_offset'] === null,
    'A busca deve priorizar o título antes do conteúdo, inclusive na paginação.');
check($firstSearchPage['items'][0]['image'] === 'https://api.example.test/media/' . $key
    && $secondSearchPage['items'][0]['image'] === null,
    'Os resultados da busca devem incluir a capa pública quando disponível.');
$db->rollBack();
check($normalized->find('article') === null, 'Resolver páginas apenas pelo identificador atual.');
$preview = new MDAWiki\Application(static fn () => $normalized, [
    'origins' => [], 'frontend_url' => 'https://example.test',
    'media_public_url' => 'https://api.example.test/media',
]);
$export = $preview->handle('GET', '/v1/pages', ['limit' => 1]);
check($export->status === 200 && $export->body['data'][0]['read_only'] === false, 'Exportação da base migrada falhou.');
check($export->body['next_cursor'] === null, 'Imagem não deve entrar na exportação de páginas.');
$article = $preview->handle('GET', '/v1/pages/ESPECIALIDADE_Teste', []);
check($article->status === 200 && $article->body['data']['slug'] === 'EspéciAlidade-Teste', 'Slug canônico da base migrada incorreto.');
check($preview->handle('PUT', '/v1/pages/Especialidade-Teste', [])->status === 405, 'Prévia aceitou uma edição.');

$db->exec("UPDATE pages SET is_searchable = 0 WHERE id = 1");
check($preview->handle('GET', '/v1/pages/Especialidade-Teste', [])->status === 404, 'Prévia expôs artigo fora da busca.');

$search = $preview->handle('GET', '/v1/search', ['q' => 'Imagem']);
check($search->status === 200 && count($search->body['data']['items']) === 0, 'Busca da base importada falhou.');
$home = $preview->handle('GET', '/v1/home', []);
check($home->status === 200 && count($home->body['data']['recent']) === 0, 'Início da base importada não respeitou a visibilidade.');


$authConfig = [
    'origins' => ['http://localhost:5173'],
    'frontend_url' => 'https://example.test', 'media_public_url' => 'https://api.example.test/media',
    'storage_dir' => $root, 'media_root' => $root, 'app_key' => str_repeat('a', 32), 'public_max_level' => 1,
];
$authConfig['mail'] = ['admin_to' => 'admin@example.test'];
$subjects = [];
$activationMail = '';
$mailBody = '';
$session = new MDAWiki\Session(false);
$features = new MDAWiki\Features(new MDAWiki\Database($db), $session, $authConfig,
    static function (string $to, string $subject, string $body) use (&$subjects, &$mailBody, &$activationMail): void {
        $subjects[] = $subject;
        $mailBody = $body;
        if (str_contains($body, 'p/ativar-conta?code=')) $activationMail = $body;
    });
$auth = new MDAWiki\Application(static fn () => $normalized, $authConfig, static fn () => $features);
$origin = 'http://localhost:5173';
$statisticsRoute = '/v1/admin/statistics';
check($auth->handle('GET', $statisticsRoute, [], $origin)->status === 401,
    'Estatísticas exigem sessão autenticada.');
check($auth->handle('GET', '/v1/statistics', [], $origin)->status === 404
    && !array_key_exists('statistics', $auth->handle('GET', '/v1/home', [], $origin)->body['data']),
    'Os contadores não devem aparecer nos endpoints públicos.');
$db->exec(file_get_contents(__DIR__ . '/../migrations/017_plus.sql'));
$db->exec(file_get_contents(__DIR__ . '/../migrations/020_page_comments.sql'));
$publicUser = $auth->handle('GET', '/v1/public-users/' . $publicId, [], $origin);
check($publicUser->status === 200 && str_contains($publicUser->body['data']['photo'], '/media/users/')
    && array_keys($publicUser->body['data']) === ['name', 'display_name', 'birth_date', 'city', 'state_code', 'club',
        'association', 'club_type', 'biography', 'photo', 'edited_pages', 'next_edits_offset', 'plus_active']
    && $publicUser->body['data']['plus_active'] === false, 'Perfil público expôs campos privados ou perdeu o avatar.');
$db->exec("INSERT INTO plus_orders (id, user_id, plan_id, duration_months,
    amount_cents, currency, status, source, created_at, approved_at)
SELECT grants.id, 100, plans.id, plans.duration_months,
    0, plans.currency, 'approved', 'manual', grants.approved_at, grants.approved_at
FROM plus_plans plans
CROSS JOIN (
    SELECT 1 AS id, '2026-12-01 00:00:00' AS approved_at UNION ALL
    SELECT 2, '2026-12-02 00:00:00' UNION ALL
    SELECT 3, '2026-12-03 00:00:00' UNION ALL
    SELECT 4, '2026-12-04 00:00:00'
) grants
WHERE plans.code = IF(grants.id = 2, 'plus-12m', 'plus-3m');
INSERT INTO plus_periods VALUES
    (1, 100, '2026-12-01 00:00:00', '2027-03-01 00:00:00', NULL),
    (2, 100, '2027-03-01 00:00:00', '2028-03-01 00:00:00', NULL),
    (3, 100, '2028-03-01 00:00:00', '2028-06-01 00:00:00', '2026-12-05 00:00:00'),
    (4, 100, '2028-06-01 00:00:00', '2028-09-01 00:00:00', NULL);");
$plus = new MDAWiki\Plus(new MDAWiki\Database($db));
$plusActive = $plus->status(100, new DateTimeImmutable('2027-03-01T00:00:00Z'));
check($plusActive['active'] && $plusActive['expires_at'] === '2028-03-01T00:00:00+00:00',
    'Plus deve manter a cobertura na fronteira da renovação e excluir períodos revogados.');
$plusExpired = $plus->status(100, new DateTimeImmutable('2028-03-01T00:00:00Z'));
check(!$plusExpired['active'] && $plusExpired['refresh_after_seconds'] === 92 * 86400,
    'Plus deve expirar no final da cobertura e informar a próxima ativação.');
check(!$plus->status(101, new DateTimeImmutable('2027-03-01T00:00:00Z'))['active'],
    'Conta sem contratação recebeu Plus.');
$db->exec("INSERT INTO users (id, name, email, password_hash, public_id, role, is_active)
    VALUES (90, 'Admin Plus', 'admin-plus@example.test', '', REPEAT('c', 32), 'admin', 1),
           (91, 'Admin inativo', 'admin-inativo@example.test', '', REPEAT('d', 32), 'admin', 0)");
check($plus->status(90) === ['active' => true, 'expires_at' => null, 'refresh_after_seconds' => null],
    'Administrador ativo deve ter Plus sem prazo e sem contratação.');
check($plus->activeUsers([90, 91]) === [90 => true],
    'Somente administradores ativos devem receber o selo automático.');
$db->exec("UPDATE users SET role = 'user' WHERE id = 90");
check(!$plus->status(90)['active'] && !$plus->activeUsers([90]),
    'Ao perder o papel de administrador, a conta sem plano deve perder o Plus.');
$db->exec("DELETE FROM users WHERE id IN (90, 91)");
$initial = $auth->handle('GET', '/v1/auth/session', [], $origin);
$db->exec("UPDATE pages SET is_searchable = 1 WHERE id = 1");
$commentRoute = '/v1/pages/Especialidade_Teste/comments';
$exportRoute = '/v1/developer-materials/especialidades';
check($auth->handle('GET', $exportRoute, ['format' => 'json'], $origin)->status === 401,
    'Visitante não deve baixar exportações Plus.');
check($auth->handle('GET', $commentRoute, [], $origin)->body['data'] === ['items' => [], 'next' => null], 'Comentários devem ter leitura pública.');
check($auth->handle('POST', $commentRoute, [], $origin, ['body' => 'Visitante'], $initial->body['data']['csrf_token'])->status === 401,
    'Visitante publicou comentário.');
check($auth->handle('GET', '/v1/admin/comments', [], $origin)->status === 401, 'Histórico administrativo exige login.');
$credentials = ['email' => 'migrated@example.test', 'password' => 'legacy-password'];
check($auth->handle('POST', '/v1/auth/login', [], $origin, $credentials, 'wrong')->status === 403, 'Login ignorou CSRF.');
$login = $auth->handle('POST', '/v1/auth/login', [], $origin, $credentials, $initial->body['data']['csrf_token']);
check($login->status === 200 && (int) $login->body['data']['user']['ID'] === 100, 'Login do usuário migrado falhou.');
check($login->body['data']['user']['photo'] === $publicUser->body['data']['photo'], 'Avatar migrado não apareceu na sessão.');
check($auth->handle('GET', '/v1/images/imagem@Sample', [], $origin)->status === 200,
    'O prefixo antigo ainda deve funcionar com o identificador canônico.');
check($auth->handle('GET', '/v1/images/Nome_Antigo', [], $origin)->status === 404,
    'Um nome que existia apenas na coluna removida deve retornar 404.');
check($auth->handle('GET', '/v1/images/Sample', [], $origin)->status === 200, 'Imagem migrada indisponível.');
$db->exec("UPDATE pages SET is_searchable = 1 WHERE id = 1");
$slug = '/v1/pages/Especialidade_Teste';
$public = $auth->handle('GET', $slug, [], $origin);
check($public->status === 200 && $public->body['data']['read_only'] === false, 'Botões do artigo ficaram ocultos.');
$editor = $auth->handle('GET', $slug . '/editor', [], $origin);
check($editor->status === 200 && $editor->body['data']['source'] === 'Editado', 'Editor não abriu o artigo migrado.');
$csrf = $login->body['data']['csrf_token'];
$change = ['title' => 'EspéciAlidade Teste', 'source' => 'Texto novo', 'base_version' => $editor->body['data']['base_version']];
check($auth->handle('POST', $slug . '/preview', [], $origin, $change, $csrf)->status === 200, 'Prévia do artigo falhou.');
$db->exec("UPDATE users SET role = 'reader' WHERE id = 100");
check($auth->handle('GET', $slug, [], $origin)->status === 200, 'Leitor deve poder acessar o artigo.');
check($auth->handle('GET', $slug . '/editor', [], $origin)->status === 403, 'Leitor abriu o editor.');
check($auth->handle('PUT', $slug, [], $origin, $change, $csrf)->status === 403, 'Leitor alterou o artigo.');
check($auth->handle('POST', $slug . '/restore', [], $origin, ['revision' => 1], $csrf)->status === 403, 'Leitor restaurou uma revisão.');
$created = $auth->handle('POST', $commentRoute, [], $origin, ['body' => 'Versão inicial'], $csrf);
check($created->status === 200 && str_starts_with(end($subjects), '[comment][new]'), 'Leitor deve poder comentar e gerar log.');
$commentId = $created->body['data']['id'];
check($auth->handle('POST', $commentRoute, [], $origin, ['action' => 'update', 'id' => $commentId, 'body' => 'Versão editada'], 'wrong')->status === 403,
    'Edição de comentário ignorou CSRF.');
check($auth->handle('POST', $commentRoute, [], $origin, ['action' => 'update', 'id' => $commentId, 'body' => 'Versão editada'], $csrf)->status === 200
    && str_starts_with(end($subjects), '[comment][update]'), 'Edição deve salvar e gerar log.');
$editedComment = $auth->handle('GET', $commentRoute, [], $origin)->body['data']['items'][0];
check($editedComment['edited'] && $editedComment['body'] === 'Versão editada' && !array_key_exists('history', $editedComment),
    'Leitura comum deve marcar edição sem expor versões anteriores.');
check($auth->handle('GET', '/v1/admin/comments', [], $origin)->status === 403, 'Leitor acessou histórico administrativo.');

$db->exec("INSERT INTO users (id, name, email, password_hash, public_id, role, is_active)
    VALUES (95, 'Resposta', 'reply@example.test', '', REPEAT('e', 32), 'admin', 1)");
$commentMails = [];
$commentMailer = new MDAWiki\WikiMail($authConfig,
    static function (string $to, string $subject, string $html) use (&$commentMails): void {
        $commentMails[] = [$to, $subject, $html];
    });
$commentService = new MDAWiki\PageComments(new MDAWiki\Database($db), $authConfig, $commentMailer);
$respondent = ['ID' => 95, 'role' => 'admin', 'NOME' => 'Resposta', 'APELIDO' => 'Resposta'];
$reply = $commentService->write('Especialidade_Teste', ['parent_id' => $commentId, 'body' => '<b>Resposta</b>'], $respondent);
check(count($commentMails) === 2 && $commentMails[1][0] === 'migrated@example.test'
    && str_contains($commentMails[1][2], '#comentario-' . $reply['id'])
    && str_contains($commentMails[1][2], '&lt;b&gt;Resposta&lt;/b&gt;'), 'A resposta deve avisar o autor com link direto e texto seguro.');
$thread = $commentService->list('Especialidade_Teste', [], null)['items'][0];
check($thread['replies'][0]['plus'] && !$thread['can_edit'], 'Leitura pública deve exibir o selo sem permissões de edição.');
check($auth->handle('POST', $commentRoute, [], $origin, ['action' => 'delete', 'id' => $commentId], $csrf)->status === 200
    && str_starts_with(end($subjects), '[comment][delete]'), 'Exclusão deve gerar log.');
$thread = $commentService->list('Especialidade_Teste', [], null)['items'][0];
check($thread['deleted'] && $thread['body'] === null && $thread['replies'][0]['id'] === $reply['id'], 'Exclusão deve preservar respostas visíveis.');
$commentService->write('Especialidade_Teste', ['action' => 'delete', 'id' => $reply['id']], $respondent);
check(!$commentService->list('Especialidade_Teste', [], null)['items'], 'Comentários excluídos sem respostas visíveis devem ficar ocultos.');
$db->beginTransaction();
$db->exec("UPDATE plus_periods SET revoked_at = UTC_TIMESTAMP() WHERE user_id = 100");
check($auth->handle('GET', $exportRoute, ['format' => 'json'], $origin)->status === 403,
    'Usuário sem Plus não deve baixar diretamente pela API.');
$db->exec("UPDATE users SET role = 'admin' WHERE id = 100");
$db->exec("INSERT INTO pages (identifier, slug, title, kind, is_searchable)
    VALUES ('especialidades', 'Especialidades', 'Especialidades', 'article', 1)");
$exportCategory = (int) $db->lastInsertId();
$exportPage = $db->prepare("INSERT INTO pages (identifier, slug, title, source, kind, is_searchable)
    VALUES (?, ?, ?, ?, 'article', ?)");
$exportLink = $db->prepare('INSERT INTO page_categories (page_id, category_id, position) VALUES (?, ?, 1)');
$exportPage->execute(['especialidade-publica-exportacao', 'Especialidade-Publica-Exportacao',
    'Especialidade pública', 'Texto com <tag> & acentuação', 1]);
$template = $db->prepare('INSERT INTO page_templates (page_id, template, meta) VALUES (?, ?, ?)');
$visibleHonor = (int) $db->lastInsertId();
$exportLink->execute([$visibleHonor, $exportCategory]);
$template->execute([$visibleHonor, 'pathfinder_honor', json_encode(['area_code' => 'EN', 'code' => '17', 'master' => true])]);
$exportPage->execute(['especialidade-oculta-exportacao', 'Especialidade-Oculta-Exportacao',
    'Especialidade oculta', 'Privado', 0]);
$hiddenHonor = (int) $db->lastInsertId();
$exportLink->execute([$hiddenHonor, $exportCategory]);
$template->execute([$hiddenHonor, 'pathfinder_honor', json_encode(['area_code' => 'EN', 'code' => '18'])]);
$exportPage->execute(['especialidade-sem-template', 'Especialidade-Sem-Template', 'Sem template', 'Texto', 1]);
$exportLink->execute([(int) $db->lastInsertId(), $exportCategory]);
$exportPage->execute(['habilidade-aventureiros', 'Habilidade-Aventureiros', 'Habilidade de Aventureiros', 'Aventureiros', 1]);
$template->execute([(int) $db->lastInsertId(), 'adventurer_honor', json_encode(['area_code' => 'AM', 'code' => '9'])]);
$db->exec("UPDATE users SET role = 'user' WHERE id = 100");
$db->exec("UPDATE plus_orders SET approved_at = UTC_TIMESTAMP() WHERE id = 1");
$db->exec("UPDATE plus_periods SET revoked_at = NULL, starts_at = UTC_TIMESTAMP() - INTERVAL 1 DAY,
    ends_at = UTC_TIMESTAMP() + INTERVAL 1 DAY WHERE order_id = 1");
$jsonExport = $auth->handle('GET', $exportRoute, ['format' => 'json'], $origin);
$db->exec("UPDATE users SET role = 'admin' WHERE id = 100");
$xmlExport = $auth->handle('GET', $exportRoute, ['format' => 'xml'], $origin);
$exportData = json_decode($jsonExport->rawBody ?? '', true, flags: JSON_THROW_ON_ERROR);
check(array_keys($exportData) === ['extracted_at', 'type', 'pages']
    && $exportData['type'] === 'Especialidades de Desbravadores'
    && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $exportData['extracted_at']) === 1,
    'A exportação deve indicar tipo e data de extração em UTC.');
$pages = $exportData['pages'];
check($jsonExport->status === 200 && $jsonExport->headers['Cache-Control'] === 'private, no-store'
    && $jsonExport->headers['Content-Disposition'] === 'attachment; filename="mdawiki-especialidades.json"'
    && count($pages) === 1 && $pages[0]['markdown'] === 'Texto com <tag> & acentuação'
    && $pages[0]['meta']['area_code'] === 'EN' && $pages[0]['meta']['master'] === true,
    'Exportação JSON deve incluir conteúdo público, sem páginas ocultas.');
$xml = new DOMDocument();
check($xmlExport->status === 200 && $xml->loadXML($xmlExport->rawBody ?? '')
    && $xml->documentElement->getAttribute('type') === 'Especialidades de Desbravadores'
    && $xml->documentElement->getAttribute('extracted_at') !== ''
    && !$xml->documentElement->hasAttribute('schema_version') && !$xml->documentElement->hasAttribute('category')
    && $xml->getElementsByTagName('markdown')->item(0)?->textContent === $pages[0]['markdown']
    && $xml->getElementsByTagName('meta')->item(0)?->getElementsByTagName('master')->item(0)?->textContent === 'true',
    'A exportação XML deve codificar corretamente o conteúdo Markdown.');
check($auth->handle('GET', $exportRoute, ['format' => 'csv'], $origin)->status === 422,
    'A API deve rejeitar formatos fora do catálogo.');
$adventurersRoute = '/v1/developer-materials/especialidades-aventureiros';
$adventurersJson = $auth->handle('GET', $adventurersRoute, ['format' => 'json'], $origin);
$adventurersData = json_decode($adventurersJson->rawBody ?? '', true, flags: JSON_THROW_ON_ERROR);
check($adventurersData['type'] === 'Especialidades de Aventureiros', 'Tipo de exportação de Aventureiros incorreto.');
$adventurers = $adventurersData['pages'];
check($adventurersJson->status === 200 && count($adventurers) === 1 && $adventurers[0]['slug'] === 'Habilidade-Aventureiros'
    && $adventurers[0]['meta']['code'] === '9' && $adventurers[0]['meta']['is_obsolete'] === false,
    'A exportação de Aventureiros deve usar apenas o template adventurer_honor.');
$adventurersXml = $auth->handle('GET', $adventurersRoute, ['format' => 'xml'], $origin);
check($adventurersXml->status === 200 && $xml->loadXML($adventurersXml->rawBody ?? '')
    && $xml->getElementsByTagName('meta')->item(0)?->getElementsByTagName('is_obsolete')->item(0)?->textContent === 'false'
    && $adventurersXml->headers['Content-Disposition'] === 'attachment; filename="mdawiki-especialidades-aventureiros.xml"',
    'A exportação XML de Aventureiros deve ter o nome e os metadados correspondentes.');
$db->rollBack();
$db->exec("UPDATE users SET role = 'admin' WHERE id = 100");
$adminComments = $auth->handle('GET', '/v1/admin/comments', [], $origin)->body['data']['items'];
check(count($adminComments) === 2 && $adminComments[1]['deleted_at'] && $adminComments[1]['history'][0]['comment'] === 'Versão inicial',
    'Admin deve consultar textos excluídos e histórico de edições.');
$db->exec("DELETE FROM users WHERE id = 95");
$db->exec("UPDATE users SET role = 'user' WHERE id = 100");
$saved = $auth->handle('PUT', $slug, [], $origin, $change, $csrf);
check($saved->status === 200, 'Salvamento do artigo migrado falhou.');
check(end($subjects) === '[page][update] EspéciAlidade Teste', 'Alteração do artigo deve notificar o admin.');
check($auth->handle('PUT', $slug, [], $origin, $change, $csrf)->status === 409, 'Versão desatualizada sobrescreveu artigo.');
check(str_contains($mailBody, 'href="https://example.test/Esp%C3%A9ciAlidade-Teste"'), 'E-mail deve usar o endereço canônico do artigo.');
$history = $auth->handle('GET', $slug . '/history', [], $origin);
check($history->status === 200 && $history->body['data']['revisions'][0]['source'] === 'Texto novo', 'Revisão salva não consta no histórico.');
$db->exec("UPDATE users SET role = 'admin' WHERE id = 100");
$imageId = $db->query('SELECT id FROM images')->fetchColumn();
$articleId = $importedPage['id'];
$change = [
    'title' => 'EspéciAlidade Teste',
    'source' => "![Sample](/i/Sample)\n\n::video[https://youtu.be/BS91_v7CYp0]\n\n## Seção\n\n[Ver imagem](/Imagem#Detalhes) [Site](https://example.org/)",
    'categories' => ['Imagem', 'IMAGEM', 'Estudos da Natureza', 'abc', 'ÁBC'],
    'base_version' => $history->body['data']['base_version'],
];
$saved = $auth->handle('PUT', $slug, [], $origin, $change, $csrf);
check($saved->status === 200, 'Salvamento com vínculos falhou.');
$contributions = $auth->handle('GET', '/v1/public-users/' . $publicId, [], $origin)->body['data']['edited_pages'];
check(count(array_filter($contributions, static fn ($page) => $page['slug'] === 'EspéciAlidade-Teste')) === 1,
    'O perfil deve listar uma única vez o artigo público com várias revisões do usuário.');
$categoryIds = $db->query("SELECT id FROM pages WHERE identifier IN ('estudos-da-natureza', 'abc') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
check(count($categoryIds) === 2, 'Categorias ausentes não foram criadas uma vez por identificador.');
$targetId = $db->query("SELECT id FROM pages WHERE identifier = 'imagem'")->fetchColumn();
$expectedCategories = [$targetId, ...$categoryIds];
check($db->query("SELECT category_id FROM page_categories WHERE page_id = $articleId ORDER BY position")->fetchAll(PDO::FETCH_COLUMN)
    === $expectedCategories, 'Categorias sem vínculo por ID ou fora de ordem.');
$abc = $auth->handle('GET', '/v1/pages/abc', [], $origin);
check($abc->status === 200 && $abc->body['data']['html'] === ''
    && (int) $abc->body['data']['category_members'][0]['id'] === (int) $articleId, 'Página de categoria vazia ou lista de artigos incorreta.');
foreach (['page_images' => 'image_id', 'page_links' => 'target_page_id'] as $table => $column) {
    check($db->query("SELECT $column FROM $table WHERE page_id = $articleId")->fetchAll(PDO::FETCH_COLUMN) === [$table === 'page_images' ? $imageId : $targetId],
        "Vínculo por ID incorreto em $table.");
}
foreach (['page_headings', 'page_external_links', 'page_videos'] as $table) {
    check((int) $db->query("SELECT COUNT(*) FROM $table WHERE page_id = $articleId")->fetchColumn() > 0,
        "Salvamento não preencheu $table.");
}
$db->exec("UPDATE pages SET rendered_html = 'desatualizado' WHERE id = $articleId");
$db->exec("INSERT INTO page_rebuild_queue (page_id) VALUES ($articleId)");
$queue = $auth->handle('GET', '/v1/catalog', ['type' => 'atualizar'], $origin);
check($queue->status === 200 && (int) $queue->body['data']['items'][0]['id'] === (int) $articleId, 'Página pendente ausente da fila.');
$db->prepare('INSERT INTO page_includes (page_id, target_page_id, position) VALUES (?, ?, 0), (?, ?, 1)')
    ->execute([$targetId, $articleId, $targetId, $articleId]);
$beforeRebuild = count($subjects);
$rebuilt = $auth->handle('POST', $slug . '/rebuild', [], $origin, [], $csrf);
check($rebuilt->status === 200 && $rebuilt->body['data'] === $saved->body['data'], 'Atualizar alterou a revisão ou versão de edição.');
check((int) $db->query("SELECT COUNT(*) FROM page_revisions WHERE page_id = $articleId")->fetchColumn() === 2, 'Atualizar criou histórico.');
check($db->query("SELECT category_id FROM page_categories WHERE page_id = $articleId ORDER BY position")->fetchAll(PDO::FETCH_COLUMN) === $expectedCategories, 'Atualizar deve preservar as categorias estruturadas.');
check($db->query("SELECT rendered_html FROM pages WHERE id = $articleId")->fetchColumn() !== 'desatualizado', 'Atualizar não refez HTML.');
check((int) $db->query("SELECT COUNT(*) FROM page_rebuild_queue WHERE page_id = $articleId")->fetchColumn() === 0, 'Reprocessamento não removeu a pendência.');
check($db->query("SELECT page_id FROM page_rebuild_queue")->fetchAll(PDO::FETCH_COLUMN) === [$targetId],
    'Páginas dependentes devem entrar na fila uma única vez.');
check(count($subjects) === $beforeRebuild, 'Reprocessamento não deve enviar e-mail.');
$imageKey = $db->query("SELECT f.storage_key FROM images i JOIN files f ON f.id = i.file_id WHERE i.id = $imageId")->fetchColumn();

check($normalized->canServeArticleFile($imageKey), 'Imagem pública fora da busca deve carregar nos artigos.');
$db->exec("UPDATE images SET access_level_id = 5 WHERE id = $imageId");
check(!$normalized->canServeArticleFile($imageKey), 'Arquivo de imagem restrita ficou público.');
$db->exec("UPDATE images SET access_level_id = 1 WHERE id = $imageId");
$db->prepare('UPDATE pages SET rendered_html = ? WHERE id = ?')->execute([
    '<a href="https://mda.wiki.br/imagem@Sample"><img src="{{{url_diretorio}}}@imgs/img_nao_encontrada.png"></a>'
    . '<a href="{{{url_site}}}Nao_Cadastrada#Topico" class="wiki">Link ausente</a>'
    . '<a href="https://example.org/Fora/">Externo</a>', $articleId]);
$relatedId = $categoryIds[0];
$db->exec("INSERT INTO page_links (page_id, target_page_id, position) VALUES ($relatedId, $articleId, 1)");
$db->exec("INSERT INTO page_categories (page_id, category_id, position) VALUES ($relatedId, $targetId, 1)");
$shown = $auth->handle('GET', $slug, [], $origin)->body['data'];
check(str_contains($shown['html'], $imageKey) && str_contains($shown['html'], '/i/Sample'), 'HTML migrado continuou mostrando imagem quebrada.');
check(str_contains($shown['html'], 'class="wiki text-danger"') && count($shown['missing_links']) === 1
    && $shown['missing_links'][0]['slug'] === 'Nao_Cadastrada', 'Link ausente sem card ou destaque.');
check((int) $shown['mentions'][0]['id'] === (int) $relatedId
    && (int) $shown['related_pages'][0]['id'] === (int) $relatedId, 'Cards de menções e páginas relacionadas vazios.');
$shownImage = $auth->handle('GET', '/v1/images/Sample', [], $origin)->body['data'];
check((int) $shownImage['pages'][0]['id'] === (int) $articleId && $shownImage['meta']['width'] === 1
    && count($shownImage['history']) === 4, 'Imagem sem propriedades, vínculos ou histórico.');
$db->exec("UPDATE users SET display_name = 'Editor de teste' WHERE id = 100");
$missingRoute = '/v1/admin/non-existent-images';
$db->exec("INSERT INTO images (identifier, slug, title, meta) VALUES ('imagem-ausente', 'Imagem-Ausente', 'Imagem ausente', '{}')");
$missingId = (int) $db->lastInsertId();
$db->exec("INSERT INTO page_images (page_id, image_id, position) VALUES ($articleId, $missingId, 999)");
$db->prepare("INSERT INTO files (sha256, storage_key, mime_type, size_bytes) VALUES (?, ?, 'image/gif', 1)")
    ->execute([str_repeat('f', 64), 'articles/' . str_repeat('f', 64) . '.gif']);
$unusedFile = (int) $db->lastInsertId();
$db->exec("INSERT INTO image_revisions (image_id, file_id) VALUES ($missingId, 1), ($missingId, $unusedFile), ($missingId, NULL)");
$db->exec("UPDATE users SET role = 'user' WHERE id = 100");
check($auth->handle('GET', $missingRoute, [], $origin)->status === 403, 'Lista de imagens inexistentes exposta.');
check($auth->handle('POST', $missingRoute, [], $origin, ['id' => $missingId], $csrf)->status === 403,
    'Usuário sem acesso administrativo conseguiu apagar revisões.');
$db->exec("UPDATE users SET role = 'admin' WHERE id = 100");
$missing = $auth->handle('GET', $missingRoute, [], $origin);
$missingImage = array_column($missing->body['data']['items'] ?? [], null, 'id')[$missingId] ?? null;
check($missing->status === 200 && (int) ($missingImage['revisions'] ?? 0) === 3,
    'Imagem sem arquivo não entrou na lista administrativa.');
check($auth->handle('POST', $missingRoute, [], $origin, ['id' => $missingId], 'invalid')->status === 403,
    'Exclusão de histórico aceitou CSRF inválido.');
check($auth->handle('POST', $missingRoute, [], $origin, ['id' => $imageId], $csrf)->status === 409,
    'Exclusão de histórico aceitou imagem com arquivo atual.');
check($auth->handle('POST', $missingRoute, [], $origin, ['id' => $missingId], $csrf)->status === 200,
    'Exclusão do histórico da imagem inexistente falhou.');
check((int) $db->query("SELECT COUNT(*) FROM image_revisions WHERE image_id = $missingId")->fetchColumn() === 0
    && (int) $db->query("SELECT COUNT(*) FROM files WHERE id = $unusedFile")->fetchColumn() === 0
    && (int) $db->query('SELECT COUNT(*) FROM files WHERE id = 1')->fetchColumn() === 1
    && (int) $db->query("SELECT COUNT(*) FROM images WHERE id = $missingId")->fetchColumn() === 0
    && (int) $db->query("SELECT COUNT(*) FROM page_images WHERE image_id = $missingId")->fetchColumn() === 0,
    'A exclusão deve remover o cadastro e os vínculos, preservando arquivos compartilhados.');
$db->exec("INSERT INTO images (identifier, slug, title, meta) VALUES ('sem-revisoes', 'Sem-Revisoes', 'Sem revisões', '{}')");
$withoutRevisions = (int) $db->lastInsertId();
check($auth->handle('POST', $missingRoute, [], $origin, ['id' => $withoutRevisions], $csrf)->status === 200
    && (int) $db->query("SELECT COUNT(*) FROM images WHERE id = $withoutRevisions")->fetchColumn() === 0,
    'Imagem inexistente sem revisões também deve ser removida.');
$upload = $auth->handle('PUT', '/v1/images/Esd', [], $origin, ['data' => $a, 'base_version' => ''], $csrf);
check($upload->status === 200 && $upload->body['data']['slug'] === 'Esd', 'Envio inicial da imagem falhou.');
check(count($upload->body['data']['history']) === 1 && $upload->body['data']['history'][0]['url'] === $upload->body['data']['url'],
    'O cadastro deve registrar a primeira revisão com o arquivo atual.');
$gallery = $auth->handle('GET', '/v1/admin/images', ['sort' => 'size', 'direction' => 'asc'], $origin);
check($gallery->status === 200 && in_array('Esd', array_column($gallery->body['data']['items'], 'slug'), true),
    'A galeria administrativa deve incluir a imagem criada.');
$galleryImage = array_values(array_filter($gallery->body['data']['items'], static fn ($item) => $item['slug'] === 'Esd'))[0];
$original = $auth->handle('GET', '/v1/admin/images', ['original' => $galleryImage['id']], $origin);
check($original->status === 200 && $original->rawBody === $gif && $original->headers['Content-Type'] === 'image/gif',
    'O visualizador administrativo deve retornar os bytes originais.');
check(str_contains($mailBody, 'href="https://example.test/i/Esd"'), 'E-mail deve apontar para a página da imagem.');
$changedImage = $auth->handle('PUT', '/v1/images/Esd', [], $origin, ['data' => $b, 'base_version' => $upload->body['data']['version']], $csrf);
check($changedImage->status === 200 && count($changedImage->body['data']['history']) === 2 && $changedImage->body['data']['history'][1]['url'] === $upload->body['data']['url'],
    'Substituição deve preservar o arquivo anterior.');
check(array_slice($subjects, -2) === ['[img][new] Esd', '[img][update] Esd'], 'Envio e substituição devem notificar o admin.');
$oldImage = $changedImage->body['data']['history'][1];
check($oldImage['author'] === 'Editor de teste', 'Histórico deve mostrar o autor do arquivo anterior.');
$restore = $auth->handle('PUT', '/v1/images/Esd', [], $origin,
    ['revision_id' => $oldImage['id'], 'base_version' => $changedImage->body['data']['version']], $csrf);
check($restore->status === 200 && $restore->body['data']['url'] === $upload->body['data']['url']
    && count($restore->body['data']['history']) === 3, 'Restaurar deve preservar a versão substituída.');
$cleared = $auth->handle('PUT', '/v1/images/Esd', [], $origin,
    ['clear' => true, 'base_version' => $restore->body['data']['version']], $csrf);
check($cleared->status === 200 && end($subjects) === '[img][delete] Esd', 'Remoção do arquivo deve notificar o admin.');
check($auth->handle('GET', '/v1/pages/I/editor', [], $origin)->status === 422, 'Endereço de um caractere deve ser reservado.');
$change['source'] = 'Sem vínculos';
$change['categories'] = [];
$change['base_version'] = $rebuilt->body['data']['base_version'];
check($auth->handle('PUT', $slug, [], $origin, $change, $csrf)->status === 200, 'Remoção dos vínculos falhou.');
foreach (['page_categories', 'page_images', 'page_links', 'page_headings', 'page_external_links', 'page_videos'] as $table) {
    check((int) $db->query("SELECT COUNT(*) FROM $table WHERE page_id = $articleId")->fetchColumn() === 0, "Vínculos antigos em $table.");
}
$accountService = new MDAWiki\Accounts(new MDAWiki\Database($db), $session, $authConfig,
    static function (string $to, string $subject, string $body) use (&$mailBody): void { $mailBody = $body; });
$accountService->notifyProfile(100);
check(str_contains($mailBody, 'href="https://example.test/u/' . $publicId . '"'), 'E-mail deve apontar para o perfil público do usuário.');
check($auth->handle('POST', '/v1/auth/logout', [], $origin, [], $login->body['data']['csrf_token'])->status === 200, 'Logout migrado falhou.');

$addRelated = $db->prepare("INSERT INTO pages (identifier, slug, title, kind, is_searchable)
    VALUES (?, ?, ?, 'article', ?)");
$relate = $db->prepare('INSERT INTO page_categories (page_id, category_id, position) VALUES (?, ?, ?)');
$relate->execute([$articleId, $categoryIds[0], 1]);
$relate->execute([$articleId, $categoryIds[1], 2]);
$publicIds = [];
for ($i = 1; $i <= 8; $i++) {
    $name = 'related-' . $i;
    $addRelated->execute([$name, $name, $name, $i === 8 ? 0 : 1]);
    $id = $db->lastInsertId();
    $relate->execute([$id, $categoryIds[0], 1]);
    $relate->execute([$id, $categoryIds[1], 2]);
    if ($i < 8) $publicIds[] = $id;
}
$related = array_column($normalized->find('Especialidade-Teste')['related_pages'], 'id');
check(count($related) === 5 && count(array_unique($related)) === 5
    && array_diff($related, $publicIds) === [], 'A amostra deve ter cinco páginas relacionadas públicas e distintas.');

$createSlug = '/v1/pages/Novo_artigo';
check($auth->handle('GET', $createSlug . '/editor', [], $origin)->status === 401, 'Editor novo exige autenticação.');
$credentials = ['email' => 'migrated@example.test', 'password' => 'legacy-password'];
$login = $auth->handle('POST', '/v1/auth/login', [], $origin, $credentials, $session->data['csrf']);
check($login->status === 200, 'Login para testar criação falhou.');
$csrf = $login->body['data']['csrf_token'];
$draft = $auth->handle('GET', $createSlug . '/editor', [], $origin);
check($draft->status === 200 && $draft->body['data']['exists'] === false
    && $draft->body['data']['title'] === 'Novo artigo' && $draft->body['data']['source'] === ''
    && $draft->body['data']['format'] === 'markdown', 'Editor novo deve abrir vazio em Markdown.');
check($auth->handle('POST', $createSlug . '/preview', [], $origin, ['source' => '**Prévia de artigo**', 'format' => 'markdown'], $csrf)->status === 200
    && $auth->handle('GET', $createSlug, [], $origin)->status === 404, 'Prévia não deve criar artigo.');
$wikiDraft = ['title' => 'Novo artigo', 'source' => '#Wiki', 'format' => 'wiki', 'base_version' => ''];
check($auth->handle('POST', $createSlug . '/preview', [], $origin, $wikiDraft, $csrf)->status === 409
    && $auth->handle('PUT', $createSlug, [], $origin, $wikiDraft, $csrf)->status === 409,
    'O editor deve rejeitar o formato wiki explícito.');
$draftSource = "**Primeiro conteúdo**\n\n[[União Central Brasileira]] e [[especialidade teste|Especialidade]]."
    . "\n\nExemplo: `[[literal]]`.\n\n```md\n[[código]]\n```";
$expectedSource = str_replace(['[[União Central Brasileira]]', '[[especialidade teste|Especialidade]]'],
    ['[União Central Brasileira](/União-Central-Brasileira)', '[Especialidade](/EspéciAlidade-Teste)'], $draftSource);
$previewLinks = $auth->handle('POST', $createSlug . '/preview', [], $origin, ['source' => $draftSource, 'format' => 'markdown'], $csrf);
check($previewLinks->status === 200 && str_contains($previewLinks->body['data']['html'], '>Especialidade</a>'),
    'A prévia em Markdown deve converter o link legado.');
$create = ['title' => 'Novo artigo', 'source' => $draftSource, 'format' => 'markdown', 'base_version' => $draft->body['data']['base_version']];
$matchingTitle = $auth->handle('GET', $createSlug . '/editor', ['title' => 'NóvO-artigO'], $origin);
$otherTitle = $auth->handle('GET', $createSlug . '/editor', ['title' => 'Novo artigo Téste'], $origin);
check($matchingTitle->status === 200 && array_key_exists('slug', $matchingTitle->body['data'])
    && $matchingTitle->body['data']['slug'] === null && $otherTitle->body['data']['slug'] === 'Novo-artigo-Téste',
    'O editor deve comparar identificadores e preservar acentos no endereço de destino.');
$mismatched = $auth->handle('PUT', $createSlug, [], $origin, array_replace($create, ['title' => 'Outro título']), $csrf);
check($mismatched->status === 422 && $mismatched->body['error']['code'] === 'page_title_mismatch'
    && $mismatched->body['error']['slug'] === 'Outro-título' && $auth->handle('GET', $createSlug, [], $origin)->status === 404,
    'Um título incompatível não deve criar uma página.');
$created = $auth->handle('PUT', $createSlug, [], $origin, array_replace($create, ['title' => 'NóvO-artigO']), $csrf);
check($created->status === 200 && $created->body['data']['slug'] === 'Novo-artigo'
    && $created->body['data']['revision'] === 1, 'Criação deve retornar URL canônica e primeira revisão.');
check($auth->handle('GET', $createSlug . '/editor', [], $origin)->body['data']['source'] === $expectedSource
    && $db->query("SELECT source FROM page_revisions WHERE slug = 'Novo-artigo' AND revision_number = 1")->fetchColumn() === $expectedSource,
    'Artigo e revisão devem guardar links Markdown, preservando os exemplos em código.');
check($auth->handle('PUT', $createSlug, [], $origin, $create, $csrf)->status === 409, 'Segundo rascunho não deve sobrescrever a página.');
$mismatchedUpdate = $auth->handle('PUT', $createSlug, [], $origin, array_replace($create, [
    'title' => 'EspéciAlidade Teste', 'base_version' => $created->body['data']['base_version'],
]), $csrf);
check($mismatchedUpdate->status === 409 && $mismatchedUpdate->body['error']['code'] === 'page_name_taken',
    'Uma edição não deve ocupar o identificador de outra página.');
$createdPage = $auth->handle('GET', $createSlug, [], $origin);
check($createdPage->status === 200 && str_contains($createdPage->body['data']['html'], '<strong>Primeiro conteúdo</strong>'), 'Artigo salvo deve aparecer na leitura.');

$imageRoute = '/v1/images/RefreshImage';
$gif = base64_decode(explode(',', $a, 2)[1], true);
$originalData = 'data:image/gif;base64,' . base64_encode($gif . 'original');
$newData = 'data:image/gif;base64,' . base64_encode($gif . 'replacement');
$firstImage = $auth->handle('PUT', $imageRoute, [], $origin, ['data' => $originalData, 'base_version' => ''], $csrf);
check($firstImage->status === 200, 'Imagem inicial do teste não foi criada.');
$firstImage = $firstImage->body['data'];
$linkedArticles = ['Imagem-Vinculada-Markdown' => '![Imagem](/i/RefreshImage)',
    'Imagem-Vinculada-Galeria' => ":::galeria\n![Imagem](/i/RefreshImage)\n:::"];
foreach ($linkedArticles as $name => $source) {
    $createdArticle = $auth->handle('PUT', '/v1/pages/' . $name, [], $origin,
        ['title' => $name, 'source' => $source, 'base_version' => ''], $csrf);
    check($createdArticle->status === 200, 'Página vinculada não foi criada.');
}
$swap = $auth->handle('PUT', $imageRoute, [], $origin, ['data' => $newData, 'base_version' => $firstImage['version']], $csrf);
check($swap->status === 200, 'Não foi possível substituir a imagem vinculada.');
$swap = $swap->body['data'];
foreach ($linkedArticles as $name => $source) {
    $stored = $db->query("SELECT rendered_html FROM pages WHERE slug = '$name'")->fetchColumn();
    check(str_contains($stored, $swap['url']) && !str_contains($stored, $firstImage['url']),
        'O HTML salvo da página vinculada ainda aponta para o arquivo antigo.');
}
check(count($swap['pages']) === 2, 'O reprocessamento perdeu vínculos.');
$restoredImage = $auth->handle('PUT', $imageRoute, [], $origin,
    ['revision_id' => $swap['history'][1]['id'], 'base_version' => $swap['version']], $csrf);
check($restoredImage->status === 200, 'Restauração da imagem vinculada falhou.');
foreach ($linkedArticles as $name => $source) {
    $stored = $db->query("SELECT rendered_html FROM pages WHERE slug = '$name'")->fetchColumn();
    check(str_contains($stored, $firstImage['url']), 'A restauração não propagou o arquivo anterior.');
    $history = $auth->handle('GET', '/v1/pages/' . $name . '/history', [], $origin);
    check(count($history->body['data']['revisions']) === 1, 'Atualização de imagem criou revisão da página.');
}

$clear = $auth->handle('PUT', $imageRoute, [], $origin,
    ['clear' => true, 'base_version' => $restoredImage->body['data']['version']], $csrf);
check($clear->status === 200 && $clear->body['data']['url'] === null && count($clear->body['data']['pages']) === 2,
    'Excluir deve deixar a imagem sem arquivo e preservar seus vínculos.');
$cleared = $clear->body['data'];
foreach ($linkedArticles as $name => $source) {
    $stored = $db->query("SELECT rendered_html FROM pages WHERE slug = '$name'")->fetchColumn();
    check(str_contains($stored, '/assets/img_nao_encontrada.svg') && !str_contains($stored, $firstImage['url']),
        'O artigo vinculado deve mostrar o marcador de imagem vazia.');
}
$undo = $auth->handle('PUT', $imageRoute, [], $origin,
    ['revision_id' => $cleared['history'][0]['id'], 'base_version' => $cleared['version']], $csrf);
check($undo->status === 200 && $undo->body['data']['url'] === $firstImage['url'],
    'O arquivo excluído deve permanecer disponível para restauração.');
foreach ($linkedArticles as $name => $source) {
    $stored = $db->query("SELECT rendered_html FROM pages WHERE slug = '$name'")->fetchColumn();
    check(str_contains($stored, $firstImage['url']) && !str_contains($stored, 'img_nao_encontrada'),
        'A restauração após a exclusão deve atualizar novamente os artigos.');
}

$missingName = 'Imagem-Nunca-Cadastrada';
$missingArticle = '/v1/pages/Teste-Imagem-Ausente';
$createdMissing = $auth->handle('PUT', $missingArticle, [], $origin,
    ['title' => 'Teste Imagem Ausente', 'source' => '![Imagem](/i/' . $missingName . ')', 'format' => 'markdown', 'base_version' => ''], $csrf);
check($createdMissing->status === 200, 'O artigo com imagem inexistente deve salvar normalmente.');
$pendingImage = $auth->handle('GET', '/v1/images/' . $missingName, [], $origin);
check($pendingImage->status === 200 && $pendingImage->body['data']['url'] === null
    && in_array('Teste-Imagem-Ausente', array_column($pendingImage->body['data']['pages'], 'slug'), true),
    'A imagem referenciada sem arquivo deve existir e ficar vinculada ao artigo.');
check((int) $db->query("SELECT COUNT(*) FROM images i JOIN page_images pi ON pi.image_id = i.id
    WHERE i.slug = 'Imagem-Nunca-Cadastrada' AND i.file_id IS NULL")->fetchColumn() === 1,
    'O vínculo deve apontar para o cadastro provisório com file_id nulo.');
$article = $auth->handle('GET', $missingArticle, [], $origin)->body['data'];
check(str_contains($article['html'], '/assets/img_nao_encontrada.svg'), 'Imagem nunca cadastrada deve renderizar o marcador.');
$db->prepare('UPDATE pages SET rendered_html = ? WHERE slug = ?')->execute([
    '<figure><img src="{{{url_diretorio}}}@imgs/img_nao_encontrada.png"></figure>', 'Teste-Imagem-Ausente',
]);
$article = $auth->handle('GET', $missingArticle, [], $origin)->body['data'];
check(str_contains($article['html'], '/assets/img_nao_encontrada.svg') && !str_contains($article['html'], 'img_nao_encontrada.png'),
    'O artigo processado anteriormente deve trocar o marcador antigo na leitura.');

$includeSlug = 'Teste-Inclusao-Imagem-Ausente';
foreach ([
    $includeSlug => ['source' => '::incluir[/Teste-Imagem-Ausente]'],
    $missingName => ['source' => 'Biografia de teste', 'templates' => [['template' => 'person', 'meta' => []]]],
] as $name => $payload) {
    $created = $auth->handle('PUT', '/v1/pages/' . $name, [], $origin,
        $payload + ['title' => $name, 'format' => 'markdown', 'base_version' => ''], $csrf);
    check($created->status === 200, 'Não foi possível criar a página de teste: ' . $name);
    $stored = $db->query("SELECT rendered_html FROM pages WHERE slug = '$name'")->fetchColumn();
    check(str_contains($stored, 'img_nao_encontrada.svg'), 'A página deve exibir o marcador antes do upload: ' . $name);
}

$newImage = $auth->handle('PUT', '/v1/images/' . $missingName, [], $origin,
    ['data' => $originalData, 'base_version' => ''], $csrf);
check($newImage->status === 200, 'A imagem criada depois do artigo deve ser salva.');
check(in_array('Teste-Imagem-Ausente', array_column($newImage->body['data']['pages'], 'slug'), true),
    'O artigo deve aparecer entre as páginas vinculadas logo após criar a imagem.');
$article = $auth->handle('GET', $missingArticle, [], $origin)->body['data'];
check(str_contains($article['html'], $newImage->body['data']['url']) && !str_contains($article['html'], 'img_nao_encontrada'),
    'O HTML armazenado deve trocar o marcador pela imagem nova.');
foreach (['Teste-Imagem-Ausente', $includeSlug, $missingName] as $name) {
    $stored = $db->query("SELECT rendered_html FROM pages WHERE slug = '$name'")->fetchColumn();
    check(str_contains($stored, $newImage->body['data']['url']) && !str_contains($stored, 'img_nao_encontrada'),
        'O upload deve atualizar o HTML armazenado da página: ' . $name);
}
$history = $auth->handle('GET', $missingArticle . '/history', [], $origin);
check(count($history->body['data']['revisions']) === 1, 'Vincular a imagem nova não deve gerar uma revisão do artigo.');

$csrf = $auth->handle('GET', '/v1/auth/session', [], $origin)->body['data']['csrf_token'];
$registration = ['name' => 'Conta Nova', 'email' => 'new-normalized@example.test',
    'password' => 'Abc1!2', 'password_confirmation' => 'Abc1!2'];
$lastUserId = (int) $db->query('SELECT MAX(id) FROM users')->fetchColumn();
$register = $auth->handle('POST', '/v1/auth/register', [], $origin, $registration, $csrf);
check($register->status === 200, 'Cadastro na base migrada falhou: ' . json_encode($register->body));
$newUserId = (int) $db->query("SELECT id FROM users WHERE email = 'new-normalized@example.test'")->fetchColumn();
check($newUserId === $lastUserId + 1, 'Cadastro deve continuar a sequência de IDs importados.');
check(preg_match('/code=([0-9]{6})/', $activationMail, $firstCode) === 1, 'Código inicial ausente.');
check($auth->handle('POST', '/v1/auth/register', [], $origin, $registration, $csrf)->status === 409, 'Cadastro duplicado aceito.');
check($auth->handle('POST', '/v1/auth/resend', [], $origin, ['email' => $registration['email']], $csrf)->status === 200, 'Reenvio falhou.');
check(preg_match('/code=([0-9]{6})/', $activationMail, $newCode) === 1 && $newCode[1] !== $firstCode[1], 'Reenvio não gerou outro código.');
check($auth->handle('POST', '/v1/auth/activate', [], $origin, ['code' => $firstCode[1], 'email' => $registration['email']], $csrf)->status === 422, 'Código substituído aceito.');
check($auth->handle('POST', '/v1/auth/activate', [], $origin, ['code' => $newCode[1], 'email' => $registration['email']], $csrf)->status === 200, 'Ativação falhou.');
check($auth->handle('POST', '/v1/auth/activate', [], $origin, ['code' => $newCode[1], 'email' => $registration['email']], $csrf)->status === 422, 'Código consumido foi aceito.');
$firstLogin = $auth->handle('POST', '/v1/auth/login', [], $origin, $registration, $csrf);
check($firstLogin->status === 200 && $firstLogin->body['data']['first_login'] === true, 'Primeiro login deve sinalizar acesso ao perfil.');
$csrf = $firstLogin->body['data']['csrf_token'];
$profileUpdate = $auth->handle('PUT', '/v1/profile', [], $origin, ['CIDADE' => 'Campinas', 'ENVIA_EMAIL' => 'N', 'role' => 'admin'], $csrf);
check($profileUpdate->status === 200 && $profileUpdate->body['data']['CIDADE'] === 'Campinas'
    && !array_key_exists('ENVIA_EMAIL', $profileUpdate->body['data'])
    && $profileUpdate->body['data']['role'] === 'user',
    'Perfil deve atualizar os dados sem expor a preferência removida ou alterar o papel.');
$secondLogin = $auth->handle('POST', '/v1/auth/login', [], $origin, $registration, $csrf);
check($secondLogin->status === 200 && $secondLogin->body['data']['first_login'] === false, 'Segundo login não deve repetir a sinalização.');

$csrf = $secondLogin->body['data']['csrf_token'];
$recorded = $auth->handle('POST', '/v1/visits', [], $origin, ['slug' => 'EspéciAlidade-Teste'], $csrf);
check($recorded->status === 200 && $recorded->body['data']['counted'] === true, 'Visita pública deve ser contada.');
$duplicate = $auth->handle('POST', '/v1/visits', [], $origin, ['slug' => 'EspéciAlidade-Teste'], $csrf);
check($duplicate->status === 200 && $duplicate->body['data']['counted'] === false, 'Visita repetida na sessão deve ser ignorada.');

$db->prepare('INSERT INTO page_visits (page_id, visited_at) VALUES (?, ?)')->execute([$articleId, time() - 86401]);
$db->prepare('INSERT INTO page_images (page_id, image_id, position, is_template) VALUES (?, ?, 1, 0)')->execute([$articleId, $imageId]);
$home = $auth->handle('GET', '/v1/home', [], $origin)->body['data'];
check((int) $home['top_24h'][0]['views'] === 1 && (int) $home['top_week'][0]['views'] === 2, 'Visita antiga só deve contar no ranking semanal.');
check(str_contains($home['top_24h'][0]['image'] ?? '', '/media/articles/'), 'O card deve receber a URL da imagem vinculada.');
$article = $auth->handle('GET', '/v1/pages/EspéciAlidade-Teste', [])->body['data'];
check($article['image'] === $home['top_24h'][0]['image'], 'O artigo e a home devem usar a mesma imagem.');
$export = $auth->handle('GET', '/v1/pages', ['limit' => 1])->body['data'];
check($export[0]['image'] === $article['image'], 'O build estático deve receber a imagem do artigo.');
$db->prepare('UPDATE images SET access_level_id = 5 WHERE id = ?')->execute([$imageId]);
$home = $auth->handle('GET', '/v1/home', [], $origin)->body['data'];
check($home['top_24h'][0]['image'] === null, 'O card público deve ocultar imagens restritas.');

$db->prepare('UPDATE pages SET is_searchable = 0 WHERE id <> ?')->execute([$articleId]);
$insert = $db->prepare("INSERT INTO pages (identifier, slug, title, kind, source, is_searchable, view_count)
    VALUES (?, ?, ?, 'article', ?, ?, 100)");
foreach ([['Sem-Conteudo', " \n\t ", 1], ['Fora-Da-Busca', 'Texto de teste', 0]] as [$title, $source, $searchable]) {
    $identifier = strtolower($title);
    $insert->execute([$identifier, $title, $title, $source, $searchable]);
    $db->prepare('INSERT INTO page_visits (page_id, visited_at) VALUES (?, ?)')->execute([$db->lastInsertId(), time()]);
}
$home = $auth->handle('GET', '/v1/home', [], $origin)->body['data'];
foreach (['random', 'recent', 'popular', 'top_24h', 'top_week', 'top_month'] as $section) {
    check(array_column($home[$section], 'id') === [(string) $articleId],
        "O bloco {$section} deve exibir apenas artigos buscáveis com conteúdo.");
}

$csrf = $secondLogin->body['data']['csrf_token'];
$originPage = $auth->handle('PUT', '/v1/pages/Origem-Dos-Links', [], $origin, [
    'title' => 'Origem dos links', 'source' => '[[Destino Ausente#Seção|Sugestão]] [[Déstino-ausente|Outro texto]]',
    'base_version' => '',
], $csrf);
check($originPage->status === 200, 'Página de origem deveria ser salva.');
check((int) $db->query("SELECT COUNT(*) FROM page_missing_links WHERE href = '/destino-ausente'")->fetchColumn() === 2,
    'Cada ocorrência deve manter sua posição e o mesmo destino normalizado.');
$home = $auth->handle('GET', '/v1/home', [], $origin)->body['data'];
check(array_count_values(array_column($home['missing'], 'slug'))['destino-ausente'] === 1, 'A home deve deduplicar por destino.');
$destination = $auth->handle('PUT', '/v1/pages/Destino-Ausente', [], $origin, [
    'title' => 'Destino Ausente', 'source' => 'Conteúdo novo', 'base_version' => '',
], $csrf);
check($destination->status === 200, 'Destino deveria ser criado.');
check((int) $db->query("SELECT COUNT(*) FROM page_missing_links WHERE href = '/destino-ausente'")->fetchColumn() === 0,
    'A criação do destino deve remover os vínculos pendentes.');
check((int) $db->query("SELECT COUNT(*) FROM page_links l JOIN pages p ON p.id = l.target_page_id WHERE p.identifier = 'destino-ausente'")->fetchColumn() === 2,
    'Os vínculos pendentes devem migrar para page_links.');

$adminRoute = '/v1/admin/pages';
$missingPagesRoute = '/v1/admin/non-existent-pages';
check($auth->handle('GET', $missingPagesRoute, [], $origin)->status === 403,
    'O catálogo administrativo de páginas inexistentes exige acesso de administrador.');
$destinationId = (int) $db->query("SELECT id FROM pages WHERE identifier = 'destino-ausente'")->fetchColumn();
check($auth->handle('GET', $adminRoute, [], $origin)->status === 403, 'Admin pages must reject non-admin accounts.');
check($auth->handle('GET', $statisticsRoute, [], $origin)->status === 403,
    'Contas comuns não podem consultar os contadores.');
$db->prepare("UPDATE users SET role = 'admin' WHERE id = ?")->execute([$secondLogin->body['data']['user']['ID']]);
$adminStatistics = $auth->handle('GET', $statisticsRoute, [], $origin);
check($adminStatistics->status === 200 && $adminStatistics->body['data'] === $normalized->statistics(),
    'Administradores devem receber os contadores.');
$adminPages = $auth->handle('GET', $adminRoute, ['q' => 'Destino Ausente', 'content' => 'yes'], $origin);
check($adminPages->status === 200 && (int) $adminPages->body['data']['items'][0]['characters'] === 13,
    'Administrative page search must count Unicode characters.');
$emptyPages = $auth->handle('GET', $adminRoute, ['q' => 'Sem-Conteudo', 'content' => 'no'], $origin);
check($emptyPages->status === 200 && $emptyPages->body['data']['total'] === 1, 'Whitespace-only pages must be empty.');
check($auth->handle('POST', $adminRoute, [], $origin, ['id' => $destinationId], 'invalid')->status === 403,
    'Hard deletion must require CSRF.');
check($auth->handle('POST', $adminRoute, [], $origin, ['id' => $destinationId], $csrf)->status === 200,
    'An administrator must be able to delete the page and its history.');
check((int) $db->query("SELECT COUNT(*) FROM pages WHERE id = $destinationId")->fetchColumn() === 0
    && (int) $db->query("SELECT COUNT(*) FROM page_revisions WHERE page_id = $destinationId")->fetchColumn() === 0,
    'Hard deletion must remove the page and its revisions.');
check((int) $db->query("SELECT COUNT(*) FROM page_missing_links WHERE href = '/destino-ausente'")->fetchColumn() === 2,
    'Links from surviving pages must retain their missing destination.');
$db->exec("INSERT INTO page_missing_links (page_id, href, position, link_text)
    SELECT id, '/destino-ausente-secundario', 3, 'Destino ausente secundário'
    FROM pages WHERE identifier = 'origem-dos-links'");
foreach (['desc' => [2, 1], 'asc' => [1, 2]] as $order => $counts) {
    $missingPages = $auth->handle('GET', $missingPagesRoute, ['q' => 'destino-ausente', 'order' => $order], $origin);
    check($missingPages->status === 200 && $missingPages->body['data']['total'] === 2
        && array_map('intval', array_column($missingPages->body['data']['items'], 'reference_count')) === $counts,
        'O catálogo administrativo deve agrupar e ordenar as ocorrências por destino.');
}


foreach (['asc' => ['/destino-ausente-secundario', '/destino-ausente'],
    'desc' => ['/destino-ausente', '/destino-ausente-secundario']] as $order => $ids) {
    $missingPages = $auth->handle('GET', $missingPagesRoute,
        ['q' => 'destino-ausente', 'sort' => 'title', 'order' => $order], $origin);
    check($missingPages->status === 200 && array_column($missingPages->body['data']['items'], 'id') === $ids,
        'O catálogo administrativo deve ordenar os destinos pelo nome nos dois sentidos.');
}

$group = $auth->handle('POST', '/v1/admin/disambiguations', [], $origin, [
    'name' => 'Líder', 'terms' => ['Especialidade', 'especialidáde', 'LD1'],
], $csrf);
check($group->status === 200 && $group->body['data']['terms'] === ['Especialidade', 'LD1'],
    'O cadastro deve normalizar termos duplicados.');
$groupRoute = '/v1/disambiguations/lider';
$publicGroup = $auth->handle('GET', $groupRoute, [], $origin);
check($publicGroup->status === 200 && in_array('EspéciAlidade-Teste', array_column($publicGroup->body['data']['pages'], 'slug'), true),
    'A página pública deve listar títulos com correspondência sem distinguir acento ou caixa.');
$aliasGroup = $auth->handle('GET', '/v1/disambiguations/ld1', [], $origin);
check($aliasGroup->status === 200 && $aliasGroup->body['data'] === $publicGroup->body['data'],
    'Um termo cadastrado deve resolver a mesma desambiguação que o nome.');
check($auth->handle('GET', '/v1/disambiguations/LD1-Outro', [], $origin)->status === 404,
    'A busca por termo para a rota deve exigir correspondência completa.');
check($auth->handle('GET', '/v1/pages/Especialidade-Teste', [], $origin)->body['data']['disambiguations'][0]['name'] === 'Líder',
    'O artigo deve expor o grupo para a nota abaixo do título.');
$updatedGroup = $auth->handle('POST', '/v1/admin/disambiguations', [], $origin, [
    'id' => $group->body['data']['id'], 'name' => 'Líder', 'terms' => ['LD1'],
], $csrf);
check($updatedGroup->status === 200 && $auth->handle('GET', $groupRoute, [], $origin)->body['data']['pages'] === [],
    'Editar os termos deve remover os vínculos antigos.');
foreach (['Emblema LD1' => 'Emblema-LD1', 'Emblema LD10' => 'Emblema-LD10'] as $title => $slug) {
    check($auth->handle('PUT', '/v1/pages/' . $slug, [], $origin, [
        'title' => $title, 'source' => 'Conteúdo', 'base_version' => '',
    ], $csrf)->status === 200, 'O artigo deve ser criado.');
}
check(array_column($auth->handle('GET', $groupRoute, [], $origin)->body['data']['pages'], 'slug') === ['Emblema-LD1'],
    'Artigos novos devem entrar automaticamente por palavra inteira. LD10 não corresponde a LD1.');

// A soft-deleted article can still have a junction row from before its content was cleared.
$db->prepare('UPDATE pages SET source = ? WHERE slug = ?')->execute([" \t\r\n", 'Emblema-LD1']);
check($auth->handle('GET', $groupRoute, [], $origin)->body['data']['pages'] === [],
    'Desambiguação deve ocultar um artigo sem conteúdo mesmo com vínculo antigo.');
check($auth->handle('GET', '/v1/pages/Emblema-LD1', [], $origin)->body['data']['disambiguations'] === [],
    'Artigo sem conteúdo não deve exibir a nota de desambiguação.');
$auth->handle('POST', '/v1/admin/disambiguations', [], $origin, [
    'id' => $group->body['data']['id'], 'name' => 'Líder', 'terms' => ['LD1'],
], $csrf);
check((int) $db->query('SELECT COUNT(*) FROM disambiguation_pages')->fetchColumn() === 0,
    'Recalcular os vínculos não deve incluir artigos sem conteúdo.');

$redirectPath = '/v1/pages/Origem-Redirecionamento';
$redirectBody = ['title' => 'Origem Redirecionamento', 'source' => 'Texto da origem', 'base_version' => ''];
$redirectCreated = $auth->handle('PUT', $redirectPath, [], $origin, $redirectBody, $csrf);
check($redirectCreated->status === 200, 'A origem deve poder ser criada.');
$redirectBody['base_version'] = $redirectCreated->body['data']['base_version'];
$redirectSaved = $auth->handle('PUT', $redirectPath, [], $origin, $redirectBody + ['redirect_slug' => 'Especialidade-Teste'], $csrf);
check($redirectSaved->status === 200 && $redirectSaved->body['data']['revision'] === 2,
    'Mudar apenas o destino deve criar uma revisão.');
$redirectInfo = $auth->handle('GET', $redirectPath, [], $origin)->body['data'];
check($redirectInfo['redirect_slug'] === 'EspéciAlidade-Teste' && $redirectInfo['redirect_title'] === 'EspéciAlidade Teste',
    'O artigo deve expor slug e título canônicos do destino.');
$redirectList = $auth->handle('GET', '/v1/catalog', ['type' => 'redirecionamentos'], $origin);
$listedRedirects = array_column($redirectList->body['data']['items'], null, 'slug');
check($redirectList->status === 200
    && $listedRedirects['Origem-Redirecionamento']['destination'] === 'EspéciAlidade-Teste'
    && $listedRedirects['Origem-Redirecionamento']['destination_title'] === 'EspéciAlidade Teste',
    'A lista pública deve incluir a origem e o destino com o título canônico.');
$redirectSearch = $auth->handle('GET', '/v1/search', ['q' => 'Origem Redirecionamento'], $origin);
$redirectHit = $redirectSearch->body['data']['items'][0];
$destinationText = $db->query("SELECT LEFT(plain_text, 240) FROM pages WHERE identifier = 'especialidade-teste'")->fetchColumn();
check($redirectHit['slug'] === 'Origem-Redirecionamento' && $redirectHit['redirect_slug'] === 'EspéciAlidade-Teste'
    && $redirectHit['redirect_title'] === 'EspéciAlidade Teste' && $redirectHit['description'] === $destinationText,
    'A busca pelo título da origem deve retornar os dados do destino.');
$db->beginTransaction();
try {
    $db->exec("UPDATE pages SET is_searchable = 0 WHERE identifier NOT IN ('origem-redirecionamento', 'especialidade-teste')");
    $randomPages = $auth->handle('GET', '/v1/home', [], $origin)->body['data']['random'];
    check(array_column($randomPages, 'slug') === ['EspéciAlidade-Teste'],
        'A seleção aleatória deve excluir origens de redirecionamento mesmo quando têm conteúdo.');
} finally {
    $db->rollBack();
}
$redirectBody['base_version'] = $redirectSaved->body['data']['base_version'];
check($auth->handle('PUT', $redirectPath, [], $origin, $redirectBody + ['redirect_slug' => 'Origem-Redirecionamento'], $csrf)->status === 422,
    'Um redirecionamento para a própria página deve ser bloqueado.');
$redirectCleared = $auth->handle('PUT', $redirectPath, [], $origin, $redirectBody + ['redirect_slug' => null], $csrf);
check($redirectCleared->status === 200 && $auth->handle('GET', $redirectPath, [], $origin)->body['data']['redirect_slug'] === null,
    'Limpar o destino deve exibir novamente a página original.');
$redirectRestored = $auth->handle('POST', $redirectPath . '/restore', [], $origin, [
    'revision' => 2, 'base_version' => $redirectCleared->body['data']['base_version'],
], $csrf);
check($redirectRestored->status === 200
    && $auth->handle('GET', $redirectPath . '/editor', [], $origin)->body['data']['redirect_slug'] === 'EspéciAlidade-Teste',
    'Restaurar a revisão deve recuperar o redirecionamento pelo ID do destino.');

$categoryPage = '/v1/pages/Editor-De-Categorias';
$initial = $auth->handle('PUT', $categoryPage, [], $origin, [
    'title' => 'Editor de categorias',
    'source' => 'Texto',
    'categories' => ['Categoria Histórica'],
    'base_version' => '',
], $csrf);
check($initial->status === 200, 'O editor em Markdown deve salvar categorias estruturadas.');
$editor = $auth->handle('GET', $categoryPage . '/editor', [], $origin)->body['data'];
check($editor['source'] === 'Texto' && array_column($editor['categories'], 'title') === ['Categoria Histórica'],
    'O editor deve retornar o texto e as categorias estruturadas.');
check(in_array('Categoria Histórica', array_column($editor['category_options'], 'title'), true),
    'O editor deve sugerir categorias existentes.');
$categorized = $auth->handle('PUT', $categoryPage, [], $origin, [
    'title' => $editor['title'], 'source' => $editor['source'],
    'categories' => ['Categoria Nova', 'Categória-Nova'], 'base_version' => $editor['base_version'],
], $csrf);
check($categorized->status === 200, 'O editor deve permitir criar categorias e deduplicar suas variantes.');
$updated = $auth->handle('GET', $categoryPage . '/editor', [], $origin)->body['data'];
check(array_column($updated['categories'], 'title') === ['Categoria Nova'], 'Categoria nova não foi vinculada.');
$rebuilt = $auth->handle('POST', $categoryPage . '/rebuild', [], $origin, [], $csrf);
check($rebuilt->status === 200, 'Reprocessamento de artigo com vínculo independente falhou.');
$updated = $auth->handle('GET', $categoryPage . '/editor', [], $origin)->body['data'];
check(array_column($updated['categories'], 'title') === ['Categoria Nova'], 'Rebuild apagou categorias editadas.');
$cleared = $auth->handle('PUT', $categoryPage, [], $origin, [
    'title' => $updated['title'], 'source' => $updated['source'],
    'categories' => [], 'base_version' => $updated['base_version'],
], $csrf);
check($cleared->status === 200 && $cleared->body['data']['revision'] === $categorized->body['data']['revision'] + 1,
    'Alterar somente categorias deve criar uma revisão.');
$restored = $auth->handle('POST', $categoryPage . '/restore', [], $origin, [
    'revision' => $categorized->body['data']['revision'], 'base_version' => $cleared->body['data']['base_version'],
], $csrf);
check($restored->status === 200, 'Restauração da revisão com categorias falhou.');
$updated = $auth->handle('GET', $categoryPage . '/editor', [], $origin)->body['data'];
check(array_column($updated['categories'], 'title') === ['Categoria Nova'], 'A restauração deve recuperar as categorias da revisão.');
$omitted = $auth->handle('PUT', $categoryPage, [], $origin, [
    'title' => $updated['title'], 'source' => 'Texto atualizado', 'format' => $updated['format'],
    'base_version' => $updated['base_version'],
], $csrf);
check($omitted->status === 200, 'Salvar apenas o texto deve continuar funcionando.');
$updated = $auth->handle('GET', $categoryPage . '/editor', [], $origin)->body['data'];
check(array_column($updated['categories'], 'title') === ['Categoria Nova'],
    'Omitir categorias deve preservar os vínculos já gravados.');

$categoryHistory = $auth->handle('GET', $categoryPage . '/history', [], $origin)->body['data']['revisions'];
$byRevision = array_column($categoryHistory, null, 'id');
check($byRevision[$categorized->body['data']['revision']]['categories'] === [
    ['key' => 'categoria-nova', 'title' => 'Categoria Nova'],
], 'O histórico deve mostrar as categorias da revisão, mesmo após alterações.');
check($byRevision[$cleared->body['data']['revision']]['categories'] === [],
    'O histórico deve preservar uma lista de categorias vazia.');
$templatePage = '/v1/pages/Modelo-Estruturado';
$personTemplate = ['template' => 'person', 'meta' => ['display_name' => 'Pessoa de Teste',
    'birth_date' => '1827-11-26', 'death_date' => '1915-07-16', 'achievements' => ['Feito antigo'],
    'positions' => [['title' => 'Cargo A', 'start_date' => '2001', 'end_date' => '2003'],
        ['title' => 'Cargo B da [[EspéciAlidade Teste]] e [[Entidade ausente|Entidade]]', 'start_date' => '2015-01', 'predecessor' => 'Antecessor ainda sem página']]]];
$honorTemplate = ['template' => 'adventurer_honor', 'meta' => ['area_code' => 'AM', 'code' => 15, 'icon' => 'Sample', 'is_obsolete' => true]];
$models = [$personTemplate, $honorTemplate];
$draft = ['source' => 'Texto sem marcações', 'templates' => $models];
$previewed = $auth->handle('POST', $templatePage . '/preview', [], $origin, $draft, $csrf);
check($previewed->status === 200 && str_contains($previewed->body['data']['html'], 'Cargo B')
    && str_contains($previewed->body['data']['html'], '<a href="https://example.test/' . rawurlencode('EspéciAlidade-Teste') . '/">EspéciAlidade Teste</a>')
    && str_contains($previewed->body['data']['html'], '<a class="link_nok text-danger" href="https://example.test/Entidade-ausente/">Entidade</a>')
    && str_contains($previewed->body['data']['html'], '26 de novembro de 1827')
    && str_contains($previewed->body['data']['html'], '16 de julho de 1915')
    && str_contains($previewed->body['data']['html'], 'Janeiro de 2015 – atual</dd>')
    && str_contains($previewed->body['data']['html'], 'class="link_nok text-danger"')
    && !str_contains($previewed->body['data']['html'], 'Pessoa de Teste')
    && !str_contains($previewed->body['data']['html'], 'Feito antigo')
    && str_contains($previewed->body['data']['html'], '2001 a 2003'), 'A prévia deve renderizar todos os cargos.');
$db->exec("INSERT INTO images (identifier, slug, title, meta, file_id, access_level_id, created_at)
    VALUES ('modelo-estruturado', 'Modelo-Estruturado', 'Modelo Estruturado', '{}', 1, 1, '2020-01-01')");
foreach ([$templatePage => true, '/v1/pages/Pessoa-Sem-Foto' => false] as $address => $hasPhoto) {
    $payload = [
        'source' => 'Prévia da biografia', 'format' => 'markdown',
        'templates' => [['template' => 'person', 'meta' => ['photo' => 'Sample']]],
    ];
    $imagePreview = $auth->handle('POST', $address . '/preview', [], $origin, $payload, $csrf);
    $html = $imagePreview->body['data']['html'] ?? '';
    check($imagePreview->status === 200
        && str_contains($html, $hasPhoto ? '/i/Modelo-Estruturado' : 'img_nao_encontrada.svg')
        && str_contains($html, 'width:100%;max-width:100%;height:auto')
        && !str_contains($html, '/i/Sample'),
        'A prévia deve usar uma foto com o nome da página ou exibir a imagem padrão.');
}
$created = $auth->handle('PUT', $templatePage, [], $origin, $draft + ['title' => 'Modelo Estruturado', 'base_version' => ''], $csrf);
check($created->status === 200, 'A página deve aceitar templates de tipos diferentes.');
$article = $auth->handle('GET', $templatePage, [], $origin)->body['data'];
check(str_contains($article['html'], '015') && str_contains($article['html'], 'Descontinuada')
    && str_contains($article['html'], 'realidade dos aventureiros de nossa')
    && strpos($article['html'], 'Descontinuada') < strpos($article['html'], 'templ_especialidade_avt')
    && str_contains($article['html'], 'Cargo A') && str_contains($article['html'], '/Entidade-ausente/'), 'Os templates devem ser publicados com o artigo.');
$templateEditor = $auth->handle('GET', $templatePage . '/editor', [], $origin)->body['data'];
check($templateEditor['source'] === $draft['source']
    && array_column($templateEditor['templates'], 'template') === ['adventurer_honor', 'person']
    && array_column($templateEditor['templates'][1]['meta']['positions'], 'title') === ['Cargo B da [[EspéciAlidade Teste]] e [[Entidade ausente|Entidade]]', 'Cargo A'],
    'O editor deve receber o texto original e os templates na ordem definida.');
$duplicate = $auth->handle('PUT', $templatePage, [], $origin,
    ['title' => 'Modelo Estruturado', 'source' => $draft['source'], 'base_version' => $templateEditor['base_version'],
        'templates' => [$honorTemplate, $honorTemplate]], $csrf);
check($duplicate->status === 422, 'A API deve rejeitar dois cards do mesmo tipo.');
$removed = $auth->handle('PUT', $templatePage, [], $origin, [
    'title' => 'Modelo Estruturado', 'source' => $draft['source'], 'templates' => [],
    'base_version' => $templateEditor['base_version'],
], $csrf);
check($removed->status === 200 && $removed->body['data']['revision'] === 2, 'Remover somente os templates deve gerar revisão.');
$templateHistory = $auth->handle('GET', $templatePage . '/history', [], $origin)->body['data']['revisions'];
check(count($templateHistory[1]['templates']) === 2 && $templateHistory[0]['templates'] === [], 'O histórico deve manter snapshots dos templates.');
$templateRestore = $auth->handle('POST', $templatePage . '/restore', [], $origin, [
    'revision' => 1, 'base_version' => $removed->body['data']['base_version'],
], $csrf);
check($templateRestore->status === 200
    && count($auth->handle('GET', $templatePage . '/editor', [], $origin)->body['data']['templates']) === 2,
    'A restauração deve recuperar todos os cards.');

$pathfinder = ['template' => 'pathfinder_honor', 'meta' => [
    'area_code' => 'AA', 'code' => '015', 'level' => '2', 'year' => '2026', 'icon' => 'Sample',
    'is_obsolete' => true, 'color_scheme' => 'HM',
]];
$pathfinderPreview = $auth->handle('POST', $templatePage . '/preview', [], $origin,
    ['source' => '', 'format' => 'markdown', 'templates' => [$pathfinder]], $csrf);
$html = $pathfinderPreview->body['data']['html'] ?? '';
check($pathfinderPreview->status === 200 && str_contains($html, '015')
    && str_contains($html, '#3C2415') && !str_contains($html, '#1E90FF')
    && strpos($html, 'Descontinuada') !== false
    && strpos($html, 'Descontinuada') < strpos($html, 'templ_especialidade_dbv'),
    'Desbravadores deve preservar os zeros, usar as cores da área e mostrar o aviso primeiro.');
foreach (['area_code' => 'ZZ', 'code' => 'AB', 'level' => '4', 'year' => '26'] as $field => $invalid) {
    $bad = $pathfinder;
    $bad['meta'][$field] = $invalid;
    check($auth->handle('POST', $templatePage . '/preview', [], $origin,
        ['source' => '', 'format' => 'markdown', 'templates' => [$bad]], $csrf)->status === 422,
        "Desbravadores deve rejeitar um valor inválido para $field.");
}

$master = ['template' => 'pathfinder_honor', 'meta' => [
    'area_code' => 'AM', 'code' => 5, 'icon' => 'Sample', 'year' => 2026, 'master' => true,
]];
$masterPreview = $auth->handle('POST', $templatePage . '/preview', [], $origin,
    ['source' => '', 'format' => 'markdown', 'templates' => [$master]], $csrf);
$masterHtml = $masterPreview->body['data']['html'] ?? '';
check($masterPreview->status === 200 && str_contains($masterHtml, 'ME-005')
    && str_contains($masterHtml, '#101F5B'), 'Mestrado deve usar ME e a paleta da área selecionada.');
foreach ([0, 1000] as $invalidCode) {
    $bad = $master;
    $bad['meta']['code'] = $invalidCode;
    check($auth->handle('POST', $templatePage . '/preview', [], $origin,
        ['source' => '', 'format' => 'markdown', 'templates' => [$bad]], $csrf)->status === 422, 'O código deve ficar entre 1 e 999.');
}

foreach (['area_code' => 'ZZ', 'code' => 0] as $field => $invalid) {
    $bad = $honorTemplate;
    $bad['meta'][$field] = $invalid;
    check($auth->handle('POST', $templatePage . '/preview', [], $origin,
        ['source' => '', 'format' => 'markdown', 'templates' => [$bad]], $csrf)->status === 422,
        "Aventureiros deve rejeitar um valor inválido para $field.");
}

foreach (['pathfinder_honor', 'adventurer_honor'] as $kind) {
    $meta = ['area_code' => 'AM', 'icon' => 'Sample', 'color_scheme' => 'AR'];
    $preview = $auth->handle('POST', $templatePage . '/preview', [], $origin,
        ['source' => '', 'format' => 'markdown', 'templates' => [['template' => $kind, 'meta' => $meta]]], $csrf);
    $html = $preview->body['data']['html'] ?? '';
    check($preview->status === 200 && substr_count($html, '<td>-</td>') === ($kind === 'pathfinder_honor' ? 4 : 2),
        'Campos opcionais vazios devem aparecer com hífen.');
    $withoutIcon = array_replace($meta, ['icon' => '']);
    $preview = $auth->handle('POST', $templatePage . '/preview', [], $origin,
        ['source' => '', 'format' => 'markdown', 'templates' => [['template' => $kind, 'meta' => $withoutIcon]]], $csrf);
    $html = $preview->body['data']['html'] ?? '';
    check($preview->status === 200 && str_contains($html, 'templ_especialidade_')
        && substr_count($html, '<img ') === 1, 'Uma especialidade sem ícone deve mostrar apenas o emblema do clube.');

    foreach ([false, true] as $obsolete) {
        $withoutArea = array_replace($meta, ['area_code' => '', 'icon' => '', 'is_obsolete' => $obsolete]);
        if ($kind === 'pathfinder_honor') $withoutArea['master'] = true;
        $preview = $auth->handle('POST', $templatePage . '/preview', [], $origin,
            ['source' => '', 'format' => 'markdown', 'templates' => [['template' => $kind, 'meta' => $withoutArea]]], $csrf);
        $html = $preview->body['data']['html'] ?? '';
        check($preview->status === 200 && !str_contains($html, 'templ_especialidade_')
            && str_contains($html, 'Especialidade Descontinuada') === $obsolete,
            'Sem área, a ficha deve omitir o cabeçalho e mostrar apenas o aviso quando obsoleta.');
    }
}

$pilotPath = '/v1/pages/Piloto-Markdown';
$pilotSource = "1. Primeiro\n2. Segundo\n   a. Subitem";
check($auth->handle('PUT', $pilotPath, [], $origin, [
    'source' => $pilotSource, 'title' => 'Piloto Markdown', 'base_version' => '',
], $csrf)->status === 200, 'Deve criar o artigo para testar a atualização do HTML.');
$revision = $auth->handle('GET', $pilotPath . '/history', [], $origin)->body['data']['revisions'][0];
check(!isset($revision['format']) && $revision['source'] === $pilotSource,
    'O histórico deve armazenar a fonte em Markdown.');

$onDemand = MDAWiki\NormalizedPageRepository::forPublicRequests(new MDAWiki\Database($db), $authConfig);
$pilotId = (int) $db->query("SELECT id FROM pages WHERE slug = 'Piloto-Markdown'")->fetchColumn();
$revisionCount = "SELECT COUNT(*) FROM page_revisions WHERE page_id = $pilotId";
$beforeRefresh = $db->query($revisionCount)->fetchColumn();
foreach ([null, '2000-01-01 00:00:00'] as $staleAt) {
    $db->prepare('UPDATE pages SET rebuilt_at = ?, rendered_html = ? WHERE id = ?')
        ->execute([$staleAt, '<p>HTML antigo</p>', $pilotId]);
    $fresh = $onDemand->find('Piloto-Markdown');
    check(str_contains($fresh['html'], 'Primeiro') && !str_contains($fresh['html'], 'HTML antigo'),
        'Uma leitura deve responder com o HTML atualizado se o rebuild estiver ausente ou antigo.');
    check($db->query("SELECT rebuilt_at FROM pages WHERE id = $pilotId")->fetchColumn() > '2000-01-01 00:00:00',
        'O reprocessamento deve gravar rebuilt_at.');
}
$db->prepare('UPDATE pages SET rendered_html = ? WHERE id = ?')->execute(['<p>HTML recente</p>', $pilotId]);
check(str_contains($onDemand->find('Piloto-Markdown')['html'], 'HTML recente')
    && $db->query($revisionCount)->fetchColumn() === $beforeRefresh,
    'Um rebuild recente deve ser reaproveitado e a leitura não deve criar revisão.');

$oldRenamePath = '/v1/pages/Artigo-Para-Renomear';
$renameDraft = ['title' => 'Artigo Para Renomear', 'source' => 'Texto que acompanha a página.', 'base_version' => ''];
$originalRename = $auth->handle('PUT', $oldRenamePath, [], $origin, $renameDraft, $csrf);
check($originalRename->status === 200, 'Criar página para o teste de renomeação.');
$originalId = $db->query("SELECT id FROM pages WHERE identifier = 'artigo-para-renomear'")->fetchColumn();
$sameAddress = $auth->handle('PUT', $oldRenamePath, [], $origin, array_replace($renameDraft, [
    'title' => 'Artígo-para-renomear', 'base_version' => $originalRename->body['data']['base_version'],
]), $csrf);
check($sameAddress->status === 200 && $sameAddress->body['data']['slug'] === 'Artigo-Para-Renomear',
    'Alterar apenas o título deve manter o endereço.');
$renameBody = array_replace($renameDraft, [
    'title' => 'Artigo Renomeado Téste', 'base_version' => $sameAddress->body['data']['base_version'],
]);
$invalidRename = $auth->handle('PUT', $oldRenamePath, [], $origin, array_replace($renameBody, ['source' => null]), $csrf);
$newRenamePath = '/v1/pages/' . rawurlencode('Artigo-Renomeado-Téste');
check($invalidRename->status === 422 && $auth->handle('GET', $newRenamePath, [], $origin)->status === 404
    && empty($auth->handle('GET', $oldRenamePath, [], $origin)->body['data']['redirect_slug']),
    'Falha na gravação deve reverter a mudança de endereço.');
$renamed = $auth->handle('PUT', $oldRenamePath, [], $origin, $renameBody, $csrf);
check($renamed->status === 200 && $renamed->body['data']['slug'] === 'Artigo-Renomeado-Téste',
    'Salvar deve abrir a página no endereço novo.');
check($db->query("SELECT id FROM pages WHERE identifier = 'artigo-renomeado-teste'")->fetchColumn() === $originalId
    && $auth->handle('GET', $oldRenamePath, [], $origin)->status === 404
    && count($auth->handle('GET', $newRenamePath . '/history', [], $origin)->body['data']['revisions']) === 3,
    'O endereço anterior deve ficar livre, e a página deve manter o ID e as revisões.');
$restoredRename = $auth->handle('POST', $newRenamePath . '/restore', [], $origin, [
    'revision' => 1, 'base_version' => $renamed->body['data']['base_version'],
], $csrf);
check($restoredRename->status === 200 && $restoredRename->body['data']['slug'] === 'Artigo-Renomeado-Téste',
    'Restaurar uma revisão anterior deve preservar o endereço atual.');

$renamedBack = $auth->handle('PUT', $newRenamePath, [], $origin, array_replace($renameDraft, [
    'base_version' => $restoredRename->body['data']['base_version'],
]), $csrf);
check($renamedBack->status === 200 && $renamedBack->body['data']['slug'] === 'Artigo-Para-Renomear'
    && $db->query("SELECT id FROM pages WHERE identifier = 'artigo-para-renomear'")->fetchColumn() === $originalId
    && $auth->handle('GET', $newRenamePath, [], $origin)->status === 404,
    'Deve ser possível voltar ao nome anterior sem criar um redirecionamento.');

$unlinkHref = '/alvo-removivel';
$sourceA = '[Alvo](/alvo-removivel) e [**Outra legenda**](</Álvo-Removível/#seção> "título").'
    . "\n\n" . '`[Código](/alvo-removivel)` e [Externo](https://example.org/alvo-removivel).'
    . "\n\n> ```md\n> [Exemplo](/alvo-removivel)\n> ```";
$sourceB = '[Segunda página](/alvo-removivel/) e [Outro link](/outro-destino).';
foreach (['Origem-Remocao-A' => $sourceA, 'Origem-Remocao-B' => $sourceB] as $slug => $source) {
    check($auth->handle('PUT', '/v1/pages/' . $slug, [], $origin,
        ['title' => $slug, 'source' => $source, 'base_version' => ''], $csrf)->status === 200, 'Criar origens para a remoção.');
}
$bioPath = '/v1/pages/Biografia-Remocao';
$bioTitle = 'Diretor de [[Álvo Removível]] e [[Alvo-Removivel|Outra legenda]], em [[Outro destino]]';
check($auth->handle('PUT', $bioPath, [], $origin, [
    'title' => 'Biografia Remocao', 'source' => 'Texto da biografia.', 'base_version' => '',
    'templates' => [['template' => 'person', 'meta' => ['positions' => [
        ['title' => $bioTitle, 'start_date' => '2001', 'end_date' => '2003'],
    ]]]],
], $csrf)->status === 200, 'Criar biografia com referências nos cargos.');
check($auth->handle('POST', $missingPagesRoute, [], $origin, ['href' => $unlinkHref], 'invalid')->status === 403,
    'A remoção das referências deve exigir CSRF.');
$unlink = $auth->handle('POST', $missingPagesRoute, [], $origin, ['href' => $unlinkHref], $csrf);
check($unlink->status === 200 && $unlink->body['data']['updated_pages'] === 3, 'Remover referências das duas páginas e da biografia.');
$editorA = $auth->handle('GET', '/v1/pages/Origem-Remocao-A/editor', [], $origin)->body['data'];
$editorB = $auth->handle('GET', '/v1/pages/Origem-Remocao-B/editor', [], $origin)->body['data'];
check($editorA['source'] === substr_replace($sourceA, 'Alvo e **Outra legenda**.', 0, strpos($sourceA, "\n"))
    && $editorB['source'] === 'Segunda página e [Outro link](/outro-destino).',
    'Preservar os rótulos, a formatação, os exemplos de código e links para outros destinos.');
$bio = $auth->handle('GET', $bioPath . '/editor', [], $origin)->body['data'];
$bioHistory = $auth->handle('GET', $bioPath . '/history', [], $origin)->body['data']['revisions'];
$position = $bio['templates'][0]['meta']['positions'][0];
check($bio['source'] === 'Texto da biografia.' && $position['title'] === 'Diretor de Álvo Removível e Outra legenda, em [[Outro destino]]'
    && $position['start_date'] === '2001' && $position['end_date'] === '2003'
    && $bioHistory[1]['templates'][0]['meta']['positions'][0]['title'] === $bioTitle,
    'Remover os links dos cargos, preservando a legenda, os demais campos e a revisão anterior.');
$unlinkHistory = $auth->handle('GET', '/v1/pages/Origem-Remocao-A/history', [], $origin)->body['data']['revisions'];
check(count($unlinkHistory) === 2 && $unlinkHistory[1]['source'] === $sourceA,
    'Criar uma revisão e preservar o texto anterior no histórico.');
check((int) $db->query("SELECT COUNT(*) FROM page_missing_links WHERE href = '/alvo-removivel'")->fetchColumn() === 0,
    'A regeneração dos vínculos deve remover o endereço do índice.');

$unsupported = "[Referência][destino]\n\n[destino]: /alvo-com-referencia";
$ordinary = '[Link direto](/alvo-com-referencia)';
foreach (['Origem-Link-Direto' => $ordinary, 'Origem-Link-Referencia' => $unsupported] as $slug => $source) {
    check($auth->handle('PUT', '/v1/pages/' . $slug, [], $origin,
        ['title' => $slug, 'source' => $source, 'base_version' => ''], $csrf)->status === 200, 'Criar origens para testar reversão.');
}
$unsupportedResult = $auth->handle('POST', $missingPagesRoute, [], $origin, ['href' => '/alvo-com-referencia'], $csrf);
check($unsupportedResult->status === 422 && $unsupportedResult->body['error']['code'] === 'unsupported_links'
    && $auth->handle('GET', '/v1/pages/Origem-Link-Direto/editor', [], $origin)->body['data']['source'] === $ordinary,
    'Quando houver referências em outro formato, a operação deve reverter todas as edições.');

$groupId = $group->body['data']['id'];
$db->prepare('UPDATE disambiguations SET terms = ? WHERE id = ?')->execute(['["Especialidade","LD1"]', $groupId]);
$db->prepare("INSERT INTO disambiguation_pages (disambiguation_id, page_id)
    SELECT ?, id FROM pages WHERE slug = 'Emblema-LD1'")->execute([$groupId]);
check((int) $db->query('SELECT COUNT(*) FROM disambiguation_pages')->fetchColumn() > 0,
    'O grupo deve ter vínculos antes da exclusão.');
$removedGroup = $auth->handle('POST', '/v1/admin/disambiguations', [], $origin, [
    'action' => 'delete', 'id' => $groupId,
], $csrf, '192.0.2.14');
check($removedGroup->status === 200 && $removedGroup->body['data']['deleted'] === true
    && (int) $db->query('SELECT COUNT(*) FROM disambiguation_pages')->fetchColumn() === 0
    && $auth->handle('GET', $groupRoute, [], $origin)->status === 404
    && $auth->handle('GET', '/v1/disambiguations/LD1', [], $origin)->status === 404
    && $auth->handle('GET', '/v1/pages/Especialidade-Teste', [], $origin)->status === 200,
    'Excluir a desambiguação deve remover os vínculos e preservar os artigos.');

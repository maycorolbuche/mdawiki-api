<?php
declare(strict_types=1);

use MDAWiki\{Database, LegacyMarkdownConverter, MarkdownSyntax, WikiRenderer};

$config = require dirname(__DIR__) . '/config/bootstrap.php';
$config['normalized_editor'] = true;

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$db = new Database(new PDO('sqlite::memory:'));
$db->pdo->exec("CREATE TABLE pages (id INTEGER PRIMARY KEY, identifier TEXT, slug TEXT, source TEXT, source_format TEXT, is_searchable INT, kind TEXT);
    INSERT INTO pages VALUES (1, 'alvo', 'Alvo', 'Introdução.' || char(10) || '## À Pé Firme' || char(10) || 'Seção.', 'markdown', 1, 'article');
    CREATE TABLE page_templates (page_id INTEGER, template TEXT, meta TEXT);
    CREATE TABLE wiki_markup_rules (rule_key TEXT, name TEXT, source_pattern TEXT, html_pattern TEXT, handler TEXT, position INT, scope TEXT);");

$wiki = new WikiRenderer($db, $config);
$converter = new LegacyMarkdownConverter();
$converted = $converter->convert("==À Pé Firme==\r\n#Primeiro\r\n#Segundo\r\n#@Um\r\n#@Dois\r\n#Terceiro");
check($converted === "## À Pé Firme\n\n1. Primeiro\n2. Segundo\n   a. Um\n   b. Dois\n3. Terceiro\n", 'O de-para das listas mudou.');
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(str_contains($rendered['html'], '<ol type="a" start="1">') && str_contains($rendered['html'], '<li>Terceiro</li>'),
    'A lista alfabética deve ficar dentro do item numerado.');
check($rendered['headings'][0]['id'] === 'a_pe_firme', 'A âncora legada deve ser preservada.');
check(str_contains($wiki->renderMarkdown("1. Pai\n   a. Único", 'Teste')['html'], '<ol type="a"'),
    'Um único subitem alfabético deve ser reconhecido.');
check(str_contains($wiki->renderMarkdown("1. Pai\n   III. Único", 'Teste')['html'], '<ol type="I" start="3"'),
    'O valor inicial romano deve ser preservado.');
$converted = $converter->convert("Fim do requisito.\nSugestão de temas para estudo: \n#@Habitat \n#@Metamorfose\nObservações.");
check($converted === "Fim do requisito.\n\n- Sugestão de temas para estudo:\n  a. Habitat\n  b. Metamorfose\n\nObservações.\n",
    'O texto introdutório deve virar o item pai da lista alfabética órfã.');
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(preg_match('~<li>Sugestão de temas para estudo:\s*<ol type="a" start="1">\s*<li>Habitat</li>~u', $rendered['html']) === 1,
    'A lista alfabética órfã deve ser renderizada dentro do item introdutório.');
$converted = $converter->convert("1º parágrafo.\n#Provas\n#@Correr 600 metros\n{|\n|!!-\n|Idade\n|10\n|-\n|Feminino\n|2:48\n|}\n#[[@=2]]Próxima prova\n#Próximo requisito");
check(str_contains($converted, "   a. Correr 600 metros\n      | Idade | 10 |\n      | --- | --- |\n      | Feminino | 2:48 |\n   b. Próxima prova\n2. Próximo requisito"),
    'A tabela com separadores mistos deve ficar dentro do item e preservar a sequência da lista.');
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(preg_match('~<ol type="a" start="1">\s*<li>\s*Correr 600 metros\s*<table>~u', $rendered['html']) === 1,
    'Uma tabela dentro do item deve preservar os marcadores alfabéticos no HTML.');
$converted = $converter->convert("#Basquete\n#[[@=26]]Roubar a bola\n#@Faltas coletivas\n#@*Detalhe\n#@Armadilha ou trap");
check($converted === "1. Basquete\n   z. Roubar a bola\n   aa. Faltas coletivas\n       - Detalhe\n   ab. Armadilha ou trap\n",
    'A sequência alfabética deve passar de z para aa e preservar o recuo da sublista.');
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(preg_match('~<ol type="a" start="26">\s*<li>Roubar a bola</li>\s*<li>Faltas coletivas\s*<ul>\s*<li>Detalhe</li>~u', $rendered['html']) === 1,
    'A lista alfabética deve manter a posição inicial e a sublista dentro de aa.');
check(str_contains($wiki->renderMarkdown("aa. Faltas coletivas\nab. Armadilha", 'Teste')['html'], '<ol type="a" start="27">'),
    'Uma lista pode iniciar com um marcador de mais de uma letra.');
$converted = $converter->convert("#Demonstre o seguinte'''*''':\n#@Junto\n'''*''' Observação.");
check($converted === "1. Demonstre o seguinte\\*:\n   a. Junto\n\n\\* Observação.\n",
    'O asterisco em negrito deve permanecer literal no Markdown.');
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(str_contains($rendered['html'], 'seguinte*:')
    && str_contains($rendered['html'], '<p>* Observação.</p>'),
    'O asterisco da chamada e o da nota devem continuar visíveis.');
$converted = $converter->convert("#Cerimônias\n#@Investidura\nExplicar cada cerimônia\n##Qual o objetivo?\n##Quem dirige o programa?\n[[#=3]]Entrega de emblemas");
check(str_contains($converted, "- Explicar cada cerimônia\n  1. Qual o objetivo?\n  2. Quem dirige o programa?\n3. Entrega de emblemas"),
    'A introdução de uma sublista numérica órfã deve virar o item pai.');
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(preg_match('~<li>Explicar cada cerimônia\s*<ol>\s*<li>Qual o objetivo\?</li>~u', $rendered['html']) === 1,
    'As perguntas numeradas devem ser renderizadas dentro do item introdutório.');
$converted = $converter->convert("#Atividades:\n#@Dirigir o ministério\n#*Apresentar relatório\n#[[@2]]Executar os requisitos abaixo:\n#*%Primeiro\n#***Apresentação oral\n#**Entregar esboço\n#*[[%=2]]Segundo");
check($converted === "1. Atividades:\n   a. Dirigir o ministério\n   - Apresentar relatório\n   b. Executar os requisitos abaixo:\n      I. Primeiro\n         - Apresentação oral\n      - Entregar esboço\n      II. Segundo\n",
    'O contador sem sinal de igual e o recuo dos pais já abertos devem ser preservados.');
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(preg_match('~<ol type="a" start="2">\s*<li>Executar os requisitos abaixo:\s*<ol type="I" start="1">\s*<li>Primeiro\s*<ul>\s*<li>Apresentação oral</li>~u', $rendered['html']) === 1,
    'A lista romana deve ficar no item b e seus marcadores no item romano correspondente.');
$converted = $converter->convert("#Introdução\n#2. Resolver:\n#@(x + y{{Sup}}2{{/Sup}}){{Sup}}3{{/Sup}}\n#%a{{Sub}}1{{/Sub}}");
check(str_contains($converted, "2. 2\\. Resolver:"), 'A numeração no texto do item deve permanecer literal.');
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(str_contains($rendered['html'], '<li>2. Resolver:')
    && str_contains($rendered['html'], '(x + y<sup>2</sup>)<sup>3</sup>')
    && str_contains($rendered['html'], 'a<sub>1</sub>')
    && !str_contains($rendered['text'], '[2]') && str_contains($rendered['text'], '(x + y2)3'),
    'Expoentes e índices dentro de listas devem ser renderizados e indexados sem a marcação.');
$converted = $converter->convert("#Cumprir uma opção:\n#@Pesquisar uma cidade.\nDepois, descobrir o seguinte:\n#*#População\n#*#Comidas típicas\n#Próximo requisito");
check($converted === "1. Cumprir uma opção:\n   a. Pesquisar uma cidade.\n   - Depois, descobrir o seguinte:\n     1. População\n     2. Comidas típicas\n2. Próximo requisito\n",
    'A introdução de uma sublista de terceiro nível deve virar um item com marcador dentro do requisito.');
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(preg_match('~<ul>\s*<li>Depois, descobrir o seguinte:\s*<ol>\s*<li>População</li>~u', $rendered['html']) === 1,
    'Os itens numerados devem ficar dentro do marcador introdutório no HTML.');
$converted = $converter->convert(";Seção I Preparo físico\r\n:Descrição da seção.\r\n:'''Nota:''' Detalhe.");
check($converted === "**Seção I Preparo físico**\n\nDescrição da seção.\n\n**Nota:** Detalhe.\n",
    'Termos e descrições legadas em linhas separadas devem preservar o texto completo.');
$converted = $converter->convert("*Escolher opções:\n*@\n*@*Primeira opção\n*@*Alternativa\n*@Segunda opção\n*@\n*@*Terceira opção");
check(str_contains($converted, "  a.\n     - Primeira opção") && str_contains($converted, "  c.\n     - Terceira opção"),
    'Itens alfabéticos sem texto devem manter a posição e o recuo de seus subitens.');
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(preg_match('~<ol type="a" start="1">\s*<li>\s*<ul>\s*<li>Primeira opção</li>~u', $rendered['html']) === 1
    && !preg_match('/\b[ac]\./', $rendered['text']),
    'Itens alfabéticos vazios devem agrupar suas sublistas sem indexar os marcadores.');
$converted = $converter->convert("==Meu Deus==\n#Seu plano\n#@Criar um mural:\n#@*\n#@**A Criação\n#@*Ou outras histórias.");
check(str_contains($converted, "      - <!-- -->\n        - A Criação"),
    'O marcador vazio deve ser distinguido de um título Setext.');
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(array_column($rendered['headings'], 'id') === ['meu_deus']
    && preg_match('~<li>Criar um mural:\s*<ul>\s*<li>\s*<ul>\s*<li>A Criação</li>~u', $rendered['html']) === 1,
    'A lista deve permanecer aninhada sem criar um tópico extra.');
$converted = $converter->convert("*'''Joel:'''2:12-31");
check($converted === "- **Joel:** 2:12-31\n", 'O número após a pontuação em negrito precisa de um separador Markdown.');
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(str_contains($rendered['html'], '<strong>Joel:</strong> 2:12-31')
    && trim($rendered['text']) === 'Joel: 2:12-31',
    'A referência deve conservar o negrito e entrar no índice sem asteriscos.');
check($converter->convert('{{Imagem:Divisas de Classes|alinhamento=right|Divisas de Classes}}') ===
    "![Divisas de Classes](/i/Divisas-de-Classes){align=right}\n", 'O nome posicional repetido deve ser aceito.');
check($converter->convert('{{Imagem:Nome anterior|largura=100|Nome final}}') ===
    "![Nome final](/i/Nome-final){width=100}\n", 'O último nome posicional deve definir a imagem, como no legado.');
$db->pdo->exec("INSERT INTO pages VALUES (2, 'secoes', 'Seções', '## Desbravadores' || char(10) || 'Abertura.' || char(10) || '### Líder' || char(10) || 'Subseção.', 'markdown', 1, 'article')");
$converted = $converter->convert('{{Incluir:Seções#Desbravadores}}');
check($converted === "::incluir[/Seções#desbravadores]{subsecoes=nao}\n", 'A conversão deve manter o limite da seção legada.');
$included = $wiki->renderMarkdown($converted, 'Teste');
check(str_contains($included['html'], 'Abertura.') && !str_contains($included['html'], 'Subseção.')
    && str_contains($wiki->renderMarkdown('::incluir[/Seções#desbravadores]', 'Teste')['html'], 'Subseção.')
    && !str_contains($wiki->render('{{Incluir:Seções#Desbravadores}}', 'Teste')['html'], 'Subseção.'),
    'Inclusões legadas devem parar no primeiro subtítulo mesmo quando o destino já foi convertido.');
$converted = $converter->convert('*https://example.com/article?id=G9A8&amp;highlight=y#fn1');
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(trim($rendered['text']) === 'https://example.com/article?id=G9A8&highlight=y#fn1'
    && $rendered['external_links'][0]['url'] === 'https://example.com/article?id=G9A8&highlight=y#fn1',
    'O separador de parâmetros de uma URL legada deve ser decodificado antes do autolink.');
$converted = $converter->convert("{{Centro}}''Primeiro verso\nSegundo verso.''\n\n''Terceiro verso\nQuarto verso.''{{/Centro}}");
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(preg_match('~<em>Primeiro verso<br>\s*Segundo verso\.</em>~u', $rendered['html']) === 1
    && preg_match('~<em>Terceiro verso<br>\s*Quarto verso\.</em>~u', $rendered['html']) === 1
    && !str_contains($rendered['text'], "''"),
    'O itálico deve envolver cada estrofe e preservar a quebra entre versos.');
$converted = $converter->convert("{{Centro}}''Primeira linha\nFim da primeira estrofe.\n\nSegunda estrofe\nÚltima linha.''{{/Centro}}");
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(preg_match('~<p><em>Primeira linha<br>\s*Fim da primeira estrofe\.</em></p>\s*<p><em>Segunda estrofe<br>\s*Última linha\.</em></p>~u', $rendered['html']) === 1
    && !str_contains($rendered['text'], "''"),
    'A ênfase wiki que abrange duas estrofes deve ser reaberta no segundo parágrafo.');
$converted = $converter->convert("{|\n|!!-\n|{{Centro}}'''Parte I'''{{/Centro}}\n|!!-\n|Primeiro verso  \nSegundo verso.\n\nOutra estrofe.\n|}");
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(str_contains($rendered['html'], '<th><span class="d-block text-center"><strong>Parte I</strong></span></th>')
    && str_contains($rendered['html'], 'Primeiro verso <br> Segundo verso. <br><br> Outra estrofe.')
    && !str_contains($rendered['text'], 'alinhamento'),
    'O cabeçalho deve manter o alinhamento e a célula deve preservar as quebras dos versos.');
$converted = $converter->convert("{|class=\"tabela-artigo\" style=\"width: 470px;\"\n|!!-\n|Ano\n|Evento\n|!!-\n|'''2019'''\n|Campori\n|}");
check($converted === "| Ano | Evento |\n| --- | --- |\n| **2019** | Campori |\n",
    'A largura fixa da tabela legada deve dar lugar ao layout padrão GFM.');
$converted = $converter->convert("{|class=\"tabela-artigo\" style=\"width: 40%;\"\n|!!-\n|Tamanho\n|!!-\n|40 L\n|}\n{{TamanhoTexto:3}}'''====Ajustes===='''{{/TamanhoTexto}}\n====Carga====Texto *literal*.\n{{TamanhoTexto:3}}Veja {{TamanhoTexto:4}}a tabela{{/TamanhoTexto}}.{{/TamanhoTexto}}");
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(str_contains($rendered['html'], '<table>')
    && array_column($rendered['headings'], 'id') === ['ajustes', 'carga']
    && str_contains($rendered['text'], 'Texto *literal*.')
    && str_contains($rendered['html'], 'Veja a tabela.'),
    'A conversão deve aceitar largura percentual, preservar os títulos e manter os asteriscos literais.');
$converted = $converter->convert("{{TamanhoTexto:3}}Trajetória\n{{/TamanhoTexto}}Texto {{TamanhoTexto:4}}'''em negrito'''{{/TamanhoTexto}}.");
check($converted === "Trajetória\\\nTexto **em negrito**.\n", 'A remoção da macro deve preservar o texto em várias linhas e o negrito.');
$rendered = $wiki->renderMarkdown('[Texto **em negrito**]{tamanho=4}', 'Teste');
check(str_contains($rendered['html'], '<p>Texto <strong>em negrito</strong></p>'), 'Páginas já convertidas devem exibir o conteúdo sem a marcação de tamanho.');
check($converter::withoutMarkdownTextSize('[Veja [Alvo](/Alvo)]{tamanho=4}') === 'Veja [Alvo](/Alvo)',
    'A remoção do tamanho deve preservar links na área formatada.');
$converted = $converter->convert("''Pouco= '''*''' | Médio= '''**''' | Muito= '''***'''''\n\n{|\n|!!-\n|Peso\n|Material\n|!!-\n|***\n|***,\n|}");
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(str_contains($rendered['text'], 'Pouco= * | Médio= ** | Muito= ***')
    && str_contains($rendered['html'], '<td>***</td>') && str_contains($rendered['html'], '<td>***,</td>'),
    'As estrelas de classificação devem ser preservadas na legenda e nas células.');
$markup = "| Ano | Fato |\n| --- | --- |\n| 2026 | Exemplo |\n\n```text\na. exemplo\n::incluir[/Alvo]\n```";
$rendered = $wiki->renderMarkdown($markup, 'Teste');
check(str_contains($rendered['html'], '<table>') && $rendered['includes'] === [] && str_contains($rendered['html'], 'a. exemplo'),
    'Tabelas GFM devem funcionar e código cercado deve ficar intacto.');
$rendered = $wiki->renderMarkdown("::incluir[/Alvo]{parte=introducao}\n\n::video[https://youtu.be/BS91_v7CYp0]{width=330 height=185}", 'Teste');
check(str_contains($rendered['html'], 'Introdução.') && !str_contains($rendered['html'], 'Seção.')
    && $rendered['includes'] === [['Alvo', '!']] && str_contains($rendered['html'], 'width="330" height="185"'),
    'A API deve preservar a seleção de seção e as dimensões do vídeo.');
check(str_contains($wiki->render('{{Incluir:Alvo#!}}', 'Artigo-Wiki')['html'], 'Introdução.'),
    'Um artigo em wiki deve poder incluir um artigo Markdown.');
check(MarkdownSyntax::video('https://example.org/watch?v=BS91_v7CYp0') === null, 'O vídeo deve exigir um provedor permitido.');
$rendered = $wiki->renderMarkdown('<script>alert(1)</script>' . "\n\n[Link](javascript:alert%281%29)", 'Teste');
check(!str_contains($rendered['html'], '<script') && !str_contains($rendered['html'], 'javascript:'), 'HTML e URLs inválidos devem ser filtrados.');
$db->pdo->exec('CREATE TABLE images (identifier TEXT, legacy_identifier TEXT, file_id INT);
    CREATE TABLE files (id INTEGER PRIMARY KEY, storage_key TEXT);');
$converted = $converter->convert("{|\n|!!-\n|Foto\n|Vídeo\n|!!-\n|{{Imagem:Barraca|largura=300}}\n|{{Video:https://www.youtube.com/watch?v=BS91_v7CYp0|largura=330|altura=185}}\n|}\n'''Observação:'''Texto\n\n    Pequena\n    Média");
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(count($rendered['image_refs']) === 1 && $rendered['videos'] === ['https://www.youtube.com/watch?v=BS91_v7CYp0']
    && str_contains($rendered['html'], '<td><iframe width="330" height="185"')
    && str_contains($rendered['html'], '<strong>Observação:</strong> Texto')
    && !str_contains($rendered['html'], '<pre>'),
    'A conversão deve preservar a mídia dentro de células e tratar o texto indentado como prosa.');
$db->pdo->exec("INSERT INTO pages VALUES (20, 'foto-incluida', 'Foto-Incluida', '![Incluída](/i/Incluida)', 'markdown', 1, 'article'),
    (21, 'foto-legada', 'Foto-Legada', '{{Imagem:Direta}}', 'wiki', 1, 'article')");
$legacy = "{{Incluir:Foto Incluida}}\n{{Incluir:Foto Legada}}";
$before = $wiki->render($legacy, 'Teste');
$after = $wiki->renderMarkdown($converter->convert($legacy), 'Teste', migration: true);
$online = $wiki->renderMarkdown('::incluir[/Foto-Legada]', 'Teste');
check($online['image_refs'] === [] && str_contains($online['html'], '{{Imagem:Direta}}'),
    'A inclusão em tempo de execução deve usar Markdown sem interpretar macros wiki.');
$migration = new \MDAWiki\MarkdownMigration($db, $config);
$differences = new ReflectionMethod($migration, 'differences');
check(array_column($before['image_refs'], 'name') !== array_column($after['image_refs'], 'name')
    && $differences->invoke($migration, $before, $after) === [],
    'A ordem de coleta das imagens incluídas não deve bloquear a migração.');
$after['image_refs'][] = $after['image_refs'][0];
check($differences->invoke($migration, $before, $after) === ['imagens'],
    'A validação deve continuar detectando diferenças na quantidade de imagens.');
$converted = $converter->convert("{|class=\"tabela-imgs\"\n|!class=\"backg1\"!-\n|{{Imagem:Foto}}\n|!class=\"backg2\"!-\n|Legenda\n|}{|class=\"tabela-dados\"\n|Título\n|!!-\n|*Primeira linha\n#Segunda linha\n|}");
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(substr_count($rendered['html'], '<table>') === 2 && count($rendered['image_refs']) === 1
    && str_contains($rendered['html'], '<td>Legenda</td>')
    && str_contains($rendered['html'], 'Primeira linha <br> Segunda linha'),
    'Tabelas consecutivas devem preservar a imagem, sua legenda e as quebras dentro da célula.');
$honor = [[
    'template' => 'pathfinder_honor',
    'meta' => ['area_code' => 'AA', 'code' => '10', 'level' => '1', 'year' => '1938',
        'origin_institution' => 'Associação Geral', 'is_obsolete' => false, 'master' => false],
]];
$db->pdo->exec('ALTER TABLE wiki_markup_rules RENAME TO retired_wiki_rules');
$rendered = $wiki->renderMarkdown("Introdução.\n\n1. Requisito", 'Floricultura', $honor);
check(preg_match('~</template>\s*</no_text>\s*<p>Introdução\.</p>~u', $rendered['html']) === 1
    && str_contains($rendered['html'], '<li>Requisito</li>'),
    'A ficha da especialidade deve preceder o corpo Markdown sem linhas em branco do renderizador wiki.');

check($rendered['image_refs'][0]['template'] === 'S' && str_contains($rendered['html'], 'AA-010'),
    'O emblema da ficha deve manter a referência de template e o código formatado.');
$person = [['template' => 'person', 'meta' => [
    'birth_date' => '1980', 'death_date' => '', 'positions' => [[
        'title' => 'Diretor de [[Alvo|Ministério]]', 'start_date' => '2024', 'end_date' => '',
        'predecessor' => 'Pessoa ausente', 'successor' => '',
    ]],
]]];
$rendered = $wiki->renderMarkdown('Texto.', 'Pessoa', $person);
check(str_contains($rendered['html'], '2024 – atual')
    && str_contains($rendered['html'], 'link_nok text-danger')
    && str_contains($rendered['html'], 'Ministério</a>')
    && str_contains($rendered['html'], 'style="width:100%;max-width:100%;height:auto"')
    && $rendered['image_refs'][0]['name'] === 'Pessoa'
    && str_contains($rendered["html"], MDAWiki\Media::MISSING_IMAGE)
    && $rendered['text'] === 'Texto.',
    'A ficha deve resolver foto e cargos sem regras wiki, mantendo o corpo como texto indexado.');
$db->pdo->exec('ALTER TABLE retired_wiki_rules RENAME TO wiki_markup_rules');

$db->pdo->exec("CREATE TABLE page_revisions (
    id INTEGER PRIMARY KEY, page_id INT, revision_number INT, source TEXT, rendered_html TEXT, source_format TEXT);
    INSERT INTO page_revisions VALUES (1, 1, 1, '==Título==', '<h2>Título</h2>', 'wiki'),
        (2, 2, 1, '{{Macro sem conversão}}', '<p>HTML histórico</p>', 'wiki'),
        (3, 1, 3, '**Markdown existente**', '<strong>Markdown existente</strong>', 'markdown');");
$report = [];
$record = static function (array $row) use (&$report): void { $report[] = $row['status']; };
\MDAWiki\MarkdownRevisionMigration::run($db, false, $record);
check($report === ['ready', 'legacy_block'] && $db->one('SELECT source FROM page_revisions WHERE id = 1')['source'] === '==Título==',
    'A simulação deve relatar blocos legados e manter as revisões intactas.');
$db->pdo->beginTransaction();
check(\MDAWiki\MarkdownRevisionMigration::forPage($db, 1) === 1
    && $db->one('SELECT source FROM page_revisions WHERE id = 1')['source'] === '## Título'
    && $db->one('SELECT source_format FROM page_revisions WHERE id = 2')['source_format'] === 'wiki',
    'A conversão por página deve atingir apenas as revisões do artigo escolhido.');
$db->pdo->rollBack();
check($db->one('SELECT source_format FROM page_revisions WHERE id = 1')['source_format'] === 'wiki',
    'A conversão por página deve participar da transação do artigo.');
check(\MDAWiki\MarkdownRevisionMigration::forPage($db, 1) === 1
    && \MDAWiki\MarkdownRevisionMigration::forPage($db, 1) === 0,
    'Repetir a conversão deve ignorar revisões já convertidas.');
\MDAWiki\MarkdownRevisionMigration::run($db, true, static fn (array $row) => null);
$revisions = $db->rows('SELECT * FROM page_revisions ORDER BY id');
check(!array_key_exists('source_format', $revisions[0]) && $revisions[0]['source'] === '## Título'
    && $revisions[0]['rendered_html'] === '<h2>Título</h2>'
    && \MDAWiki\MarkdownRevisionSource::legacySource($revisions[1]['source']) === '{{Macro sem conversão}}'
    && $revisions[2]['source'] === '**Markdown existente**',
    'A migração deve preservar o HTML e as revisões já convertidas, e então remover a coluna de formato.');
check(\MDAWiki\MarkdownRevisionMigration::forPage($db, 1) === 0,
    'A conversão por página deve funcionar após a remoção da coluna de formato.');
foreach ([5, 6] as $indent) {
    $bullets = str_repeat(' ', $indent);
    $source = "4. Participar de atividades:\n   a. Primeiro\n   g. Assistir as reunioes\n"
        . $bullets . "- Comparar a presença\n" . $bullets . "- Fazer visitas\n5. Pesquisar";
    $rendered = $wiki->renderMarkdown($source, 'Evangelismo');
    $doc = new DOMDocument();
    $doc->loadHTML($rendered['html']);
    $xpath = new DOMXPath($doc);
    check($xpath->query('//ol/li/ol[@type="a"]/li/ul/li')->length === 2
        && $xpath->query('//ol/li/ol[@type="a"]/li/ul/ancestor::li[1]')->item(0)?->firstChild->textContent === "Assistir as reunioes\n",
        'Os marcadores devem ficar dentro do item alfabético, inclusive com recuo de cinco espaços.');
}

$accented = $converter->convert('[[Ciência e Saúde#À Pé Firme|Ciência e Saúde]] e [[Atividades Agrícolas]]');
check($accented === "[Ciência e Saúde](/Ciência-e-Saúde#a_pe_firme) e [Atividades Agrícolas](/Atividades-Agrícolas)\n",
    'Os slugs internos devem preservar os acentos no Markdown convertido.');
check(str_contains($wiki->renderMarkdown($accented, 'Teste')['html'], '/Ci%C3%AAncia-e-Sa%C3%BAde#a_pe_firme'),
    'O link publicado deve continuar navegável e preservar o destino e o fragmento.');


$gallery = $converter->convert("{{Imagens}}\n{{Imagem:Logo Abelhinhas Laboriosas|link=Cartão de Abelhinhas Laboriosas|Legenda=[[Cartão de Abelhinhas Laboriosas|Abelhinhas Laboriosas]]}}\n{{/Imagens}}");
check($gallery === ":::galeria\n[![Logo Abelhinhas Laboriosas](/i/Logo-Abelhinhas-Laboriosas)Abelhinhas Laboriosas](/Cartão-de-Abelhinhas-Laboriosas)\n:::\n",
    'A conversão da galeria deve gerar links Markdown sem linhas vazias nem atributos codificados.');
$galleryHtml = $wiki->renderMarkdown($gallery, 'Classes');
check(str_contains($galleryHtml['html'], 'class="wiki-gallery-item"')
    && str_contains($galleryHtml['html'], 'Abelhinhas Laboriosas</a>')
    && $galleryHtml['links'][0]['slug'] === 'Cartão-de-Abelhinhas-Laboriosas'
    && $galleryHtml['text'] === '', 'O link da galeria deve reunir imagem e legenda sem indexar o rótulo.');

$honorGallery = $converter->convert("{{Imagens}}\n{{Imagem:AD001|link=Especialidade de Alívio da Fome|Legenda='''AD-001'''-//-[[Especialidade de Alívio da Fome|Alívio da Fome]]}}\n{{/Imagens}}");
check($honorGallery === ":::galeria\n[![AD001](/i/AD001)**AD-001**Alívio da Fome](/Especialidade-de-Alívio-da-Fome)\n:::\n",
    'A legenda de especialidade deve ter código e nome na mesma linha.');
$chronology = $converter->convert("{|class=\"tabela-artigo\"\n|!!-\n|Ano\n|Evento\n|!!-\n|1950\n|Primeiro evento.-//-Segundo evento.\nTerceiro evento.\n|!!-\n|1949\n|Evento anterior.\n|}");
$chronologyHtml = $wiki->renderMarkdown($chronology, 'Cronologia')['html'];
check(str_contains($chronology, '| 1950 | Primeiro evento. Segundo evento. Terceiro evento. |')
    && str_contains($chronologyHtml, '<td>1949</td>'), 'A tabela deve preservar todas as células com texto em várias linhas.');
$ideals = $converter->convert("*Veja também: [[História dos Ideais]]-//-\n\n==Aventureiros==\nLinha um-//-Linha dois.");
$idealsHtml = $wiki->renderMarkdown($ideals, 'Ideais');
check(!str_contains($idealsHtml['text'], '\\') && preg_match('~<br\s*/?>\s*Linha dois\.~', $idealsHtml['html']) === 1,
    'A quebra final da lista não deve virar barra literal, mas as quebras internas devem continuar funcionando.');
$spacing = $converter->convert("==Divisões==\n{{Incluir:Divisões#!}}\n{{Direita}}[[Divisões|Saiba mais]]{{/Direita}}\n\n\n==Hierarquia==");
check($spacing === "## Divisões\n\n::incluir[/Divisões]{parte=introducao}\n:::alinhamento{lado=direita}\n[Saiba mais](/Divisões)\n:::\n\n## Hierarquia\n",
    'A conversão deve compactar o espaçamento externo e interno do alinhamento.');
$codeSpacing = $converter->convert("[codigo]linha 1\n\n\nlinha 2[/codigo]");
check(str_contains($codeSpacing, "linha 1\n\n\nlinha 2"), 'As linhas vazias de um bloco de código devem ser preservadas.');
$counselor = $converter->convert("* Ter os certificados:''' Curso de Diretoria ''' e '' outros cursos ''.");
check(str_contains($counselor, 'certificados: **Curso de Diretoria**  e  *outros cursos* .'),
    'A conversão deve preservar os espaços fora dos delimitadores de formatação.');
$counselorHtml = $wiki->renderMarkdown($counselor, 'Conselheiro');
check(str_contains($counselorHtml['html'], '<strong>Curso de Diretoria</strong>')
    && str_contains($counselorHtml['html'], '<em>outros cursos</em>'),
    'A formatação legada com espaços precisa ser interpretada como negrito e itálico.');
$referenceSource = "Introdução.\n{{Mais Links:\n|Texto=Talvez você esteja procurando\n|Links=[[Artes_Manuais|Artes Manuais]]\n}}\n"
    . "{{Referencias:\nTexto=Divisão Sul Americana da IASD\n|Link=http://www.adventistas.org/pt\n"
    . "|Texto=História da IASD\n|Link=http://www.adventistas.org/pt/institucional/os-adventistas/historia-na-america-do-sul/\n}}";
$references = $converter->convert($referenceSource);
check($references === "Introdução.\n\n## Referências\n- [Divisão Sul Americana da IASD](http://www.adventistas.org/pt)\n"
    . "- [História da IASD](http://www.adventistas.org/pt/institucional/os-adventistas/historia-na-america-do-sul/)\n",
    'A conversão deve descartar Mais Links e gerar referências com as URLs completas.');
check(trim(\MDAWiki\LegacyMarkdownConverter::withoutEditorialTemplates($referenceSource)) === 'Introdução.',
    'A comparação da migração deve isolar o corpo comum do artigo.');
$flag = $converter->convert("*'''{{Cor:navy}}Azul{{/Cor}}:''' Lealdade.");
check($flag === "- **Azul:** Lealdade.\n", 'A cor wiki deve sair, preservando o texto e o negrito.');
$oldColors = ":::cor{valor=navy}\n**[Azul]{cor=navy}:** Lealdade.\n:::\n\n\`[Azul]{cor=navy}\`";
check(trim(\MDAWiki\LegacyMarkdownConverter::withoutMarkdownColors($oldColors))
    === "**Azul:** Lealdade.\n\n\n\`[Azul]{cor=navy}\`", 'A limpeza deve manter a legenda e preservar o código inline.');
check($converter->convert(';[[Triângulo]]:Crescimento físico') === "- **[Triângulo](/Triângulo)** Crescimento físico\n",
    'A definição wiki deve preservar o termo, o link e a descrição.');
echo "Markdown OK\n";

<?php
declare(strict_types=1);

use MDAWiki\{Database, MarkdownSyntax, WikiRenderer};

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
$converted = "## À Pé Firme\n\n1. Primeiro\n2. Segundo\n   a. Um\n   b. Dois\n3. Terceiro\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(str_contains($rendered['html'], '<ol type="a" start="1">') && str_contains($rendered['html'], '<li>Terceiro</li>'),
    'A lista alfabética deve ficar dentro do item numerado.');
check($rendered['headings'][0]['id'] === 'a_pe_firme', 'A âncora legada deve ser preservada.');
check(str_contains($wiki->renderMarkdown("1. Pai\n   a. Único", 'Teste')['html'], '<ol type="a"'),
    'Um único subitem alfabético deve ser reconhecido.');
check(str_contains($wiki->renderMarkdown("1. Pai\n   III. Único", 'Teste')['html'], '<ol type="I" start="3"'),
    'O valor inicial romano deve ser preservado.');
$converted = "Fim do requisito.\n\n- Sugestão de temas para estudo:\n  a. Habitat\n  b. Metamorfose\n\nObservações.\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(preg_match('~<li>Sugestão de temas para estudo:\s*<ol type="a" start="1">\s*<li>Habitat</li>~u', $rendered['html']) === 1,
    'A lista alfabética órfã deve ser renderizada dentro do item introdutório.');
$converted = "1º parágrafo.\n\n1. Provas\n   a. Correr 600 metros\n      | Idade | 10 |\n      | --- | --- |\n      | Feminino | 2:48 |\n   b. Próxima prova\n2. Próximo requisito\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(preg_match('~<ol type="a" start="1">\s*<li>\s*Correr 600 metros\s*<table>~u', $rendered['html']) === 1,
    'Uma tabela dentro do item deve preservar os marcadores alfabéticos no HTML.');
$converted = "1. Basquete\n   z. Roubar a bola\n   aa. Faltas coletivas\n       - Detalhe\n   ab. Armadilha ou trap\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(preg_match('~<ol type="a" start="26">\s*<li>Roubar a bola</li>\s*<li>Faltas coletivas\s*<ul>\s*<li>Detalhe</li>~u', $rendered['html']) === 1,
    'A lista alfabética deve manter a posição inicial e a sublista dentro de aa.');
check(str_contains($wiki->renderMarkdown("aa. Faltas coletivas\nab. Armadilha", 'Teste')['html'], '<ol type="a" start="27">'),
    'Uma lista pode iniciar com um marcador de mais de uma letra.');
$converted = "1. Demonstre o seguinte\\*:\n   a. Junto\n\n\\* Observação.\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(str_contains($rendered['html'], 'seguinte*:')
    && str_contains($rendered['html'], '<p>* Observação.</p>'),
    'O asterisco da chamada e o da nota devem continuar visíveis.');
$converted = "1. Cerimônias\n   a. Investidura\n- Explicar cada cerimônia\n  1. Qual o objetivo?\n  2. Quem dirige o programa?\n3. Entrega de emblemas\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(preg_match('~<li>Explicar cada cerimônia\s*<ol>\s*<li>Qual o objetivo\?</li>~u', $rendered['html']) === 1,
    'As perguntas numeradas devem ser renderizadas dentro do item introdutório.');
$converted = "1. Atividades:\n   a. Dirigir o ministério\n   - Apresentar relatório\n   b. Executar os requisitos abaixo:\n      I. Primeiro\n         - Apresentação oral\n      - Entregar esboço\n      II. Segundo\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(preg_match('~<ol type="a" start="2">\s*<li>Executar os requisitos abaixo:\s*<ol type="I" start="1">\s*<li>Primeiro\s*<ul>\s*<li>Apresentação oral</li>~u', $rendered['html']) === 1,
    'A lista romana deve ficar no item b e seus marcadores no item romano correspondente.');
$converted = "1. Introdução\n2. 2\\. Resolver:\n   a. (x + y[2]{sup})[3]{sup}\n   I. a[1]{sub}\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(str_contains($rendered['html'], '<li>2. Resolver:')
    && str_contains($rendered['html'], '(x + y<sup>2</sup>)<sup>3</sup>')
    && str_contains($rendered['html'], 'a<sub>1</sub>')
    && !str_contains($rendered['text'], '[2]') && str_contains($rendered['text'], '(x + y2)3'),
    'Expoentes e índices dentro de listas devem ser renderizados e indexados sem a marcação.');
$converted = "1. Cumprir uma opção:\n   a. Pesquisar uma cidade.\n   - Depois, descobrir o seguinte:\n     1. População\n     2. Comidas típicas\n2. Próximo requisito\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(preg_match('~<ul>\s*<li>Depois, descobrir o seguinte:\s*<ol>\s*<li>População</li>~u', $rendered['html']) === 1,
    'Os itens numerados devem ficar dentro do marcador introdutório no HTML.');
$converted = "- Escolher opções:\n  a.\n     - Primeira opção\n     - Alternativa\n  b. Segunda opção\n  c.\n     - Terceira opção\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(preg_match('~<ol type="a" start="1">\s*<li>\s*<ul>\s*<li>Primeira opção</li>~u', $rendered['html']) === 1
    && !preg_match('/\b[ac]\./', $rendered['text']),
    'Itens alfabéticos vazios devem agrupar suas sublistas sem indexar os marcadores.');
$converted = "## Meu Deus\n\n1. Seu plano\n   a. Criar um mural:\n      - <!-- -->\n        - A Criação\n      - Ou outras histórias.\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(array_column($rendered['headings'], 'id') === ['meu_deus']
    && preg_match('~<li>Criar um mural:\s*<ul>\s*<li>\s*<ul>\s*<li>A Criação</li>~u', $rendered['html']) === 1,
    'A lista deve permanecer aninhada sem criar um tópico extra.');
$converted = "- **Joel:** 2:12-31\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(str_contains($rendered['html'], '<strong>Joel:</strong> 2:12-31')
    && trim($rendered['text']) === 'Joel: 2:12-31',
    'A referência deve conservar o negrito e entrar no índice sem asteriscos.');
$db->pdo->exec("INSERT INTO pages VALUES (2, 'secoes', 'Seções', '## Desbravadores' || char(10) || 'Abertura.' || char(10) || '### Líder' || char(10) || 'Subseção.', 'markdown', 1, 'article')");
$converted = "::incluir[/Seções#desbravadores]{subsecoes=nao}\n";
$included = $wiki->renderMarkdown($converted, 'Teste');
check(str_contains($included['html'], 'Abertura.') && !str_contains($included['html'], 'Subseção.')
    && str_contains($wiki->renderMarkdown('::incluir[/Seções#desbravadores]', 'Teste')['html'], 'Subseção.')
    && !str_contains($wiki->render('{{Incluir:Seções#Desbravadores}}', 'Teste')['html'], 'Subseção.'),
    'Inclusões legadas devem parar no primeiro subtítulo mesmo quando o destino já foi convertido.');
$converted = "- https://example.com/article?id=G9A8&highlight=y#fn1\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(trim($rendered['text']) === 'https://example.com/article?id=G9A8&highlight=y#fn1'
    && $rendered['external_links'][0]['url'] === 'https://example.com/article?id=G9A8&highlight=y#fn1',
    'O separador de parâmetros de uma URL legada deve ser decodificado antes do autolink.');
$converted = ":::alinhamento{lado=centro}\n*Primeiro verso\\\nSegundo verso.*\n\n*Terceiro verso\\\nQuarto verso.*\n:::\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(preg_match('~<em>Primeiro verso<br>\s*Segundo verso\.</em>~u', $rendered['html']) === 1
    && preg_match('~<em>Terceiro verso<br>\s*Quarto verso\.</em>~u', $rendered['html']) === 1
    && !str_contains($rendered['text'], "''"),
    'O itálico deve envolver cada estrofe e preservar a quebra entre versos.');
$converted = ":::alinhamento{lado=centro}\n*Primeira linha\\\nFim da primeira estrofe.*\n\n*Segunda estrofe\\\nÚltima linha.*\n:::\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(preg_match('~<p><em>Primeira linha<br>\s*Fim da primeira estrofe\.</em></p>\s*<p><em>Segunda estrofe<br>\s*Última linha\.</em></p>~u', $rendered['html']) === 1
    && !str_contains($rendered['text'], "''"),
    'A ênfase wiki que abrange duas estrofes deve ser reaberta no segundo parágrafo.');
$converted = "| [**Parte I**]{alinhamento=centro} |\n| --- |\n| Primeiro verso {quebra} Segundo verso. {quebra}{quebra} Outra estrofe. |\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(str_contains($rendered['html'], '<th><span class="d-block text-center"><strong>Parte I</strong></span></th>')
    && str_contains($rendered['html'], 'Primeiro verso <br> Segundo verso. <br><br> Outra estrofe.')
    && !str_contains($rendered['text'], 'alinhamento'),
    'O cabeçalho deve manter o alinhamento e a célula deve preservar as quebras dos versos.');
$converted = "| Tamanho |\n| --- |\n| 40 L |\n\n#### Ajustes\n#### Carga\n\nTexto \\*literal\\*.\\\nVeja a tabela.\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(str_contains($rendered['html'], '<table>')
    && array_column($rendered['headings'], 'id') === ['ajustes', 'carga']
    && str_contains($rendered['text'], 'Texto *literal*.')
    && str_contains($rendered['html'], 'Veja a tabela.'),
    'A conversão deve aceitar largura percentual, preservar os títulos e manter os asteriscos literais.');
$rendered = $wiki->renderMarkdown('[Texto **em negrito**]{tamanho=4}', 'Teste');
check(str_contains($rendered['html'], '<p>Texto <strong>em negrito</strong></p>'), 'Páginas já convertidas devem exibir o conteúdo sem a marcação de tamanho.');
check(MarkdownSyntax::withoutTextSize('[Veja [Alvo](/Alvo)]{tamanho=4}') === 'Veja [Alvo](/Alvo)',
    'A remoção do tamanho deve preservar links na área formatada.');
$converted = "*Pouco= \\* | Médio= \\*\\* | Muito= \\*\\*\\**\n\n| Peso | Material |\n| --- | --- |\n| *** | ***, |\n";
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
$converted = "| Foto | Vídeo |\n| --- | --- |\n| ![Barraca](/i/Barraca){width=300} | ::video[https://www.youtube.com/watch?v=BS91_v7CYp0]{width=330 height=185} |\n\n**Observação:** Texto\n\nPequena\\\nMédia\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(count($rendered['image_refs']) === 1 && $rendered['videos'] === ['https://www.youtube.com/watch?v=BS91_v7CYp0']
    && str_contains($rendered['html'], '<td><iframe width="330" height="185"')
    && str_contains($rendered['html'], '<strong>Observação:</strong> Texto')
    && !str_contains($rendered['html'], '<pre>'),
    'A conversão deve preservar a mídia dentro de células e tratar o texto indentado como prosa.');
$converted = "| ![Foto](/i/Foto) |\n| --- |\n| Legenda |\n\n| Título |\n| --- |\n| Primeira linha {quebra} Segunda linha |\n";
$rendered = $wiki->renderMarkdown($converted, 'Teste');
check(substr_count($rendered['html'], '<table>') === 2 && count($rendered['image_refs']) === 1
    && str_contains($rendered['html'], '<td>Legenda</td>')
    && str_contains($rendered['html'], 'Primeira linha <br> Segunda linha'),
    'Tabelas consecutivas devem preservar a imagem, sua legenda e as quebras dentro da célula.');
$db->pdo->exec("INSERT INTO pages VALUES (21, 'foto-legada', 'Foto-Legada', '{{Imagem:Direta}}', 'wiki', 1, 'article')");
$included = $wiki->renderMarkdown('::incluir[/Foto-Legada]', 'Teste');
check($included['image_refs'] === [] && str_contains($included['html'], '{{Imagem:Direta}}'),
    'A inclusão em Markdown deve preservar o texto literal de uma macro wiki.');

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

$accented = "[Ciência e Saúde](/Ciência-e-Saúde#a_pe_firme) e [Atividades Agrícolas](/Atividades-Agrícolas)\n";
check(str_contains($wiki->renderMarkdown($accented, 'Teste')['html'], '/Ci%C3%AAncia-e-Sa%C3%BAde#a_pe_firme'),
    'O link publicado deve continuar navegável e preservar o destino e o fragmento.');


$gallery = ":::galeria\n[![Logo Abelhinhas Laboriosas](/i/Logo-Abelhinhas-Laboriosas)Abelhinhas Laboriosas](/Cartão-de-Abelhinhas-Laboriosas)\n:::\n";
$galleryHtml = $wiki->renderMarkdown($gallery, 'Classes');
check(str_contains($galleryHtml['html'], 'class="wiki-gallery-item"')
    && str_contains($galleryHtml['html'], 'Abelhinhas Laboriosas</a>')
    && $galleryHtml['links'][0]['slug'] === 'Cartão-de-Abelhinhas-Laboriosas'
    && $galleryHtml['text'] === '', 'O link da galeria deve reunir imagem e legenda sem indexar o rótulo.');

$chronology = "| Ano | Evento |\n| --- | --- |\n| 1950 | Primeiro evento. Segundo evento. Terceiro evento. |\n| 1949 | Evento anterior. |\n";
$chronologyHtml = $wiki->renderMarkdown($chronology, 'Cronologia')['html'];
check(str_contains($chronologyHtml, '<td>Primeiro evento. Segundo evento. Terceiro evento.</td>')
    && str_contains($chronologyHtml, '<td>1949</td>'), 'A tabela deve preservar todas as células com texto em várias linhas.');
$ideals = "- Veja também: [História dos Ideais](/História-dos-Ideais)\n\n## Aventureiros\nLinha um\\\nLinha dois.\n";
$idealsHtml = $wiki->renderMarkdown($ideals, 'Ideais');
check(!str_contains($idealsHtml['text'], '\\') && preg_match('~<br\s*/?>\s*Linha dois\.~', $idealsHtml['html']) === 1,
    'A quebra final da lista não deve virar barra literal, mas as quebras internas devem continuar funcionando.');
$counselor = "- Ter os certificados: **Curso de Diretoria**  e  *outros cursos* .\n";
$counselorHtml = $wiki->renderMarkdown($counselor, 'Conselheiro');
check(str_contains($counselorHtml['html'], '<strong>Curso de Diretoria</strong>')
    && str_contains($counselorHtml['html'], '<em>outros cursos</em>'),
    'A formatação legada com espaços precisa ser interpretada como negrito e itálico.');
echo "Markdown OK\n";

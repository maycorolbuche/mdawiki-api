# Publicar a API independente

O frontend depende somente desta API. Não há includes, chamadas HTTP ou cron executado no `mdawiki-site`. Para instalações novas, importe [o schema consolidado](../migrations/001_database.sql) em uma base MySQL vazia. O arquivo cria tabelas ausentes e não converte tabelas existentes. Em seguida, aplique as migrations 002 e 005 antes de iniciar a API.

Configure `DB_DATABASE` para a base normalizada. A API HTTP devolve `503 database_schema_mismatch` em rotas de dados se a tabela `pages` com a coluna `identifier` estiver ausente. A rota `/health` verifica apenas o processo da API.

1. Instale PHP 8.2+ com PDO MySQL, mbstring, DOM, sessões e suporte a imagens. Rode `composer install --no-dev --optimize-autoloader` e publique também `vendor/`.
2. A raiz HTTP deve ser **somente `public/`**. Preserve `.env`, `var/` e o acervo entre deploys. A conta MySQL agora precisa de SELECT, INSERT, UPDATE e DELETE nas tabelas existentes; não precisa de ALTER/CREATE.
3. Configure `.env` a partir do exemplo. Gere `APP_KEY` uma vez com `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`, guarde fora do Git e inclua nos backups. Configure `FRONTEND_URL` com a URL do novo frontend e `MEDIA_PUBLIC_URL` com a URL desta API seguida de `/media`.
4. Liste as origens exatas em `ALLOWED_ORIGINS`, sem barra final. Em produção use HTTPS e `SESSION_SECURE=true`. Para PHP local HTTP use `SESSION_SECURE=false` e inclua a origem/porta do Vite. Não use `*` com contas/sessões.
5. Configure `SMTP_*` para o envio de e-mails.
6. Preserve o diretório de mídia da instalação, incluindo `articles/` e `users/`.
7. Agende `php /caminho/mdawiki-api/bin/maintenance.php` a cada cinco minutos usando o PHP correto da hospedagem. Ele tenta enviar e-mails pendentes e limpa visitas antigas e limitadores expirados. O reprocessamento de páginas ocorre na leitura; o comando em lote está na seção Editor Markdown. Sitemap e HTML estático são gerados pelo build do frontend; home, estatísticas e listas consultam o banco atual.
8. Publique/recompile o frontend depois de esta API estar funcionando. Valide login, edição/prévia, histórico, recuperação por e-mail e uma imagem antes de desligar o serviço antigo.

O GitHub Pages deve usar um domínio do mesmo site da API, por exemplo `site.mda.wiki.br` e `api.mda.wiki.br`. No endereço `github.io`, navegadores que bloqueiam cookies de terceiros podem impedir autenticação entre sites. O front continua estático; autenticação é feita por cookie HttpOnly na API, com CORS explícito, credenciais e token CSRF.

## Escritas e recuperação

O salvamento de páginas usa transações no banco normalizado e uma versão de edição para detectar conflitos. Faça backup do banco, da chave `APP_KEY` e do armazenamento de mídia. Contas importadas com senha em MD5 são atualizadas após a autenticação.

Uploads novos aceitam PNG, JPEG, GIF, WebP e SVG sanitizado até 5 MB (20 megapixels para raster). SVGs existentes são copiados e servidos com CSP sandbox. Uploads de SVG com conteúdo ativo são rejeitados; restaurações de revisões removem esse conteúdo. Dados pessoais de usuários são exclusivos do titular ou de administradores nível 5.

## Validação

O CI testa a API HTTP e os comandos operacionais com o schema normalizado em MySQL 8. A suíte também cobre CORS, CSRF, contas, histórico, relações, upload, busca, administração e entrega de e-mail.

Aplique [a migration 002](../migrations/002_drop_pages_legacy_identifier.sql) após a 001 em instalações novas, ou uma vez na base existente antes de publicar a versão correspondente da API. Em produção, pause o tráfego da API durante a troca, pois a versão anterior depende da coluna removida.

### Categorias no editor

Em bases existentes, aplique [a migration 003](../migrations/003_page_revision_categories.sql) antes de publicar a API. O schema 001 de instalações novas já inclui essa coluna. Publique a API antes do frontend.

As categorias atuais ficam em `page_categories` e cada revisão guarda os IDs em `page_revisions.category_ids`.

### Templates estruturados

Em bases existentes aplique `004_structured_page_templates.sql` antes da API nova, com as edições pausadas durante a troca. O schema 001 já inclui a estrutura para instalações novas. A migration preserva o índice anterior em `page_markup_index`. O novo `page_templates` guarda os cards, com uma linha por tipo e página. `page_revisions.templates` guarda a lista de cada revisão nova.

### Renomear a tabela de imagens dos artigos

Em uma base existente, pause o tráfego e as rotinas da API, aplique
[`005_rename_page_media_to_page_images.sql`](../migrations/005_rename_page_media_to_page_images.sql)
uma vez na base normalizada e publique a versão que usa `page_images` antes
de retomar o tráfego. O MySQL preserva os registros, índices e chaves estrangeiras.

### Remover o índice de marcação legado

Em bases existentes, faça backup e publique primeiro a versão da API que removeu o acesso a `page_markup_index` na exclusão de páginas. Depois de substituir todas as instâncias antigas da API, aplique [a migration 010](../migrations/010_drop_page_markup_index.sql) no banco. Para voltar a uma versão da API que ainda acessa essa tabela, restaure-a a partir do backup antes de voltar a versão. Instalações novas já usam o schema sem essa tabela.

## Editor Markdown

A base normalizada usa Markdown no editor, nas inclusões, no reprocessamento e no histórico. Para reprocessar todas as páginas e seus vínculos, execute:

```sh
php bin/rebuild-normalized-pages.php
```

As rotinas de conversão de páginas, revisões, categorias, templates e redirecionamentos pertencem às versões anteriores da API. Para recuperar um acervo ainda em wiki, use a versão correspondente em uma cópia da base até concluir a conversão.

### Remover a coluna de formato das páginas

Em bases existentes, faça backup e publique primeiro a versão da API que já funciona sem `pages.source_format`. Depois de substituir as instâncias anteriores, execute [a migration 011](../migrations/011_drop_pages_source_format.sql). A coluna já está ausente nas instalações novas. Antes de voltar para uma versão que ainda exige a coluna, restaure-a a partir do backup.

### Remover a coluna de formato das revisões

Faça backup e aplique [a migration 012](../migrations/012_drop_page_revisions_source_format.sql) na base existente com a API que já dispensa `page_revisions.source_format`. A migration remove apenas a coluna, inclusive quando há revisões marcadas como wiki. O texto e o HTML histórico permanecem armazenados. O schema de instalações novas já vem sem a coluna.

### Remover as regras de marcação wiki

Em bases existentes, faça backup e aplique [a migration 013](../migrations/013_drop_wiki_markup_rules.sql) após publicar a API sem o renderizador wiki. A migration remove `wiki_markup_rules`. Instalações novas já usam o schema sem essa tabela. A migration histórica 009 se aplica somente a versões antigas que ainda usavam a tabela.

### Remover a tabela de backup da conversão Markdown

Em bases existentes, exporte a estrutura e os dados de `page_markdown_backups` e guarde a exportação antes de aplicar [a migration 014](../migrations/014_drop_page_markdown_backups.sql). A tabela contém a fonte wiki guardada na conversão. A migration exclui essa tabela da base ativa e preserva as páginas e suas revisões. O schema de instalações novas já dispensa a tabela.

### Remover o identificador legado de imagens

Em bases existentes, faça backup e publique primeiro a API que consulta imagens pelo identificador canônico. Depois de substituir as instâncias anteriores, aplique [a migration 015](../migrations/015_drop_images_legacy_identifier.sql). Endereços que dependiam exclusivamente do valor em `images.legacy_identifier` deixam de resolver na API nova. Instalações novas já dispensam a coluna.

### Ativar a recuperação de senha

Em instalações existentes, aplique [a migration 016](../migrations/016_user_password_resets.sql) antes de publicar a API. A instalação nova já inclui a tabela. Configure SMTP e use `FRONTEND_URL` com o endereço público HTTPS do site para os links de recuperação. Depois da publicação, mantenha uma versão da API que leia hashes `p3$` se precisar reverter outras alterações, pois esse é o formato gravado ao redefinir senhas.

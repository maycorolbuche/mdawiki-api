# MDAWiki API

API independente em PHP puro 8.2+, com o schema normalizado e Markdown. O frontend Vue usa esta API para leitura, contas, edição, prévia, histórico/restauração, busca, listas, estatísticas, diretório administrativo e imagens.

Leia **[o guia de publicação](docs/deployment.md)** antes de desligar o sistema antigo. O backend não executa arquivos nem faz chamadas HTTP para ele.

```sh
composer install
cp .env.example .env
# Configure banco, APP_KEY, origens, SMTP e URLs.
php -S 127.0.0.1:8080 -t public public/router.php
php tests/run.php
php tests/markdown.php
```

Em produção a raiz HTTP deve apontar exclusivamente para `public/`. `.env`, `src`, `vendor` e `var` ficam fora da raiz pública. A conta do banco precisa de leitura e escrita nas tabelas existentes. A API não executa DDL. Para inicializar uma base normalizada vazia, importe [migrations/001_database.sql](migrations/001_database.sql) e aplique as migrations 002, 005, [017](migrations/017_plus.sql) e [018](migrations/018_user_club_type.sql) antes de publicar. Antes de aplicar a migration 018 a uma base existente, regularize os valores de `users.club_type` para `pathfinders`, `adventurers` ou `NULL`. Para testar contratações manuais, consulte [MDAWiki Plus](docs/plus.md).

- `GET /v1/pages`, `/v1/pages/{slug}`: exportação pública e artigos, incluindo relações e redirecionamentos.
- `/v1/auth/*`: sessão/CSRF, login, logout, cadastro, ativação e reenvio do código.
- `/v1/profile` e `/v1/profile/photo`: perfil e foto.
- `GET /v1/view/{slug}`: leitura pública com sessão autenticada.
- `GET /v1/pages/{slug}/editor`, `/history`; `PUT /v1/pages/{slug}`; `POST .../preview`, `/restore`, `/rebuild`.
- `GET /v1/search`, `/catalog`, `/home`; `/v1/admin/statistics` e `/v1/admin/users` para administradores.
- `GET/PUT /v1/images/{slug}`, `POST /v1/visits`; `GET /media/{grupo}/{arquivo}` serve somente imagens do armazenamento da API.

Escritas exigem origem autorizada, cookie de sessão e `X-CSRF-Token`; possuem limites de tentativas. Perfis não aceitam alteração de nível/ativação por atribuição em massa. E-mails usam PHPMailer/SMTP próprio e links do novo frontend. Senhas antigas são atualizadas após login.

O editor usa Markdown. A API grava revisões, relações e HTML no banco normalizado. A leitura reprocessa artigos com cache antigo ou ausente. Consulte [o contrato público](docs/api.md) para rotas e diagnóstico.

### Imagens de artigos

O upload em `PUT /v1/images/{slug}` recebe a imagem em data URL e grava o arquivo no armazenamento configurado. A API mantém o histórico e atualiza as páginas vinculadas. Referências antigas de mídia no HTML armazenado são convertidas em URLs públicas na leitura.

### Comentários

Aplique a [migration 020](migrations/020_page_comments.sql) antes de servir a API de comentários.
A leitura é pública nos artigos. A publicação e a edição usam sessão e CSRF. A administração em `/a/comments` mostra comentários excluídos e versões anteriores. Respostas notificam o autor do comentário respondido e os logs de publicação, edição e exclusão usam `MAIL_ADMIN_TO`.

### E-mails da API

Configure `SMTP_HOST`, `SMTP_PORT`, `SMTP_SECURE` (`tls`, `ssl` ou `none`), `SMTP_USERNAME`, `SMTP_PASSWORD` e `SMTP_FROM` no ambiente da API. O layout HTML inclui o logo do MDAWiki e uma versão em texto.

`MAIL_USER_COPY_TO` recebe cópias ocultas dos e-mails de conta, em uma entrega separada com o destinatário original no cabeçalho `X-Original-To`. Códigos e links de acesso ficam ocultos na cópia. `MAIL_ADMIN_TO` recebe avisos de criação e atualização de páginas, publicação, alteração e remoção de arquivos de imagem, cadastro e alterações do usuário. Ambas as variáveis são opcionais e aceitam endereços separados por vírgula ou ponto e vírgula.

Os assuntos usam `[page][new|update]`, `[img][new|update|delete]` `[user][new|update]` e `[comment][new|update|delete]`. Reprocessamento e gravações sem mudança não geram aviso. Falhas nas cópias e notificações opcionais entram na fila em `STORAGE_DIR/mail-outbox`, sem reverter o que foi salvo. Falha no envio obrigatório mantém o tratamento transacional dos fluxos de conta.

O cron existente (`bin/maintenance.php` ou `bin/send-mail.php`) processa as novas falhas após cinco minutos, com até dez tentativas por mensagem. A fila antiga no banco fica fora desse processamento.

### Cadastro na base migrada

As contas novas usam o AUTO_INCREMENT de `users.id`. IDs existentes são preservados ao atualizar a instalação.

### Logs de erros

Falhas de e-mail, inclusive nas retentativas do cron, registram data, etapa, código do erro e metadados de diagnóstico. A tabela não armazena credenciais, destinatários nem o conteúdo da mensagem.

```sql
SELECT id, created_at, error_code, message, context
FROM system_error_logs
WHERE component = 'mail'
ORDER BY id DESC
LIMIT 30;
```

### Foto de perfil quadrada

`POST /v1/profile/photo` exige uma imagem raster quadrada (PNG, JPEG, GIF ou WebP). O front abre o modal Cropper.js e converte o recorte para PNG de 512×512 antes do envio, inclusive quando a origem escolhida é SVG. A API verifica as dimensões reais antes de gravar o arquivo ou alterar o perfil; uma imagem não quadrada ou SVG sem recorte retorna `422 invalid_profile_photo`.

Os avatares já cadastrados e a importação do acervo são preservados. Essa restrição pertence ao upload de foto de perfil e não se aplica às imagens de artigos. Não há novas variáveis de ambiente ou mudanças de esquema.

## Visitas e vínculos

A página inicial usa visitas com horário para calcular os rankings móveis de 24 horas, 7 e 30 dias. A coleta começa após a implantação, pois os contadores históricos não têm horário individual. O cron de manutenção remove registros com mais de 31 dias.

O card **Nos ajude com esses conteúdos** sorteia até dez destinos internos inexistentes de páginas públicas buscáveis. Execute `php bin/rebuild-normalized-pages.php` para preencher os vínculos dos artigos existentes. Novas gravações mantêm a tabela atualizada.

### Armazenamento de mídia na API PHP

`MEDIA_STORAGE_DRIVER=local` (padrão) grava novos arquivos no diretório
`MEDIA_ROOT` (`var/media` por padrão). `MEDIA_STORAGE_DRIVER=r2` grava no
bucket R2 privado, com as mesmas chaves, como `articles/<arquivo>` e
`users/<arquivo>`. Configure no servidor:

```dotenv
MEDIA_STORAGE_DRIVER=r2
R2_ACCOUNT_ID=
R2_BUCKET=mdawiki
R2_ACCESS_KEY_ID=
R2_SECRET_ACCESS_KEY=
```

Use credenciais S3 com acesso de leitura e gravação restrito ao bucket.
O driver usa a extensão PHP cURL com suporte a AWS SigV4 (libcurl 7.75+).
As URLs continuam sob `MEDIA_PUBLIC_URL`, e a API aplica as permissões de
mídia antes de servir os arquivos.

A API lê, grava e verifica arquivos apenas no armazenamento selecionado.
Se um arquivo faltar nesse destino, ele é considerado ausente.
A troca de driver não copia arquivos. Antes de alternar, copie a mídia
necessária para o novo destino, mantendo as mesmas chaves.

Aplique [a migration 002](migrations/002_drop_pages_legacy_identifier.sql) após a 001 em instalações novas, ou uma vez na base existente antes de publicar a versão correspondente da API. Em produção, pause o tráfego da API durante a troca, pois a versão anterior depende da coluna removida.

## Sugestões com IA no editor

1. Crie um projeto na [plataforma da OpenAI](https://platform.openai.com/), configure o faturamento da API e gere uma chave de API do projeto.
2. Identifique o ID da conta `admin` em **Administração → Usuários** ou no banco normalizado (`users.id`). A conta precisa ter o papel `admin`.
3. Habilite a extensão cURL no PHP e configure no servidor da API, no `.env` fora de `public/` ou nas variáveis do processo PHP:

   ```dotenv
   AI_ENABLED=true
   AI_ADMIN_USER_ID=
   OPENAI_API_KEY=
   OPENAI_MODEL=gpt-5-mini
   ```

   Preencha `AI_ADMIN_USER_ID` com o ID da conta e `OPENAI_API_KEY` com a chave do projeto. O servidor precisa conseguir acessar `https://api.openai.com` por HTTPS. Caso use outro modelo, escolha um compatível com a Responses API e com busca na web.

4. Depois de publicar a API e o frontend, entre com a conta configurada, abra um artigo em Markdown para editar e clique em **Sugerir com IA**. Digite a instrução e marque **Pesquisar fontes na web** quando precisar consultar informações atuais. Revise a comparação, aplique a proposta ao editor e salve a página quando estiver pronta.

Para desativar, defina `AI_ENABLED=false` no servidor da API. A próxima abertura do editor oculta o botão e a rota recusa novos pedidos. A cobrança depende do modelo, dos tokens e das buscas. Consulte os [preços da API](https://openai.com/api/pricing/).

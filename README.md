# API MDAWiki no Cloudflare Workers

O Worker em TypeScript usa as tabelas MySQL do PHP, com o roteamento definido em `src/index.ts`. A referência do contrato é a API PHP da PR #281, disponível no histórico da branch `main`.

## Rotas

| Método e caminho | Contrato e dependências | Implementação |
|---|---|---|
| GET /health | 200, status, serviço, versão, database=not_checked | Worker |
| GET /v1/search | q até 100 caracteres; limit 1–100, padrão 50; offset 0–1 milhão; 422 para valores inválidos, 403 de origem, 503 para banco/schema; data.items e next_offset | Worker |
| GET / | Descoberta pública de rotas | Worker |
| GET /v1/home | Rankings recentes, visitas, páginas e links faltantes | Worker |
| GET /v1/catalog | type, limit, offset; tipo atualizar passa pelo controle de sessão | Worker |
| GET /v1/pages | limit 1–500, after com até 250 caracteres; next_cursor | Worker |
| GET /v1/pages/{slug}, /v1/view/{slug} | Slug decodificado, visibilidade, relações, 404 detalhado; render antigo pode disparar reconstrução. View depende da sessão | Worker |
| PUT /v1/pages/{slug} | Sessão, CSRF, permissões, versão, Markdown, revisão e vínculos na mesma transação | Worker |
| GET /v1/pages/{slug}/editor e /history | Sessão, permissões e paginação de revisões | Worker |
| POST /v1/pages/{slug}/preview, /restore, /rebuild | Sessão e CSRF; renderização e persistência dependendo da ação | Worker |
| GET e POST /v1/pages/{slug}/comments | Leitura pública com visibilidade; escrita autenticada com autoria, edição/exclusão e notificação, private/no-store | Worker |
| GET /v1/auth/session | Cookie, usuário, CSRF e Plus, private/no-store | Worker |
| POST /v1/auth/login, /logout | E-mail/senha/remember no login, rotação de sessão, MD5 legado e PBKDF2 p2/p3 | Worker |
| POST /v1/auth/register, /activate, /resend, /forgot, /reset | E-mail, códigos/tokens, senhas e SMTP de conta; locks de conta e transações | Worker |
| GET e PUT /v1/profile | Sessão e validação dos campos de perfil | Worker |
| POST /v1/profile/email, /password, /photo | Sessão/CSRF; confirmação de e-mail, revogação por senha, avatar quadrado | Worker |
| GET /v1/public-users/{id} | ID hexadecimal de 32 caracteres, edits_offset, perfil público e selo Plus | Worker |
| GET e PUT /v1/images/{slug} | Metadados, permissões, validação de upload em data URL e histórico | Worker |
| GET/HEAD /media/* | Validação do caminho, permissão, bytes do R2, MIME e CSP | Worker |
| GET e POST /v1/plus | Sessão, planos e status ou início do checkout, private/no-store | Worker |
| POST /v1/webhooks/mercado-pago | Ordem e data_id, x-request-id/x-signature, HTTP 200 de recebimento e rejeição/erro conforme origem. Tratamento fora de CORS/CSRF de usuário | Worker |
| GET /v1/developer-materials/especialidades e /especialidades-aventureiros | format=json/xml, sessão e Plus ativo, attachment e private/no-store | Worker |
| GET /v1/disambiguations/{slug} | Grupo público, slug decodificado | Worker |
| POST /v1/visits | Slug, sessão/CSRF e deduplicação por sessão | Worker |
| POST /v1/ai/page-suggestion | Editor autorizado, limites, OpenAI e sanitização | Worker |
| GET /v1/admin/{statistics,images,comments} | Admin, filtros/paginação; images aceita original | Worker |
| GET e POST /v1/admin/{subscribers,users,pages,files,non-existent-images,non-existent-pages,disambiguations} | Admin, filtros/paginação, alterações por ação,/cache privado | Worker |
| GET /v1/statistics e rotas sem correspondência | Negociação e erros de roteamento | Worker |

## Configuração de homologação

1. Prepare uma cópia isolada do MySQL com o schema usado pelo PHP, dados de teste e conta dedicada. Limite a conta aos privilégios de leitura e escrita necessários nesse schema. Compare charset, collation, timezone, SQL mode e os tipos DECIMAL, BIGINT, NULL e datas dos dois clientes. Confira em particular o comportamento de transações, locks de cadastro e troca de e-mail, concorrência e recuperação após interrupção da conexão.
2. Preencha os placeholders de `env.staging` em `wrangler.jsonc`. O Worker usa `nodejs_compat`, `mysql2/promise`, `disableEval` e parâmetros via `query`. Configure o Hyperdrive com cache desativado para preservar leitura após escrita. Aplique TLS com verificação de identidade na conexão de origem e use Tunnel se a origem estiver em rede privada. A conectividade do ambiente depende da configuração real do host. O MySQL existente continua sendo a fonte de dados.
3. Vincule `MEDIA` ao bucket R2 de homologação e confira os objetos correspondentes às chaves existentes no MySQL. Se o PHP servir arquivos locais, disponibilize uma cópia dos objetos na homologação. Para coexistência e retorno ao PHP, valide leitura em ambos os sentidos, inclusive uploads, revisões de imagens e avatares.
4. Configure `FRONTEND_URL`, `MEDIA_PUBLIC_URL`, `ALLOWED_ORIGINS` e `PUBLIC_MAX_LEVEL` com os valores do ambiente. As classes de Durable Objects `AuthState` e `MailOutbox` cuidam de sessão, limites e entrega de e-mail. Mantenha `APP_KEY`, `SMTP_USERNAME`, `SMTP_PASSWORD`, `PLUS_MP_ACCESS_TOKEN`, `PLUS_MP_WEBHOOK_SECRET` e `OPENAI_API_KEY` fora do Git. Configure `SMTP_HOST`, `SMTP_PORT`, `SMTP_SECURE`, `SMTP_FROM`, os destinatários administrativos e demais parâmetros conforme o ambiente. Ative checkout e IA somente quando os respectivos serviços de homologação estiverem configurados.
5. O cookie continua com o nome `mdawiki_session`. O Worker usa a sua própria sessão no Durable Object. Na troca para o Worker ou de volta ao PHP, usuários com uma sessão emitida pelo outro runtime terão de entrar novamente. As senhas MD5 legadas e os formatos PBKDF2 p2 e p3 usam os hashes da base compartilhada.

[Driver MySQL](https://developers.cloudflare.com/hyperdrive/examples/connect-to-mysql/) · [Recursos do Hyperdrive e TLS](https://developers.cloudflare.com/hyperdrive/reference/supported-databases-and-features/) · [Pool e cache](https://developers.cloudflare.com/hyperdrive/concepts/how-hyperdrive-works/) · [Rede privada](https://developers.cloudflare.com/hyperdrive/configuration/connect-to-private-database/)

## Verificação

- Na raiz do projeto, execute `npm ci && npm run typecheck && npm test && npm run build`.
- O job `Validação` roda a checagem de tipos, a suíte unitária, o build e os testes de escrita com MySQL descartável. Os arquivos SQL em `test/fixtures/mysql/` montam apenas o schema desses testes.
- Para criar e testar dados de escrita e exercitar o runtime Wrangler local, crie um schema **vazio e descartável** chamado `mdawiki_worker_fixture` em MySQL na interface loopback. Defina `WORKER_MYSQL_FIXTURE` como a URL MySQL desse schema e execute `bash test/run-runtime.sh` na raiz do projeto. A fixture cobre edições, histórico, restauração, rollback, imagens, cadastro e recuperação, comentários e ciclo de cobrança com fornecedor simulado. A etapa HTTP cobre autenticação, sessão, CSRF, edição, histórico, visitas, permissões e comentários.
- No Worker de homologação, valide a conectividade do Hyperdrive, uploads e leitura de R2, autenticação p2/p3, renderizações, transações e falhas de rede. Compare status, cabeçalhos, corpos e efeitos no banco com o PHP em dados equivalentes. Use SMTP e credenciais de pagamento de teste. Valide o webhook com reenvio, reembolso e assinatura inválida. Execute testes de escrita apenas na cópia de homologação.

## Publicação

Configure o projeto Cloudflare com a branch `workers` e a raiz do repositório como diretório de trabalho. O Wrangler lê `wrangler.jsonc` e carrega `src/worker.ts`. Para o desenvolvimento local, copie `.dev.vars.example` para `.dev.vars` e use `npx wrangler dev --env staging` com um MySQL de teste.

Após configurar os bindings e os segredos reais de homologação, o comando de publicação é `npx wrangler deploy --env staging`. Use a configuração de ambiente aprovada antes de associar um domínio público.

## Corte e retorno ao PHP

1. Com o corte autorizado e a homologação aprovada, confirme que o PHP consegue ler páginas, revisões, usuários, comentários, pagamentos e arquivos criados pelo Worker. Guarde a configuração da origem PHP associada ao domínio atual.
2. Drene os jobs PHP e a fila de e-mail pendente. Mantenha um executor do webhook, usando a mesma URL pública de callback. Coloque a rota pública atrás do Worker com o cron de homologação removido da configuração de produção até concluir a verificação inicial.
3. Verifique login e escrita, leitura imediatamente após escrita, webhook e entrega de mídia. Ative a manutenção agendada e observe a fila de e-mail e o processamento de pagamentos. Use UTC para os carimbos armazenados em UTC e `America/Sao_Paulo` onde a regra de negócio usa horário local.
4. Para voltar ao PHP, pare o cron do Worker, drene a execução e a fila pendente, retire a rota do Worker e confirme o encaminhamento do webhook para o PHP. Reative os jobs PHP após a troca. Os dois serviços usam o mesmo schema. O retorno usa o banco atual e os objetos de mídia validados na homologação.

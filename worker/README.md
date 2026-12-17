# Migração da API MDAWiki para Workers

Referência do PHP: `487d2a6`. A primeira etapa implementa `GET /health` sem Origin e `GET /v1/search` para parâmetros simples, atrás de `NATIVE_SEARCH`. A branch adiciona também o catálogo público e a home sob `NATIVE_PUBLIC_CATALOG`, e leitura de mídia quando os bindings R2 e Hyperdrive são fornecidos. O Worker encaminha as demais chamadas à origem PHP. Mantém método, query, corpo e headers, inclusive cookies e assinatura do webhook, e devolve a resposta da origem. A busca é somente leitura e volta ao PHP em caso de falha inesperada do driver. Configuração inicial com busca nativa desligada.

## Contrato por rota

As rotas estão em `public/index.php`, `src/Application.php`, `src/Features.php` e `src/DeveloperExports.php`. A resposta JSON padrão usa `application/json; charset=utf-8`, `Cache-Control: no-store` e `nosniff`. A maioria das respostas bem-sucedidas usa `{data: ...}`, e erros usam `{error:{code,message,...}}`. Origem autorizada recebe CORS com credenciais e `Vary: Origin`. O PHP responde ao OPTIONS com 204. POST e PUT aceitam JSON de até 7.000.000 bytes (400 para JSON inválido, 413 acima do limite). Escritas de funcionalidades exigem Origin e CSRF. A sessão usa `mdawiki_session`, HttpOnly, path / e HTTPS com SameSite=None. O rate limiter PHP controla autenticação por IP e conta e escritas por IP. Use a própria origem PHP como referência para os detalhes das rotas ainda encaminhadas.

| Método e caminho | Contrato e dependências | Execução |
|---|---|---|
| GET /health | 200, status, serviço, versão, database=not_checked | Worker sem Origin, PHP com Origin |
| GET /v1/search | q até 100 caracteres; limit 1–100, padrão 50; offset 0–1 milhão; 422 para valores inválidos, 403 de origem, 503 para banco/schema; data.items e next_offset | Worker opt-in. Parâmetros compostos, repetidos ou codificação inválida seguem ao PHP |
| GET / | Descoberta pública de rotas | PHP |
| GET /v1/home | Rankings recentes, visitas, páginas e links faltantes | Worker opt-in |
| GET /v1/catalog | type, limit, offset; tipo atualizar passa pelo controle de sessão | Worker opt-in para os catálogos públicos |
| GET /v1/pages | limit 1–500, after com até 250 caracteres; next_cursor | PHP |
| GET /v1/pages/{slug}, /v1/view/{slug} | Slug decodificado, visibilidade, relações, 404 detalhado; render antigo pode disparar reconstrução. View depende da sessão | PHP |
| PUT /v1/pages/{slug} | Sessão, CSRF, permissões, versão, Markdown, revisão e vínculos na mesma transação | PHP |
| GET /v1/pages/{slug}/editor e /history | Sessão, permissões e paginação de revisões | PHP |
| POST /v1/pages/{slug}/preview, /restore, /rebuild | Sessão e CSRF; renderização e persistência dependendo da ação | PHP |
| GET e POST /v1/pages/{slug}/comments | Leitura pública com visibilidade; escrita autenticada com autoria, edição/exclusão e notificação, private/no-store | PHP |
| GET /v1/auth/session | Cookie, usuário, CSRF e Plus, private/no-store | PHP |
| POST /v1/auth/login, /logout | E-mail/senha/remember no login, rotação de sessão, MD5 legado e PBKDF2 p2/p3 | PHP |
| POST /v1/auth/register, /activate, /resend, /forgot, /reset | E-mail, códigos/tokens, senhas e SMTP de conta; locks de conta e transações | PHP |
| GET e PUT /v1/profile | Sessão e validação dos campos de perfil | PHP |
| POST /v1/profile/email, /password, /photo | Sessão/CSRF; confirmação de e-mail, revogação por senha, avatar quadrado | PHP |
| GET /v1/public-users/{id} | ID hexadecimal de 32 caracteres, edits_offset, perfil público e selo Plus | PHP |
| GET e PUT /v1/images/{slug} | Metadados, permissões, validação de upload em data URL e histórico | PHP |
| GET/HEAD /media/* | Validação do caminho, permissão, bytes do R2, MIME e CSP | Worker com MEDIA e HYPERDRIVE |
| GET e POST /v1/plus | Sessão, planos e status ou início do checkout, private/no-store | PHP |
| POST /v1/webhooks/mercado-pago | Ordem e data_id, x-request-id/x-signature, HTTP 200 de recebimento e rejeição/erro conforme origem. Tratamento fora de CORS/CSRF de usuário | PHP |
| GET /v1/developer-materials/especialidades e /especialidades-aventureiros | format=json/xml, sessão e Plus ativo, attachment e private/no-store | PHP |
| GET /v1/disambiguations/{slug} | Grupo público, slug decodificado | PHP |
| POST /v1/visits | Slug, sessão/CSRF e deduplicação PHP | PHP |
| POST /v1/ai/page-suggestion | Editor autorizado, limites, OpenAI e sanitização | PHP |
| GET /v1/admin/{statistics,images,comments} | Admin, filtros/paginação; images aceita original | PHP |
| GET e POST /v1/admin/{subscribers,users,pages,files,non-existent-images,non-existent-pages,disambiguations} | Admin, filtros/paginação, alterações por ação,/cache privado | PHP |
| GET /v1/statistics e rotas sem correspondência | Negociação e erros do roteador PHP | PHP |

## Banco e homologação

- Criar uma cópia isolada do MySQL e uma origem PHP de homologação, com SMTP de teste e checkout real desligado. Descobrir primeiro se o host permite conexão remota ou se o PDO em produção recebe apenas localhost. Sem conectividade privada já disponível, avaliar Tunnel em host autorizado. Não liberar a porta do banco de produção para testar.
- Criar um Hyperdrive exclusivo da homologação, com usuário MySQL de leitura para esta etapa, acesso apenas ao schema e tabelas usados na busca e autenticação compatível (`caching_sha2_password` ou `mysql_native_password`). Verificar o certificado do servidor com VERIFY_IDENTITY quando configurar TLS na origem. Manter credenciais no serviço Hyperdrive. Configurar seu ID em `env.staging.hyperdrive` com `binding: "HYPERDRIVE"` e desativar o cache de consultas.
- O Worker usa `nodejs_compat`, `mysql2/promise`, `disableEval` e `query(sql, params)`. O Hyperdrive MySQL não suporta prepared statements nativos nem pooling por sessão. A busca usa dados em UTF-8 e formata o parâmetro de LIKE em hex via Buffer para evitar depender de barra invertida no SQL mode. Preserva datas como strings e IDs grandes como strings. A homologação deve conferir `@@sql_mode`, `@@time_zone`, charset, collation, DECIMAL e BIGINT com os dados da base de teste. Não alterar configurações globais.
- Na etapa de escrita, portar transações com um cliente durante BEGIN/COMMIT, incluindo FOR UPDATE e uso do ID retornado pelo INSERT. Cadastro e troca de e-mail usam GET_LOCK fora da transação. Manter esses fluxos no PHP até existir um mecanismo compatível com o pool e com escritores legados. O SQL versionado não cria procedures ou triggers identificadas no inventário. Isso precisa ser conferido no schema de homologação.
- Configurar `PHP_ORIGIN` em hostname dedicado com HTTPS e distinto do endereço público. Usar os mesmos valores de `ALLOWED_ORIGINS`, `PUBLIC_MAX_LEVEL` e `MEDIA_PUBLIC_URL` do PHP no ambiente correspondente. Confirmar a propagação do IP real com cabeçalhos confiáveis antes do corte, pois o PHP usa REMOTE_ADDR para rate limiting. Confirmar que o origin não redireciona para si mesmo e usa os endereços públicos nos links que gera.
- Rodar `npm ci && npm run typecheck && npm test && npm run build`. A suíte Python existente chama `test/php-parity.ts` com `TEST_WORKER_PARITY=1` usando o MySQL isolado da suíte. Em Cloudflare, implantar com o nome separado de staging e ativar `NATIVE_SEARCH` depois de validar o runtime e o binding. Comparar os resultados com o PHP, incluindo slugs acentuados, buscas com curingas, datas, erros, paginadores e leitura após alteração em fixture.
- Usar `America/Sao_Paulo` nos fluxos futuros que obedecem à regra local e UTC nos campos que já usam UTC. Sessão HTTP, fila em `var/mail-outbox`, limiter, bloqueio local e mídia ficam sob o PHP nesta etapa. A renderização usa CommonMark do PHP, DOM/GD e extensões próprias.

Referências da Cloudflare: [MySQL](https://developers.cloudflare.com/hyperdrive/examples/connect-to-mysql/), [recursos suportados e TLS](https://developers.cloudflare.com/hyperdrive/reference/supported-databases-and-features/), [pool e cache](https://developers.cloudflare.com/hyperdrive/concepts/how-hyperdrive-works/), [rede privada](https://developers.cloudflare.com/hyperdrive/configuration/connect-to-private-database/).

## Troca de tráfego e retorno

1. Antes de publicar, executar a integração e homologar o Worker e a origem PHP de staging. Validar login com cookie existente, CORS, cabeçalhos, mídia, busca, checkout em sandbox, webhook e cron. Confirmar o endereço e o proprietário do Worker de destino para evitar sobrescrever um script existente.
2. Depois de autorização de produção, manter o endereço público da API e conectar a rota ao Worker com a busca nativa inicialmente desligada. Confirmar requisições da API e a chegada do webhook no PHP antes de habilitar a busca por configuração. O PHP continua como único executor das notificações e do cron de manutenção.
3. Para reversão imediata da busca desligar `NATIVE_SEARCH`. Para voltar todo o tráfego à origem, retirar a rota do Worker e manter o hostname público apontando ao PHP. Como esta etapa só lê dados, o retorno dispensa restaurar ou converter o banco.
4. Em etapa futura com escrita, antes do corte provar que o PHP lê os registros do Worker. Para trocar executor de job, parar o antigo e aguardar execução em andamento antes de ativar o novo. Para trocar webhook, manter a mesma URL pública e mudar o encaminhamento uma única vez para um executor com tratamento idempotente. Ao reverter, aplicar a mesma ordem no sentido inverso. Esta etapa não muda nenhum executor.

## Sessões nativas em desenvolvimento

O módulo `AuthState` armazena sessões opacas e limita tentativas com Durable Objects. Com o binding `AUTH_STATE` e a chave `APP_KEY` compatível com o PHP, o Worker atende sessão, login, logout e a leitura do próprio perfil. O código preserva os hashes MD5, p2 e p3 existentes e invalida o acesso se o hash da senha mudar. Os testes automatizados cobrem o protocolo de sessão com um armazenamento simulado.

O exemplo Wrangler ainda não provisiona esse binding. Para uma futura homologação isolada, a configuração do ambiente deve adicionar o binding `AUTH_STATE` para a classe `AuthState` e uma migração Durable Objects com `new_sqlite_classes: ["AuthState"]`. O cookie temporário `mdawiki_worker_session` não autentica rotas ainda atendidas pelo PHP. A ativação conjunta exige portar os fluxos autenticados restantes e testar o runtime real, a persistência e o pool no Cloudflare.

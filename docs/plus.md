# MDAWiki Plus

Aplique a migration [017_plus.sql](../migrations/017_plus.sql) no banco normalizado antes de publicar a API. Ela cadastra as opções de 3 e 12 meses com a venda desabilitada. A sessão e o login informam ao front se há cobertura no momento e quando ela muda.

## Contratação manual para teste

Substitua `123` pelo `users.id` da conta ativa. Use `plus-3m` ou `plus-12m`. Execute o bloco inteiro numa mesma conexão. Cada execução com uma conta e um plano válidos cria uma nova contratação manual de valor zero. Se os dados informados forem inválidos, o bloco não gravará linhas.

```sql
SET @plus_user_id = 123;
SET @plus_plan_code = 'plus-3m';

START TRANSACTION;

SELECT id FROM users WHERE id = @plus_user_id AND is_active = 1 FOR UPDATE;
SET @plus_approved_at = UTC_TIMESTAMP();

INSERT INTO plus_orders
    (user_id, plan_id, duration_months, amount_cents, currency, status, source, created_at, approved_at)
SELECT u.id, p.id, p.duration_months, 0, p.currency, 'approved', 'manual', @plus_approved_at, @plus_approved_at
FROM users u
JOIN plus_plans p ON p.code = CONVERT(@plus_plan_code USING utf8mb4) COLLATE utf8mb4_unicode_ci
WHERE u.id = @plus_user_id AND u.is_active = 1;

SET @plus_order_id = IF(ROW_COUNT() = 1, LAST_INSERT_ID(), NULL);

SELECT COALESCE(MAX(periods.ends_at), @plus_approved_at) INTO @plus_start
FROM plus_periods periods
JOIN plus_orders orders ON orders.user_id = periods.user_id AND orders.id = periods.order_id
WHERE periods.user_id = @plus_user_id AND periods.revoked_at IS NULL
  AND periods.ends_at > @plus_approved_at AND orders.status = 'approved';

INSERT INTO plus_periods (order_id, user_id, starts_at, ends_at)
SELECT id, user_id, @plus_start, DATE_ADD(@plus_start, INTERVAL duration_months MONTH)
FROM plus_orders
WHERE id = @plus_order_id;

SELECT order_id, user_id, starts_at, ends_at
FROM plus_periods WHERE order_id = @plus_order_id;

COMMIT;
```

Recarregue o MDAWiki com a conta logada e confira **Meu perfil → MDAWiki Plus**. Os horários do SQL são em UTC. A vigência inclui o horário de início e exclui o horário de fim. Uma compra antecipada começa no fim do último período válido, incluindo períodos já agendados.

Para revogar só a contratação de teste, substitua `456` pelo `order_id` retornado acima e execute:

```sql
UPDATE plus_periods periods
JOIN plus_orders orders ON orders.id = periods.order_id AND orders.user_id = periods.user_id
SET periods.revoked_at = UTC_TIMESTAMP()
WHERE periods.order_id = 456 AND orders.source = 'manual' AND periods.revoked_at IS NULL;
```

## Reverter a estrutura

Primeiro reverta a versão da API que consulta as tabelas. A remoção das tabelas apaga o histórico do Plus.

```sql
DROP TABLE IF EXISTS plus_periods;
DROP TABLE IF EXISTS plus_orders;
DROP TABLE IF EXISTS plus_plans;
```

## Checkout de teste

1. Aplique `migrations/019_plus_checkout.sql` no MySQL de dev, após a migration 017.
2. Configure o backend de dev com `APP_ENV=development`, `PLUS_CHECKOUT_ENABLED=true`, `PLUS_MP_TEST_TOKEN`, `PLUS_MP_COLLECTOR_ID` (ID do vendedor de teste), `PLUS_MP_WEBHOOK_SECRET` e `PLUS_MP_WEBHOOK_URL` (URL pública HTTPS terminando em `/v1/webhooks/mercado-pago`). Configure também `FRONTEND_URL` com o endereço do front de dev. Na aplicação Checkout Pro via Orders, ative o evento de Orders (tópico `orders_v2`) no modo de teste e cadastre a URL pública nessa configuração.
3. Configure `price_cents` e `is_available=1` em `plus_plans` apenas no banco de dev, para os planos que devem aparecer no checkout. Nenhum preço é definido pelo código.
4. Em **Meu perfil → Plus**, contrate com o comprador e os dados de teste do Mercado Pago. Ao retornar, use **Atualizar situação** para consultar o pedido e recarregar a vigência.

A API consulta a order no provedor e exige status `processed/accredited` e valor integral antes de conceder a vigência. Pedidos criados pela API de Preferences continuam no histórico, mas não são atualizados pelo webhook de Orders. O retorno do checkout serve para identificar o pedido na tela. Uma aprovação repetida não acrescenta outro período. O reembolso integral revoga o período daquele pedido, e os períodos seguintes mantêm as datas originais nesta etapa. Divergências, pagamentos duplicados diferentes para o mesmo pedido e estornos parciais ainda precisam de conferência manual.

Para tokens `APP_USR-`, a API exige que `/users/me` identifique o vendedor configurado e retorne a tag `test_user`. Em ambos os formatos de token, somente orders com ID de teste (`ORDTST`) são aceitas. Nunca use credenciais reais em dev.

### Cobranças reais via Mercado Pago Orders

Para abrir pagamentos reais, configure a API com:

```dotenv
PLUS_CHECKOUT_ENABLED=true
PLUS_MP_MODE=live
PLUS_MP_ACCESS_TOKEN=APP_USR-...
PLUS_MP_COLLECTOR_ID=ID_NUMERICO_DO_VENDEDOR_REAL
PLUS_MP_WEBHOOK_SECRET=ASSINATURA_SECRETA_DA_APLICACAO
PLUS_MP_WEBHOOK_URL=https://api.example.com/v1/webhooks/mercado-pago
FRONTEND_URL=https://wiki.example.com
```

Use o Access Token de **Produção** da aplicação Checkout Pro com Orders. No painel dessa aplicação, cadastre a URL do webhook em **URL de produção**, ative o evento **Order (Mercado Pago)** (`orders_v2`) e copie a assinatura secreta. Use uma URL pública HTTPS para receber o webhook e configure o endereço do front para os retornos do checkout. A API valida o vendedor e o valor ao consultar o pedido antes de conceder o benefício.

O modo `live` permite cobrar de verdade mesmo com `APP_ENV=development`. Para simulações, use `PLUS_MP_MODE=test` com `PLUS_MP_TEST_TOKEN` e os demais dados da integração de teste. Use bancos e URLs separados para os dois ambientes.

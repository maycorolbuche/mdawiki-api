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

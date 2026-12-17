import { createHmac, randomUUID } from "node:crypto";
import type { Connection, RowDataPacket } from "mysql2/promise";
import { AccountError } from "./account-session";
import { pageQuery } from "./page-relations";
import { equal } from "./password";

export interface CheckoutEnv {
  APP_ENV?: string;
  PLUS_CHECKOUT_ENABLED?: string;
  PLUS_MP_MODE?: string;
  PLUS_MP_ACCESS_TOKEN?: string;
  PLUS_MP_TEST_TOKEN?: string;
  PLUS_MP_WEBHOOK_SECRET?: string;
  PLUS_MP_COLLECTOR_ID?: string;
  PLUS_MP_WEBHOOK_URL?: string;
  FRONTEND_URL?: string;
}
type Remote = Record<string, unknown>;
type Transport = (path: string, body?: Remote, key?: string) => Promise<Remote>;

export function plusCheckout(db: Connection, config: CheckoutEnv, override?: Transport) {
  const mode = config.PLUS_MP_MODE ?? "test";
  const live = mode === "live";
  const token = (live ? config.PLUS_MP_ACCESS_TOKEN : config.PLUS_MP_TEST_TOKEN) ?? "";
  const secret = config.PLUS_MP_WEBHOOK_SECRET ?? "";
  const collector = config.PLUS_MP_COLLECTOR_ID ?? "";
  const source = live ? "mercado_pago_orders_live" : "mercado_pago_orders_test";
  let webhookHttps = false;
  try { webhookHttps = new URL(config.PLUS_MP_WEBHOOK_URL ?? "").protocol === "https:"; } catch { /* Unconfigured. */ }
  const enabled = /^(?:1|on|true|yes)$/i.test(config.PLUS_CHECKOUT_ENABLED ?? "") &&
    (live || (mode === "test" && (config.APP_ENV ?? "production") !== "production")) &&
    (live ? /^APP_USR-.+$/ : /^(?:TEST-|APP_USR-).+$/).test(token) && !!secret &&
    /^\d+$/.test(collector) && webhookHttps;
  const orderPattern = live ? /^ORD(?!TST)[A-Z0-9]{10,60}$/ : /^ORDTST[A-Z0-9]{10,60}$/;
  const signatureError = () => new AccountError(401, "invalid_signature", "Notificação inválida.");

  const request: Transport = override ?? (async (path, body, key) => {
    try {
      const headers: Record<string, string> = { Authorization: "Bearer " + token, "Content-Type": "application/json" };
      if (key) headers["X-Idempotency-Key"] = key;
      const response = await fetch("https://api.mercadopago.com" + path, {
        method: body ? "POST" : "GET", body: body ? JSON.stringify(body) : undefined,
        headers, redirect: "manual", signal: AbortSignal.timeout(12000),
      });
      if (!response.ok) throw new Error();
      const data: unknown = await response.json();
      if (!data || typeof data !== "object" || Array.isArray(data)) throw new Error();
      return data as Remote;
    } catch {
      throw new AccountError(502, "payment_provider_unavailable", "Não foi possível consultar o Mercado Pago. Tente novamente.");
    }
  });

  function required() {
    if (!enabled) throw new AccountError(503, "checkout_disabled", "O checkout está desabilitado.");
  }

  function matchesOrder(order: Remote, reference: string) {
    return typeof order.id === "string" && orderPattern.test(order.id) && order.external_reference === reference &&
      String(order.user_id ?? "") === collector && order.currency === "BRL" && order.type === "online";
  }

  function cents(value: unknown) {
    if (typeof value !== "number" && (typeof value !== "string" || !/^\s*[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?\s*$/i.test(value))) return NaN;
    return Math.round(Number(value) * 100);
  }

  async function applyLocked(order: RowDataPacket, remote: Remote) {
    const payment = remote.id as string;
    const status = remote.status;
    if (order.currency !== remote.currency || cents(remote.total_amount) !== Number(order.amount_cents) ||
      (order.payment_reference !== null && order.payment_reference !== payment)) return;
    if (status === "canceled" && order.status === "pending") {
      await pageQuery(db, "UPDATE plus_orders SET status = 'cancelled', payment_reference = ? WHERE id = ?", [payment, order.id]);
      return;
    }
    if (status === "refunded" && remote.status_detail === "refunded") {
      if (!["pending", "approved"].includes(order.status)) return;
      await pageQuery(db, "UPDATE plus_orders SET status = 'refunded', payment_reference = ? WHERE id = ?", [payment, order.id]);
      await pageQuery(db, "UPDATE plus_periods SET revoked_at = UTC_TIMESTAMP() WHERE order_id = ? AND revoked_at IS NULL", [order.id]);
      return;
    }
    if (order.status !== "pending" || status !== "processed" || remote.status_detail !== "accredited" ||
      cents(remote.total_paid_amount) !== Number(order.amount_cents)) return;
    await pageQuery(db, "UPDATE plus_orders SET status = 'approved', approved_at = UTC_TIMESTAMP(), payment_reference = ? WHERE id = ?",
      [payment, order.id]);
    await pageQuery(db, `INSERT INTO plus_periods (order_id, user_id, starts_at, ends_at)
      SELECT ?, ?, start_at, DATE_ADD(start_at, INTERVAL ? MONTH) FROM (
        SELECT GREATEST(UTC_TIMESTAMP(), COALESCE(MAX(v.ends_at), UTC_TIMESTAMP())) AS start_at
        FROM plus_periods v JOIN plus_orders o ON o.id = v.order_id
        WHERE v.user_id = ? AND v.revoked_at IS NULL AND o.status = 'approved'
      ) AS coverage`, [order.id, order.user_id, Number(order.duration_months), order.user_id]);
  }

  return {
    async dashboard(user: number) {
      const [plans] = enabled ? await pageQuery(db, `
        SELECT code, name, duration_months, price_cents, currency FROM plus_plans
        WHERE is_available = 1 AND price_cents > 0 AND currency = 'BRL' ORDER BY duration_months`, []) : [[]];
      const [orders] = await pageQuery(db, `SELECT o.id, p.name, o.duration_months, o.amount_cents, o.currency, o.status,
        o.created_at, v.starts_at, v.ends_at, v.revoked_at FROM plus_orders o JOIN plus_plans p ON p.id = o.plan_id
        LEFT JOIN plus_periods v ON v.order_id = o.id WHERE o.user_id = ? ORDER BY o.id DESC LIMIT 30`, [user]);
      return { plans, orders: orders.map(order => {
        for (const key of ["created_at", "starts_at", "ends_at", "revoked_at"]) {
          if (order[key] !== null) order[key] = order[key].replace(" ", "T") + "Z";
        }
        return order;
      }), test_mode: enabled && !live };
    },
    async start(user: number, email: string, code: unknown) {
      required();
      if (typeof code !== "string") throw new AccountError(422, "invalid_plan", "Selecione um plano disponível.");
      const [plans] = await pageQuery(db, `SELECT * FROM plus_plans WHERE code = ? COLLATE utf8mb4_unicode_ci
        AND is_available = 1 AND price_cents > 0 AND currency = 'BRL'`, [code]);
      const plan = plans[0];
      if (!plan) throw new AccountError(422, "invalid_plan", "Selecione um plano disponível.");
      if (!live && token.startsWith("APP_USR-")) {
        const seller = await request("/users/me");
        if (String(seller.id ?? "") !== collector || !Array.isArray(seller.tags) || !seller.tags.includes("test_user")) {
          throw new AccountError(503, "test_seller_required", "O checkout precisa de uma conta vendedora de teste.");
        }
      }
      const key = randomUUID();
      const reference = key.replaceAll("-", "");
      // Read the inserted ID while the MySQL transaction holds its physical connection.
      await db.beginTransaction();
      let id: string;
      try {
        await pageQuery(db, `INSERT INTO plus_orders (user_id, plan_id, duration_months, amount_cents, currency,
          status, source, checkout_reference, created_at) VALUES (?, ?, ?, ?, ?, 'pending', ?, ?, UTC_TIMESTAMP())`,
        [user, plan.id, plan.duration_months, plan.price_cents, plan.currency, source, reference]);
        const [inserted] = await pageQuery(db, "SELECT CAST(LAST_INSERT_ID() AS CHAR) AS id", []);
        id = inserted[0].id;
        await db.commit();
      } catch (failure) {
        await db.rollback();
        throw failure;
      }
      const back = (config.FRONTEND_URL || "https://mda.wiki.br").replace(/\/+$/, "") + "/p/plus?pedido=" + id;
      const amount = (Number(plan.price_cents) / 100).toFixed(2);
      const order = await request("/v1/orders", {
        type: "online", processing_mode: "manual", total_amount: amount, external_reference: reference,
        payer: { email }, items: [{ title: plan.name, quantity: 1, unit_price: amount }],
        config: { online: { success_url: back, pending_url: back, failure_url: back, auto_return: "all" } },
      }, key);
      const url = order.checkout_url;
      let validUrl = false;
      if (typeof url === "string") {
        try {
          const parsed = new URL(url);
          validUrl = parsed.protocol === "https:" && !parsed.username && !parsed.password && !parsed.port &&
            (parsed.hostname === "www.mercadopago.com.br" || (!live && parsed.hostname === "sandbox.mercadopago.com.br"));
        } catch { /* Invalid provider URL. */ }
      }
      if (!matchesOrder(order, reference) || !validUrl) {
        throw new AccountError(502, "checkout_unavailable", "Não foi possível abrir o checkout.");
      }
      await pageQuery(db, "UPDATE plus_orders SET payment_reference = ? WHERE id = ? AND payment_reference IS NULL", [order.id as string, id]);
      return { checkout_url: url };
    },
    async webhook(payment: string, requestId: string, signature: string) {
      required();
      if (!orderPattern.test(payment) || !/^[A-Za-z0-9_-]{1,128}$/.test(requestId)) throw signatureError();
      const headers = new Map(signature.split(",").map(pair => {
        const [name, value = ""] = pair.trim().split(/=(.*)/s, 2);
        return [name, value];
      }));
      const ts = headers.get("ts") ?? "";
      const digest = headers.get("v1") ?? "";
      if (!/^\d+$/.test(ts)) throw signatureError();
      const sign = (id: string) => createHmac("sha256", secret).update("id:" + id + ";request-id:" + requestId + ";ts:" + ts + ";").digest("hex");
      if (!equal(sign(payment), digest) && !equal(sign(payment.toLowerCase()), digest)) throw signatureError();
      const details = await request("/v1/orders/" + payment);
      const reference = details.external_reference;
      if (details.id !== payment || typeof reference !== "string" || !/^[a-f0-9]{32}$/.test(reference) ||
        !matchesOrder(details, reference)) return;
      const [orders] = await pageQuery(db, "SELECT id, user_id FROM plus_orders WHERE checkout_reference = ? AND source = ? COLLATE utf8mb4_unicode_ci",
        [reference, source]);
      if (!orders[0]) return;
      const order = orders[0];
      await db.beginTransaction();
      try {
        const [user] = await pageQuery(db, "SELECT id FROM users WHERE id = ? FOR UPDATE", [order.user_id]);
        if (user[0]) {
          const [locked] = await pageQuery(db, "SELECT * FROM plus_orders WHERE id = ? FOR UPDATE", [order.id]);
          if (locked[0]) await applyLocked(locked[0], details);
        }
        await db.commit();
      } catch (failure) {
        await db.rollback();
        throw failure;
      }
    },
  };
}

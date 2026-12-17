import assert from "node:assert/strict";
import { test } from "node:test";
import type { RowDataPacket } from "mysql2";
import { handle } from "../src/index";
import { DatabaseContractError } from "../src/database";

const api = "https://api.mda.wiki.br";
const env = {
  PHP_ORIGIN: "https://php.example.test",
  HYPERDRIVE: {} as Hyperdrive,
  ALLOWED_ORIGINS: "https://mda.wiki.br",
  MEDIA_PUBLIC_URL: api + "/media/",
  NATIVE_SEARCH: "true",
};

test("health preserves the PHP JSON and cache contract", async () => {
  const response = await handle(new Request(api + "/health/"), env);
  assert.equal(response.status, 200);
  assert.equal(response.headers.get("Cache-Control"), "no-store");
  assert.equal(response.headers.get("X-Content-Type-Options"), "nosniff");
  assert.deepEqual(await response.json(), {
    status: "ok", service: "mdawiki-api", version: "1", database: "not_checked",
  });
});

test("search escapes LIKE wildcards and preserves IDs, nulls, dates and pagination", async () => {
  const response = await handle(
    new Request(api + "/v1/search?q=" + encodeURIComponent(" ação%_! ") + "&limit=1&offset=2", {
      headers: { Origin: "https://mda.wiki.br" },
    }), env, () => { throw new Error("Unexpected PHP fallback"); }, {
      async query(like, limit, offset) {
        assert.deepEqual([like, limit, offset], ["%ação!%!_!!%", 2, 2]);
        return [
          { id: "9007199254740993", slug: "Ação", title: "Ação", updated_at: "2026-12-10 08:01:02",
            redirect_slug: null, redirect_title: null, description: null, image: "articles/ação.png" },
          { id: "8" },
        ] as RowDataPacket[];
      },
    });
  assert.equal(response.status, 200);
  assert.equal(response.headers.get("Vary"), "Origin");
  assert.equal(response.headers.get("Access-Control-Allow-Credentials"), "true");
  assert.deepEqual(await response.json(), {
    data: { items: [{ id: "9007199254740993", slug: "Ação", title: "Ação",
      updated_at: "2026-12-10 08:01:02", redirect_slug: null, redirect_title: null,
      description: "", image: api + "/media/articles/ação.png" }], next_offset: 3 },
  });
});

test("search rejects unapproved origins and malformed pagination before querying", async () => {
  const origin = await handle(new Request(api + "/v1/search", {
    headers: { Origin: "https://example.test" },
  }), env);
  assert.equal(origin.status, 403);
  assert.equal(origin.headers.get("Vary"), "Origin");
  assert.equal(origin.headers.get("Access-Control-Allow-Origin"), null);
  const pagination = await handle(new Request(api + "/v1/search?limit=01"), env);
  assert.equal(pagination.status, 422);
  assert.deepEqual(await pagination.json(), { error: {
    code: "invalid_search", message: "Busca ou paginação inválida.",
  } });
});

test("invalid MySQL schema stays a 503 even for an empty search", async () => {
  const response = await handle(new Request(api + "/v1/search"), env, fetch, {
    async query(_like, limit) {
      assert.equal(limit, 0);
      throw new DatabaseContractError();
    },
  });
  assert.equal(response.status, 503);
  assert.equal((await response.json() as { error: { code: string } }).error.code, "database_schema_mismatch");
});

test("failed native read returns to PHP and a later invocation can recover", async () => {
  const request = new Request(api + "/v1/search?q=teste");
  let reads = 0;
  let fallbacks = 0;
  const backend = { async query() {
    if (++reads === 1) throw new Error("unavailable");
    return [];
  } };
  const fallback = async () => { fallbacks++; return new Response("PHP"); };
  assert.equal(await (await handle(request, env, fallback, backend)).text(), "PHP");
  assert.deepEqual(await (await handle(request, env, fallback, backend)).json(),
    { data: { items: [], next_offset: null } });
  assert.equal(fallbacks, 1);
});

test("webhook is forwarded once with its method, body and signature", async () => {
  const path = "/v1/webhooks/mercado-pago?data_id=ORDER-7";
  const payload = '{"type":"order","data":{"id":"ORDER-7"}}';
  let calls = 0;
  const response = await handle(new Request(api + path, {
    method: "POST", body: payload,
    headers: { "X-Signature": "synthetic-test-signature", "Content-Type": "application/json" },
  }), env, async (input, init) => {
    calls++;
    assert.ok(input instanceof Request);
    assert.equal(input.url, env.PHP_ORIGIN + path);
    assert.equal(input.method, "POST");
    assert.equal(input.headers.get("X-Signature"), "synthetic-test-signature");
    assert.equal(await input.text(), payload);
    assert.equal(init?.redirect, "manual");
    return new Response(null, { status: 302, headers: { Location: api } });
  });
  assert.equal(calls, 1);
  assert.equal(response.status, 302);
  assert.equal(response.headers.get("Location"), api);
});

test("PHP session and CSRF headers pass through the Worker", async () => {
  const response = await handle(new Request(api + "/v1/auth/logout", {
    method: "POST", body: "{}",
    headers: { Cookie: "mdawiki_session=synthetic", "X-CSRF-Token": "test" },
  }), env, async input => {
    assert.ok(input instanceof Request);
    assert.equal(input.headers.get("Cookie"), "mdawiki_session=synthetic");
    assert.equal(input.headers.get("X-CSRF-Token"), "test");
    const headers = new Headers();
    headers.append("Set-Cookie", "mdawiki_session=; Path=/; Max-Age=0; HttpOnly");
    headers.append("Set-Cookie", "test_cookie=value; Path=/; Secure");
    return new Response("{}", { headers });
  });
  assert.deepEqual(response.headers.getSetCookie(), [
    "mdawiki_session=; Path=/; Max-Age=0; HttpOnly", "test_cookie=value; Path=/; Secure",
  ]);
});

test("media protects article files before reading R2 and preserves SVG response headers", async () => {
  const { serveMedia } = await import("../src/media");
  const reads: string[] = [];
  const get = async (key: string) => {
    reads.push(key);
    return { body: new Blob(["<svg/>"]).stream() } as R2ObjectBody;
  };
  const denied = await serveMedia("/media/articles/private.svg", { get }, async () => false, false);
  assert.equal(denied.status, 404);
  assert.deepEqual(reads, []);
  const invalid = await serveMedia("/media/articles/%2e%2e/assets/icon.svg", { get }, async () => true, false);
  assert.equal(invalid.status, 404);
  assert.deepEqual(reads, []);
  const allowed = await serveMedia("/media/articles/public.svg", { get }, async () => true, false);
  assert.equal(allowed.status, 200);
  assert.equal(allowed.headers.get("Content-Type"), "image/svg+xml");
  assert.equal(allowed.headers.get("X-Content-Type-Options"), "nosniff");
  assert.match(allowed.headers.get("Content-Security-Policy") ?? "", /^sandbox;/);
  assert.deepEqual(reads, ["articles/public.svg"]);
  assert.equal(await allowed.text(), "<svg/>");
});

// Run only with Wrangler bound to a disposable MySQL and local R2/DO.
import assert from "node:assert/strict";

const address = process.env.WORKER_FIXTURE_URL;
if (!address || new URL(address).hostname !== "127.0.0.1") throw new Error("Expected local Worker URL");
const origin = "https://site-staging.example.invalid";
let cookie = "";
let csrf = "";

async function call(path: string, method = "GET", body?: unknown, status = 200) {
  const headers = new Headers({ Origin: origin, Accept: "application/json" });
  if (cookie) headers.set("Cookie", cookie);
  if (body !== undefined) {
    headers.set("Content-Type", "application/json");
    headers.set("X-CSRF-Token", csrf);
  }
  const response = await fetch(address + path, { method, headers,
    body: body === undefined ? undefined : JSON.stringify(body) });
  const data = await response.json() as { data?: Record<string, any>; error?: unknown };
  assert.equal(response.status, status, path + " " + JSON.stringify(data));
  assert.equal(response.headers.get("Access-Control-Allow-Origin"), origin, path);
  const incomingCookie = response.headers.getSetCookie()[0];
  if (incomingCookie) cookie = incomingCookie.split(";")[0];
  return (data.data ?? data) as Record<string, any>;
}

await call("/health");
const session = await call("/v1/auth/session");
assert.equal(session.user, null);
csrf = session.csrf_token;
const login = await call("/v1/auth/login", "POST", { email: "new@fixture.invalid", password: "Alterada!12" });
assert.equal(login.user.EMAIL, "new@fixture.invalid");
csrf = login.csrf_token;
assert.equal((await call("/v1/profile")).EMAIL, "new@fixture.invalid");
const draft = { title: "Rota Runtime", source: "# Exercício\n\nTexto da API.", base_version: "" };
const preview = await call("/v1/pages/Rota-Runtime/preview", "POST", draft);
assert.match(preview.html, /id="exercicio"/);
const page = await call("/v1/pages/Rota-Runtime", "PUT", draft);
assert.equal(page.revision, 1);
assert.equal((await call("/v1/pages/Rota-Runtime/editor")).base_version, page.base_version);
assert.equal((await call("/v1/pages/Rota-Runtime/history")).revisions[0].id, 1);
assert.equal((await call("/v1/view/Rota-Runtime")).is_public, true);
assert.equal((await call("/v1/visits", "POST", { slug: "Rota-Runtime" })).counted, true);
assert.equal((await call("/v1/visits", "POST", { slug: "Rota-Runtime" })).counted, false);
await call("/v1/pages/Rota-Runtime/comments", "POST", { body: "Comentário no runtime local." });
assert.equal((await call("/v1/pages/Rota-Runtime/comments")).items.length, 1);
await call("/v1/admin/pages", "GET", undefined, 403);
const logout = await call("/v1/auth/logout", "POST", {});
assert.equal(logout.user, null);
await call("/v1/profile", "GET", undefined, 401);
console.log("Worker HTTP runtime with MySQL, Durable Objects, CSRF and session rotation passed");

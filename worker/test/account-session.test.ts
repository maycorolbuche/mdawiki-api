import assert from "node:assert/strict";
import { test } from "node:test";
import type { Connection } from "mysql2/promise";
import { AccountError, openSession } from "../src/account-session";
import type { AuthState, SessionState } from "../src/auth-state";
import { passwordHash, verifyPassword } from "../src/password";

const key = "mdawiki test-key reference fixture 2026";
const password = "Senha-Árvore-8!";
const p2 = "p2$e4591a65b3ed9fe53253da041e3e4";
const p3 = "p3$0123456789abcdef0123456789abcdef$c7d9bf05251f594107a856c4b3897d8232534930dffd9690ef155739e0944386";

test("p2 and p3 match PBKDF2 vectors for existing database passwords", async () => {
  assert.equal(await passwordHash(password, 71, key), p2);
  assert.equal(await passwordHash(password, 71, key, "0123456789abcdef0123456789abcdef"), p3);
  assert.equal(await verifyPassword(password, 71, key, p3), true);
  assert.equal(await verifyPassword(password, 72, key, p3), false);
});

test("session login rotates cookie and CSRF, rate limits attempts, and revokes stale credentials", async () => {
  const sessions = new Map<string, SessionState>();
  const attempts = new Map<string, number>();
  const namespace = {
    getByName(id: string) {
      return {
        async open() { return sessions.get(id) ?? null; },
        async create(value: SessionState) { sessions.set(id, value); },
        async consume() { return sessions.delete(id); },
        async attempt(max: number) {
          const next = (attempts.get(id) ?? 0) + 1;
          attempts.set(id, next);
          return next <= max;
        },
      };
    },
  } as unknown as DurableObjectNamespace<AuthState>;
  const env = { APP_KEY: key, AUTH_STATE: namespace, MEDIA_PUBLIC_URL: "https://wiki.test/media" };
  const account = { ID: 71, EMAIL: "viewer@wiki.test", ATIVO: "S", role: "admin", SENHA: p2, FOTO: null };
  const db = {
    async query(sql: string) {
      if (sql.startsWith("UPDATE users")) return [{ affectedRows: 1 }];
      return [[{ ...account }]];
    },
  } as unknown as Connection;
  const request = (cookie = "", csrf = "") => new Request("https://api.wiki.test/v1/auth/session", {
    headers: { Cookie: cookie, "X-CSRF-Token": csrf, "CF-Connecting-IP": "192.0.2.1" },
  });
  const initial = await openSession(db, env, request());
  const guest = await initial.snapshot();
  assert.equal(guest.user, null);
  const firstCookie = initial.cookie?.split(";")[0];
  assert.ok(firstCookie);
  const invalid = await openSession(db, env, request(firstCookie, "invalid"));
  await assert.rejects(invalid.login({ email: account.EMAIL, password }), { code: "csrf_failed" });

  const login = await openSession(db, env, request(firstCookie, guest.csrf_token));
  const result = await login.login({ email: account.EMAIL, password, remember: true });
  assert.deepEqual(result.plus, { active: true, expires_at: null, refresh_after_seconds: null });
  assert.equal(result.first_login, true);
  assert.notEqual(result.csrf_token, guest.csrf_token);
  assert.equal(sessions.size, 1);
  assert.match(login.cookie ?? "", /HttpOnly; SameSite=None; Secure; Max-Age=2592000/);
  const newCookie = login.cookie?.split(";")[0];
  assert.ok(newCookie);
  const authed = await openSession(db, env, request(newCookie, result.csrf_token));
  const profile = await authed.profile();
  assert.equal(profile.ID, 71);
  assert.equal("SENHA" in profile, false);

  account.SENHA = p3;
  await assert.rejects(authed.profile(), { code: "login_required" });
  const logout = await authed.logout({});
  assert.equal(logout.user, null);
  assert.equal(sessions.size, 1);
  attempts.set([...attempts.keys()][0], 20);
  const limited = await openSession(db, env, request(authed.cookie?.split(";")[0], logout.csrf_token));
  await assert.rejects(limited.login({ email: account.EMAIL, password }),
    (error: unknown) => error instanceof AccountError && error.status === 429);
});

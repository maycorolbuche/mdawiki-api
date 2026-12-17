import { randomBytes } from "node:crypto";
import { Buffer } from "node:buffer";
import type { Connection, ResultSetHeader, RowDataPacket } from "mysql2/promise";
import type { AuthState, EmailChange, SessionState } from "./auth-state";
import { equal, passwordFingerprint, passwordHash, verifyPassword } from "./password";

export class AccountError extends Error {
  constructor(readonly status: number, readonly code: string, message: string,
    readonly context: Record<string, unknown> = {}) { super(message); }
}

export interface AccountConfig {
  APP_KEY?: string;
  SESSION_SECURE?: string;
  MEDIA_PUBLIC_URL?: string;
  AUTH_STATE: DurableObjectNamespace<AuthState>;
}

function nowSeconds() { return Math.floor(Date.now() / 1000); }
function randomId() { return randomBytes(32).toString("hex"); }
function utc(value: Date) { return value.toISOString().slice(0, 19).replace("T", " "); }
export function localTime(value: Date) {
  const parts = Object.fromEntries(new Intl.DateTimeFormat("en-GB", {
    timeZone: "America/Sao_Paulo", year: "numeric", month: "2-digit", day: "2-digit",
    hour: "2-digit", minute: "2-digit", second: "2-digit", hourCycle: "h23",
  }).formatToParts(value).map(part => [part.type, part.value]));
  return `${parts.year}-${parts.month}-${parts.day} ${parts.hour}:${parts.minute}:${parts.second}`;
}

async function readAccount(db: Connection, field: "id" | "email", value: string | number) {
  const predicate = field === "id" ? "id = ?" : "email = (CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci)";
  const [rows] = await db.query<RowDataPacket[]>(`
    SELECT id AS ID, email AS EMAIL, password_hash AS SENHA, public_id AS PUBLIC_ID,
      name AS NOME, display_name AS APELIDO, role, CASE role WHEN 'reader' THEN 0 WHEN 'admin' THEN 5 ELSE 1 END AS NIVEL,
      avatar_filename AS FOTO, birth_date AS DATA_NASC, city AS CIDADE, state_code AS ESTADO,
      club AS CLUBE, association AS ASSOCIACAO, club_type AS TIPO_CLUBE, biography AS BIOGRAFIA,
      created_at AS DT_CADASTRO, updated_at AS DT_ALTERACAO, CASE WHEN is_active = 1 THEN 'S' ELSE 'N' END AS ATIVO
    FROM users WHERE ${predicate} LIMIT 2`, [typeof value === "string" ? Buffer.from(value) : value]);
  return rows.length === 1 ? rows[0] : null;
}

async function plusStatus(db: Connection, user: RowDataPacket) {
  if (user.role === "admin") return { active: true, expires_at: null, refresh_after_seconds: null };
  const now = new Date();
  const timestamp = utc(now);
  const [periods] = await db.query<RowDataPacket[]>(`
    SELECT periods.starts_at, periods.ends_at FROM plus_periods periods
    JOIN plus_orders orders ON orders.user_id = periods.user_id AND orders.id = periods.order_id
    WHERE periods.user_id = ? AND periods.revoked_at IS NULL AND periods.ends_at > ?
      AND orders.status = 'approved' AND orders.approved_at <= ?
    ORDER BY periods.starts_at, periods.ends_at`, [user.ID, timestamp, timestamp]);
  let covered: string | null = null;
  let nextStart: string | null = null;
  for (const period of periods) {
    if (period.starts_at > (covered ?? timestamp)) {
      nextStart = period.starts_at;
      break;
    }
    if (covered === null || period.ends_at > covered) covered = period.ends_at;
  }
  const next = covered ?? nextStart;
  const iso = (time: string) => time.replace(" ", "T") + "+00:00";
  return { active: covered !== null, expires_at: covered === null ? null : iso(covered),
    refresh_after_seconds: next ? Math.floor(Date.parse(iso(next)) / 1000) - Math.floor(now.getTime() / 1000) : null };
}

export async function openSession(db: Connection, env: AccountConfig, request: Request) {
  const name = "mdawiki_session";
  const cookie = new RegExp("(?:^|;\\s*)" + name + "=(w1_[a-f0-9]{64})(?:;|$)").exec(request.headers.get("Cookie") ?? "")?.[1];
  const namespace = env.AUTH_STATE;
  const stub = (key: string) => namespace.getByName(key);
  const saved = cookie ? await stub(cookie).open() : null;
  let id = saved && cookie ? cookie : null;
  let state: SessionState = saved ?? { csrf: randomId() };
  let setCookie: string | undefined;
  const secure = env.SESSION_SECURE === "true" || (env.SESSION_SECURE !== "false" && new URL(request.url).protocol === "https:");

  async function rotate(session: SessionState, remember = 0) {
    const old = id;
    const fresh = "w1_" + randomId();
    await stub(fresh).create(session);
    if (old && !await stub(old).consume()) {
      await stub(fresh).consume();
      throw new AccountError(409, "session_changed", "A sessão mudou. Atualize a página e tente novamente.");
    }
    id = fresh;
    state = session;
    setCookie = `${name}=${id}; Path=/; HttpOnly; SameSite=${secure ? "None" : "Lax"}${secure ? "; Secure" : ""}${remember > 0 ? "; Max-Age=" + remember : ""}`;
  }

  async function current() {
    if (!state.userId || !state.expires || state.expires < nowSeconds()) return null;
    const user = await readAccount(db, "id", state.userId);
    return user?.ATIVO === "S" && user.SENHA && equal(state.fingerprint ?? "", passwordFingerprint(user.SENHA)) ? user : null;
  }

  function profile(user: RowDataPacket): Record<string, unknown> {
    const { SENHA: _password, FOTO: file, ...fields } = user;
    const filename = file?.split("/").at(-1);
    const base = env.MEDIA_PUBLIC_URL?.replace(/\/+$/, "");
    return { ...fields, photo: filename && base ? base + "/users/" + encodeURIComponent(filename) : null };
  }

  async function snapshot(user?: RowDataPacket | null) {
    if (!id) await rotate(state);
    if (user === undefined) user = await current();
    return { user: user ? profile(user) : null, csrf_token: state.csrf, plus: user ? await plusStatus(db, user) : null };
  }

  async function enforceWrite(body: Record<string, unknown>, auth = true) {
    if (!saved || !equal(state.csrf, request.headers.get("X-CSRF-Token") ?? "")) {
      throw new AccountError(403, "csrf_failed", "Sessão expirada. Atualize a página e tente novamente.");
    }
    const ip = request.headers.get("CF-Connecting-IP") ?? "unknown";
    if (!auth) {
      if (!await stub("rate:write:" + passwordFingerprint(ip)).attempt(100)) {
        throw new AccountError(429, "rate_limited", "Muitas tentativas. Tente novamente mais tarde.");
      }
      return;
    }
    const account = typeof body.email === "string" ? body.email.toLowerCase() : ip;
    if (!await stub("rate:auth:" + passwordFingerprint(ip)).attempt(20) ||
      !await stub("rate:account:" + passwordFingerprint(account)).attempt(20)) {
      throw new AccountError(429, "rate_limited", "Muitas tentativas. Tente novamente mais tarde.");
    }
  }

  async function login(body: Record<string, unknown>) {
    await enforceWrite(body);
    const email = body.email;
    const password = body.password ?? "";
    if (typeof email !== "string" || Buffer.byteLength(email) > 150 ||
      !/^[^\s@]+@[^\s@.]+(?:\.[^\s@.]+)+$/.test(email)) {
      throw new AccountError(422, "invalid_email", "Informe um e-mail válido.");
    }
    if (typeof password !== "string" || Buffer.byteLength(password) > 1024) {
      throw new AccountError(422, "invalid_password", "Senha inválida.");
    }
    const key = env.APP_KEY ?? "";
    const user = await readAccount(db, "email", email.toLowerCase());
    if (user && /^p[23]\$/.test(user.SENHA) && Buffer.byteLength(key) < 32) {
      throw new AccountError(503, "auth_not_configured", "Configure APP_KEY na API para habilitar as contas.");
    }
    if (!user || !await verifyPassword(password, Number(user.ID), key, user.SENHA)) {
      throw new AccountError(401, "invalid_credentials", "E-mail ou senha inválidos. Se você ainda precisa cadastrar uma senha, use a opção de redefinição.");
    }
    if (user.ATIVO !== "S") throw new AccountError(403, "inactive_account", "Ative sua conta pelo código enviado por e-mail.");
    if (Buffer.byteLength(key) < 32) {
      throw new AccountError(503, "auth_not_configured", "Configure APP_KEY na API para habilitar as contas.");
    }
    if (!/^p[23]\$/.test(user.SENHA)) {
      const hash = await passwordHash(password, Number(user.ID), key);
      const [result] = await db.query<ResultSetHeader>(
        "UPDATE users SET password_hash = ? WHERE id = ? AND password_hash = ?", [hash, user.ID, user.SENHA]);
      if (result.affectedRows !== 1) throw new AccountError(409, "login_retry", "Tente entrar novamente.");
      user.SENHA = hash;
    }
    const values = [localTime(new Date()), user.ID];
    const update = "UPDATE users SET has_logged_in = 1, last_seen_at = ? WHERE id = ?";
    const [first] = await db.query<ResultSetHeader>(update + " AND COALESCE(has_logged_in, 0) = 0", values);
    if (first.affectedRows === 0) await db.query(update, values);
    const remember = body.remember === true;
    const data = await snapshot(user);
    await rotate({ csrf: randomId(), userId: Number(user.ID), fingerprint: passwordFingerprint(user.SENHA),
      expires: nowSeconds() + (remember ? 2592000 : 43200) }, remember ? 2592000 : 0);
    return { ...data, csrf_token: state.csrf, first_login: first.affectedRows === 1 };
  }

  async function requireUser() {
    const user = await current();
    if (!user) throw new AccountError(401, "login_required", "Entre na sua conta para continuar.");
    return user;
  }
  return {
    snapshot, login, enforceWrite, requireUser,
    emailChange: state.emailChange,
    async beginEmailChange(change: EmailChange) {
      return id ? stub(id).beginEmailChange(change) : false;
    },
    async forgetEmailChange(hash: string) {
      if (id) await stub(id).forgetEmailChange(hash);
    },
    async trackVisit(page: string, save: (time: number) => Promise<void>) {
      if (!id) return false;
      const stateStore = stub(id);
      const marker = randomId();
      const time = nowSeconds();
      if (!await stateStore.reserveVisit(page, marker, time)) return false;
      try {
        await save(time);
        return true;
      } catch (failure) {
        await stateStore.releaseVisit(page, marker);
        throw failure;
      }
    },
    async enforceAi(userId: number) {
      if (!await stub("rate:ai:" + userId).attempt(10, 60)) {
        throw new AccountError(429, "rate_limited", "Muitas tentativas. Tente novamente mais tarde.");
      }
    },
    async enforceMedia(userId: number) {
      if (!await stub("rate:media:" + userId).attempt(20, 3600)) {
        throw new AccountError(429, "rate_limited", "Muitas tentativas. Tente novamente mais tarde.");
      }
    },
    async refreshPassword(hash: string) {
      const remaining = (state.expires ?? nowSeconds()) - nowSeconds();
      await rotate({ ...state, csrf: randomId(), fingerprint: passwordFingerprint(hash), emailChange: undefined },
        remaining > 43200 ? remaining : 0);
    },
    async viewer() {
      const user = await current();
      return user ? profile(user) : null;
    },
    async logout(body: Record<string, unknown>) {
      await enforceWrite(body);
      await rotate({ csrf: randomId() });
      return snapshot(null);
    },
    async profile() { return profile(await requireUser()); },
    get cookie() { return setCookie; },
  };
}

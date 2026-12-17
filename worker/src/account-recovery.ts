import { Buffer } from "node:buffer";
import { randomBytes, randomInt } from "node:crypto";
import type { Connection, ResultSetHeader } from "mysql2/promise";
import { AccountError, localTime } from "./account-session";
import { encodePathSegment } from "./article-html";
import { passwordFingerprint, passwordHash } from "./password";
import { pageQuery } from "./page-relations";
import type { wikiMail } from "./wiki-mail";
import { emailAddresses } from "./smtp";

type Body = Record<string, unknown>;
type SecurityMail = Pick<ReturnType<typeof wikiMail>, "security" | "event">;
interface Config { frontend: string; key: string; mail: SecurityMail }
const generic = { message: "Se houver uma conta correspondente, você receberá um e-mail com as instruções." };

export function accountEmail(value: unknown) {
  if (typeof value !== "string" || Buffer.byteLength(value) > 150 || emailAddresses(value)[0] !== value) {
    throw new AccountError(422, "invalid_email", "Informe um e-mail válido.");
  }
  return value.toLowerCase();
}

export function accountPassword(body: Body) {
  const value = body.password ?? "";
  if (typeof value !== "string" || Buffer.byteLength(value) > 1024 || [...value].length < 6 ||
    /[\uD800-\uDFFF]/u.test(value) || !/\p{Lu}/u.test(value) || !/\p{Nd}/u.test(value) || !/[\p{P}\p{S}]/u.test(value)) {
    throw new AccountError(422, "invalid_password", "Use pelo menos 6 caracteres, com uma letra maiúscula, um número e um símbolo.");
  }
  if (value !== body.password_confirmation) {
    throw new AccountError(422, "password_mismatch", "A confirmação de senha está diferente.");
  }
  return value;
}

function keyOrThrow(key: string) {
  if (Buffer.byteLength(key) < 32) throw new AccountError(503, "auth_not_configured", "Configure APP_KEY na API para habilitar as contas.");
  return key;
}

async function transaction<T>(db: Connection, run: () => Promise<T>) {
  await db.beginTransaction();
  try {
    const data = await run();
    await db.commit();
    return data;
  } catch (error) {
    await db.rollback();
    throw error;
  }
}

async function accountByEmail(db: Connection, email: string) {
  const [rows] = await pageQuery(db, "SELECT id, email, is_active FROM users WHERE email = ? COLLATE utf8mb4_unicode_ci LIMIT 2 FOR UPDATE", [email]);
  return rows.length === 1 ? rows[0] : null;
}

function affected(value: unknown) {
  return (value as ResultSetHeader).affectedRows;
}

async function issueActivation(db: Connection, userId: number, email: string, config: Config, subject: string) {
  const [previous] = await pageQuery(db, "SELECT token_hash FROM user_activations WHERE user_id = ?", [userId]);
  await pageQuery(db, "DELETE FROM user_activations WHERE user_id = ?", [userId]);
  for (let attempt = 0; attempt < 10; attempt++) {
    const code = String(randomInt(0, 1_000_000)).padStart(6, "0");
    const hash = passwordFingerprint(code);
    if (hash === previous[0]?.token_hash) continue;
    try {
      await pageQuery(db, "INSERT INTO user_activations (user_id, token_hash, expires_at) VALUES (?, ?, ?)",
        [userId, hash, localTime(new Date(Date.now() + 86400 * 1000))]);
    } catch (failure) {
      if (!(failure instanceof Error) || !("errno" in failure) || failure.errno !== 1062) throw failure;
      continue;
    }
    await config.mail.security(email, subject, "Use este código para ativar sua conta.", code,
      config.frontend + "/p/ativar-conta?code=" + code + "&email=" + encodePathSegment(email));
    return;
  }
  throw new AccountError(503, "activation_code_unavailable", "Tente solicitar um código novamente.");
}

export async function resendActivation(db: Connection, body: Body, config: Config) {
  const email = accountEmail(body.email);
  await transaction(db, async () => {
    const user = await accountByEmail(db, email);
    if (user && Number(user.is_active) === 0) {
      await issueActivation(db, user.id, email, config, "Código de ativação MDAWiki");
    }
  });
  return generic;
}

export async function activateAccount(db: Connection, body: Body, config: Config) {
  const code = typeof body.code === "string" ? body.code : "";
  const email = /^[0-9]{6}$/.test(code) ? accountEmail(body.email) : null;
  const token = passwordFingerprint(code);
  const invalid = () => new AccountError(422, "invalid_code", "Código inválido ou expirado. Solicite outro código.");
  const [activations] = await pageQuery(db, "SELECT user_id FROM user_activations WHERE token_hash = ?", [token]);
  if (!activations[0]) throw invalid();
  const id = Number(activations[0].user_id);
  const actor = await transaction(db, async () => {
    const [accounts] = await pageQuery(db, "SELECT is_active, email, name, public_id FROM users WHERE id = ? FOR UPDATE", [id]);
    const user = accounts[0];
    if (!user || (email !== null && user.email.toLowerCase() !== email) || Number(user.is_active) !== 0) throw invalid();
    const now = localTime(new Date());
    const [consumed] = await pageQuery(db, `DELETE FROM user_activations
      WHERE user_id = ? AND token_hash = ? AND expires_at > ?`, [id, token, now]);
    if (affected(consumed) !== 1) throw invalid();
    await pageQuery(db, "UPDATE users SET is_active = 1, updated_at = ? WHERE id = ?", [now, id]);
    return user;
  });
  await config.mail.event("user", "update", actor.name || actor.email, { NOME: actor.name }, {
    "E-mail": actor.email, Ativo: "S",
  }, actor.public_id ? "/u/" + encodePathSegment(actor.public_id) : undefined);
  return { message: "Conta ativada. Você já pode entrar." };
}

export async function forgotPassword(db: Connection, body: Body, config: Config) {
  const email = accountEmail(body.email);
  const token = randomBytes(32).toString("hex");
  const tokenHash = passwordFingerprint(token);
  const user = await transaction(db, async () => {
    const account = await accountByEmail(db, email);
    if (!account || Number(account.is_active) !== 1) return null;
    await pageQuery(db, "DELETE FROM user_password_resets WHERE user_id = ?", [account.id]);
    await pageQuery(db, `INSERT INTO user_password_resets (user_id, token_hash, expires_at)
      VALUES (?, ?, CURRENT_TIMESTAMP + INTERVAL 1 HOUR)`, [account.id, tokenHash]);
    return account;
  });
  if (user) {
    const url = config.frontend + "/p/redefinir-senha?email=" + encodePathSegment(user.email) + "&token=" + token;
    try {
      await config.mail.security(user.email, "Redefinir senha MDAWiki",
        "Use o link para redefinir sua senha. Ele expira em uma hora.", undefined, url);
    } catch (failure) {
      await pageQuery(db, "DELETE FROM user_password_resets WHERE user_id = ? AND token_hash = ?", [user.id, tokenHash]);
      if (!(failure instanceof AccountError) || !["mail_delivery_failed", "mail_not_configured"].includes(failure.code)) throw failure;
    }
  }
  return generic;
}

export async function resetPassword(db: Connection, body: Body, config: Config) {
  const email = accountEmail(body.email);
  const password = accountPassword(body);
  const invalid = () => new AccountError(422, "invalid_token", "Link inválido ou expirado.");
  if (typeof body.token !== "string" || !/^[a-f0-9]{64}$/.test(body.token)) throw invalid();
  const token = passwordFingerprint(body.token);
  await transaction(db, async () => {
    const user = await accountByEmail(db, email);
    if (!user || Number(user.is_active) !== 1) throw invalid();
    const [consumed] = await pageQuery(db, `DELETE FROM user_password_resets
      WHERE user_id = ? AND token_hash = ? AND expires_at > CURRENT_TIMESTAMP`, [user.id, token]);
    if (affected(consumed) !== 1) throw invalid();
    const hash = await passwordHash(password, Number(user.id), keyOrThrow(config.key), randomBytes(16).toString("hex"));
    await pageQuery(db, "UPDATE users SET password_hash = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?", [hash, user.id]);
  });
  return { message: "Senha redefinida. Entre com a nova senha." };
}

const displayNameForbidden = /[<>\p{Extended_Pictographic}\p{Emoji_Presentation}\p{Co}\p{Cc}\p{Cf}\uFE0F\u20E3]/gu;

export async function withEmailLock<T>(db: Connection, email: string,
  busy: () => AccountError, work: () => Promise<T>) {
  return transaction(db, async () => {
    const [instance] = await pageQuery(db, "SELECT DATABASE() AS name", []);
    const key = "mdawiki-register-" + passwordFingerprint(instance[0].name + ":" + email).slice(0, 40);
    const [locks] = await pageQuery(db, "SELECT GET_LOCK(?, 5) AS acquired", [key]);
    if (Number(locks[0]?.acquired) !== 1) throw busy();
    try {
      return await work();
    } finally {
      // Keep acquisition and release inside the transaction pinned to the same connection.
      await pageQuery(db, "SELECT RELEASE_LOCK(?)", [key]);
    }
  });
}

export async function registerAccount(db: Connection, body: Body, config: Config) {
  const email = accountEmail(body.email);
  const password = accountPassword(body);
  const name = typeof body.name === "string" ? body.name.replace(/^[ \t\n\r\0\v]+|[ \t\n\r\0\v]+$/g, "") : "";
  if ([...name].length < 2 || [...name].length > 150) throw new AccountError(422, "invalid_name", "Informe seu nome.");
  const key = keyOrThrow(config.key);
  const result = await withEmailLock(db, email,
    () => new AccountError(503, "registration_busy", "Tente cadastrar novamente em alguns instantes."), async () => {
      // A locking read also waits for the committed result of a previous registration.
      const [existing] = await pageQuery(db, "SELECT id FROM users WHERE email = ? COLLATE utf8mb4_unicode_ci LIMIT 1 FOR UPDATE", [email]);
      if (existing.length) throw new AccountError(409, "email_exists", "Este e-mail já possui cadastro.");
      const publicId = randomBytes(16).toString("hex");
      const display = [...email.split("@")[0].replace(displayNameForbidden, "")].slice(0, 50).join("").trim() || "Usuário";
      await pageQuery(db, `INSERT INTO users (email, name, password_hash, display_name, public_id, is_active, created_at)
        VALUES (?, ?, '', ?, ?, 0, ?)`, [email, name, display, publicId, localTime(new Date())]);
      const [inserted] = await pageQuery(db, "SELECT LAST_INSERT_ID() AS id", []);
      const id = Number(inserted[0].id);
      await pageQuery(db, "UPDATE users SET password_hash = ? WHERE id = ?", [await passwordHash(password, id, key), id]);
      await issueActivation(db, id, email, config, "Ative sua conta MDAWiki");
      return { publicId, display };
    });
  await config.mail.event("user", "new", name, { NOME: name },
    { "Nome de exibição": result.display, "E-mail": email, Ativo: "N" }, "/u/" + result.publicId);
  return { message: "Cadastro criado. Confira seu e-mail para ativar a conta." };
}

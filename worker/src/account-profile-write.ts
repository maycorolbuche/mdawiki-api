import { Buffer } from "node:buffer";
import { randomBytes } from "node:crypto";
import type { Connection, ResultSetHeader } from "mysql2/promise";
import { AccountError, localTime, type openSession } from "./account-session";
import { accountEmail, accountPassword, withEmailLock } from "./account-recovery";
import { pageQuery } from "./page-relations";
import { phpTrim } from "./page-templates";
import { equal, passwordFingerprint, passwordHash, verifyPassword } from "./password";
import type { wikiMail } from "./wiki-mail";

type Session = Awaited<ReturnType<typeof openSession>>;
const allowed = {
  NOME: ["name", 150], APELIDO: ["display_name", 50], CIDADE: ["city", 150], ESTADO: ["state_code", 2],
  CLUBE: ["club", 50], ASSOCIACAO: ["association", 50], TIPO_CLUBE: ["club_type", 50],
  BIOGRAFIA: ["biography", 10000], DATA_NASC: ["birth_date", 10],
} as const;

export async function updateProfile(db: Connection, session: Session, body: Record<string, unknown>,
  mail: Pick<ReturnType<typeof wikiMail>, "event">) {
  const user = await session.requireUser();
  const sets: string[] = [];
  const values: (string | null)[] = [];
  for (const [field, [column, limit]] of Object.entries(allowed)) {
    if (!Object.hasOwn(body, field)) continue;
    const raw = body[field] ?? "";
    if (typeof raw !== "string" || [...raw].length > limit || /[\uD800-\uDFFF]/u.test(raw)) {
      throw new AccountError(422, "invalid_profile", "Campo inválido: " + field);
    }
    const value = field === "APELIDO" ? raw.trim() : phpTrim(raw);
    if (field === "APELIDO") {
      if (/[<>\p{Extended_Pictographic}\p{Emoji_Presentation}\p{Co}\p{Cc}\p{Cf}\uFE0F\u20E3]/u.test(value)) {
        throw new AccountError(422, "invalid_display_name", "O nome de exibição deve ser texto, sem emojis ou tags HTML.");
      }
      if (!value) throw new AccountError(422, "invalid_display_name", "Informe o nome de exibição.");
    }
    if (field === "TIPO_CLUBE" && value && !["pathfinders", "adventurers"].includes(value)) {
      throw new AccountError(422, "invalid_profile", "Tipo de clube inválido.");
    }
    if (field === "DATA_NASC" && value) {
      const date = /^\d{4}-\d{2}-\d{2}$/.test(value) ? new Date(value + "T00:00:00Z") : new Date(NaN);
      if (value.startsWith("0000") || Number.isNaN(date.getTime()) || date.toISOString().slice(0, 10) !== value) {
        throw new AccountError(422, "invalid_date", "Data de nascimento inválida.");
      }
    }
    if (field === "NOME" && [...value].length < 2) throw new AccountError(422, "invalid_name", "Informe seu nome.");
    sets.push(column + " = ?");
    values.push((field === "DATA_NASC" || field === "TIPO_CLUBE") && !value ? null : value);
  }
  if (sets.length) {
    await pageQuery(db, "UPDATE users SET " + sets.join(", ") + ", updated_at = ? WHERE id = ?",
      [...values, localTime(new Date()), user.ID]);
    const profile = await session.profile();
    await mail.event("user", "update", String(profile.NOME || profile.EMAIL), profile,
      { "Nome de exibição": profile.APELIDO, "E-mail": profile.EMAIL }, profile.PUBLIC_ID ? "/u/" + profile.PUBLIC_ID : undefined);
    return profile;
  }
  return session.profile();
}

export async function changePassword(db: Connection, session: Session, body: Record<string, unknown>, key: string) {
  const user = await session.requireUser();
  const password = accountPassword(body);
  const current = body.current_password;
  if (Buffer.byteLength(key) < 32) throw new AccountError(503, "auth_not_configured", "Configure APP_KEY na API para habilitar as contas.");
  if (typeof current !== "string" || Buffer.byteLength(current) > 1024 ||
    !await verifyPassword(current, Number(user.ID), key, user.SENHA)) {
    throw new AccountError(422, "invalid_current_password", "Senha atual incorreta.");
  }
  const hash = await passwordHash(password, Number(user.ID), key, randomBytes(16).toString("hex"));
  await db.beginTransaction();
  try {
    const [updated] = await pageQuery(db, `UPDATE users SET password_hash = ?, updated_at = CURRENT_TIMESTAMP
      WHERE id = ? AND is_active = 1 AND password_hash = ?`, [hash, user.ID, user.SENHA]);
    if ((updated as unknown as ResultSetHeader).affectedRows !== 1) {
      throw new AccountError(409, "password_changed", "A senha foi alterada. Entre novamente.");
    }
    await pageQuery(db, "DELETE FROM user_password_resets WHERE user_id = ?", [user.ID]);
    await db.commit();
  } catch (failure) {
    await db.rollback();
    throw failure;
  }
  await session.refreshPassword(hash);
  return { ...await session.snapshot(), message: "Senha alterada." };
}


export async function changeEmail(db: Connection, session: Session, body: Record<string, unknown>,
  mail: ReturnType<typeof wikiMail>) {
  const user = await session.requireUser();
  const email = accountEmail(body.email);
  const code = body.code ?? "";
  const pending = session.emailChange;
  const id = Number(user.ID);
  const fingerprint = passwordFingerprint(user.SENHA);
  const now = Math.floor(Date.now() / 1000);
  if (email === String(user.EMAIL).toLowerCase()) {
    throw new AccountError(422, "email_unchanged", "Informe um e-mail diferente do atual.");
  }
  if (code === "") {
    if (pending && pending.sentAt > now - 60) throw new AccountError(429, "email_change_wait",
      "Aguarde um minuto antes de solicitar outro código.");
    const [taken] = await pageQuery(db, "SELECT id FROM users WHERE email = ? COLLATE utf8mb4_unicode_ci LIMIT 1", [email]);
    if (taken.length) throw new AccountError(409, "email_exists", "Este e-mail já possui cadastro.");
    const fresh = randomBytes(16).toString("hex");
    const codeHash = passwordFingerprint(fresh);
    if (!await session.beginEmailChange({ userId: id, oldEmail: user.EMAIL, newEmail: email,
      fingerprint, codeHash, sentAt: now })) {
      throw new AccountError(429, "email_change_wait", "Aguarde um minuto antes de solicitar outro código.");
    }
    try {
      await mail.security(email, "Confirmar alteração de e-mail no MDAWiki",
        "Use este código para confirmar seu novo e-mail. Ele expira em 15 minutos.", fresh);
    } catch (failure) {
      await session.forgetEmailChange(codeHash);
      throw failure;
    }
    return { message: "Enviamos um código para o novo e-mail. Informe-o para confirmar a alteração." };
  }
  if (typeof code !== "string" || !/^[a-f0-9]{32}$/.test(phpTrim(code)) || !pending ||
    pending.userId !== id || pending.oldEmail !== user.EMAIL || pending.newEmail !== email ||
    pending.fingerprint !== fingerprint || pending.sentAt <= now - 900 ||
    !equal(pending.codeHash, passwordFingerprint(phpTrim(code)))) {
    throw new AccountError(422, "invalid_email_change_code", "Código inválido ou expirado. Solicite um novo código se necessário.");
  }
  await withEmailLock(db, email,
    () => new AccountError(503, "email_change_busy", "Tente confirmar novamente em alguns instantes."), async () => {
      const [taken] = await pageQuery(db, "SELECT id FROM users WHERE email = ? COLLATE utf8mb4_unicode_ci LIMIT 1 FOR UPDATE", [email]);
      if (taken.length) throw new AccountError(409, "email_exists", "Este e-mail já possui cadastro.");
      const [update] = await pageQuery(db, `UPDATE users SET email = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?
        AND email = ? COLLATE utf8mb4_unicode_ci AND password_hash = ? COLLATE utf8mb4_unicode_ci AND is_active = 1`, [email, id, user.EMAIL, user.SENHA]);
      if ((update as unknown as ResultSetHeader).affectedRows !== 1) {
        throw new AccountError(409, "email_change_conflict", "Os dados da conta mudaram. Solicite um novo código.");
      }
      await pageQuery(db, "DELETE FROM user_password_resets WHERE user_id = ?", [id]);
    });
  await session.forgetEmailChange(pending.codeHash);
  return { ...await session.snapshot(), message: "E-mail alterado." };
}

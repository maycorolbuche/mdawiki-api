import type { Connection, RowDataPacket } from "mysql2/promise";
import { AccountError } from "./account-session";
import { encodePathSegment } from "./article-html";
import { pageAddress } from "./page-address";
import { pageQuery } from "./page-relations";
import { phpTrim } from "./page-templates";

const select = `SELECT c.*, COALESCE(NULLIF(u.display_name, ''), u.name, c.author_name) AS author,
  u.avatar_filename AS FOTO, CASE WHEN u.is_active = 1 THEN u.public_id END AS profile_id,
  CASE WHEN parent.deleted_at IS NOT NULL THEN 'Comentário excluído'
    ELSE COALESCE(NULLIF(pu.display_name, ''), pu.name, parent.author_name) END AS reply_to
  FROM page_comments c LEFT JOIN users u ON u.id = c.user_id
  LEFT JOIN page_comments parent ON parent.id = c.parent_id LEFT JOIN users pu ON pu.id = parent.user_id`;

function commentId(id: string | null) {
  if (id !== null && !/^[1-9][0-9]{0,18}$/.test(id)) {
    throw new AccountError(422, "invalid_comment_id", "Identificador de comentário inválido.");
  }
  return id;
}

function date(time: string | null) {
  return time === null ? null : time.replace(" ", "T") + "Z";
}

export function profilePhoto(media: string, file: string | null) {
  if (!file) return null;
  return media.replace(/\/+$/, "") + "/users/" + encodePathSegment(file.split("/").at(-1) ?? "");
}

export async function activePlus(db: Connection, users: Iterable<string | number | null>) {
  const ids = [...new Set([...users].filter(Boolean).map(String))];
  const active = new Set<string>();
  const now = new Date().toISOString().slice(0, 19).replace("T", " ");
  for (let start = 0; start < ids.length; start += 500) {
    const chunk = ids.slice(start, start + 500);
    const [paid] = await pageQuery(db, `SELECT u.id FROM users u
      WHERE u.id IN (${chunk.map(() => "?").join(",")}) AND u.is_active = 1 AND (u.role = 'admin' OR EXISTS (
        SELECT 1 FROM plus_periods periods JOIN plus_orders orders
          ON orders.user_id = periods.user_id AND orders.id = periods.order_id
        WHERE periods.user_id = u.id AND periods.revoked_at IS NULL AND periods.starts_at <= ?
          AND periods.ends_at > ? AND orders.status = 'approved' AND orders.approved_at <= ?
      ))`, [...chunk, now, now, now]);
    for (const row of paid) active.add(String(row.id));
  }
  return active;
}

function present(row: RowDataPacket, viewer: Record<string, unknown> | null, active: Set<string>, media: string) {
  const deleted = row.deleted_at !== null;
  const owner = viewer !== null && String(viewer.ID) === String(row.user_id);
  return {
    id: String(row.id), author: deleted ? null : row.author,
    photo: deleted ? null : profilePhoto(media, row.FOTO), profile_id: deleted ? null : row.profile_id,
    plus: !deleted && active.has(String(row.user_id)), reply_to: deleted ? null : row.reply_to,
    body: deleted ? null : row.body, deleted, edited: !deleted && row.edited_at !== null,
    created_at: date(row.created_at), can_edit: !deleted && owner,
    can_delete: !deleted && (owner || viewer?.role === "admin"),
  };
}

async function commentPage(db: Connection, slug: string, lock = false) {
  const { identifier } = pageAddress(slug);
  const [rows] = await pageQuery(db, `SELECT p.id, p.slug, p.title FROM pages p WHERE p.identifier = ?
    AND p.is_searchable = 1 AND CHAR_LENGTH(p.identifier) > 1 AND p.kind NOT IN ('system', 'image')
    AND NOT EXISTS (SELECT 1 FROM page_redirects r JOIN pages target ON target.id = r.target_page_id WHERE r.page_id = p.id)` +
    (lock ? " FOR UPDATE" : ""), [identifier]);
  if (!rows[0]) throw new AccountError(404, "page_not_found", "Artigo não encontrado.");
  return rows[0];
}

export async function listComments(db: Connection, slug: string, query: URLSearchParams,
  viewer: Record<string, unknown> | null, media: string) {
  const page = await commentPage(db, slug);
  const before = commentId(query.get("before"));
  const focus = commentId(query.get("comment"));
  const [targets] = focus ? await pageQuery(db, `SELECT COALESCE(thread_id, id) AS root FROM page_comments
    WHERE page_id = ? AND id = CAST(? AS UNSIGNED) AND deleted_at IS NULL`, [page.id, focus]) : [[]];
  const [rows] = await pageQuery(db, select + ` WHERE c.page_id = ? AND c.thread_id IS NULL
    AND (c.deleted_at IS NULL OR EXISTS (SELECT 1 FROM page_comments r WHERE r.thread_id = c.id AND r.deleted_at IS NULL))` +
    (before ? " AND c.id < CAST(? AS UNSIGNED)" : "") + " ORDER BY c.id DESC LIMIT 16",
  before ? [page.id, before] : [page.id]);
  const next = rows.length > 15 ? String(rows[14].id) : null;
  const roots = rows.slice(0, 15);
  const target = targets[0];
  if (target && !roots.some(root => String(root.id) === String(target.root))) {
    const [selected] = await pageQuery(db, select + " WHERE c.page_id = ? AND c.id = ?", [page.id, target.root]);
    if (selected[0]) roots.unshift(selected[0]);
  }
  if (!roots.length) return { items: [], next: null };
  const ids = roots.map(root => root.id as string | number);
  const [replies] = await pageQuery(db, select +
    ` WHERE c.thread_id IN (${ids.map(() => "?").join(",")})
      AND (c.deleted_at IS NULL OR EXISTS (SELECT 1 FROM page_comments child WHERE child.parent_id = c.id AND child.deleted_at IS NULL))
      ORDER BY c.id`, ids);
  const active = await activePlus(db, [...roots, ...replies].map(row => row.user_id));
  const grouped = new Map<string, ReturnType<typeof present>[]>();
  for (const reply of replies) {
    const thread = String(reply.thread_id);
    const group = grouped.get(thread) ?? [];
    group.push(present(reply, viewer, active, media));
    grouped.set(thread, group);
  }
  return { items: roots.map(root => ({ ...present(root, viewer, active, media),
    replies: grouped.get(String(root.id)) ?? [] })), next };
}

export async function adminComments(db: Connection, query: URLSearchParams, user: Record<string, unknown>) {
  if (user.role !== "admin") throw new AccountError(403, "permission_denied", "Acesso restrito a administradores.");
  const before = commentId(query.get("before"));
  const [rows] = await pageQuery(db, `SELECT c.id, c.body, c.history, c.created_at, c.edited_at, c.deleted_at,
    COALESCE(NULLIF(u.display_name, ''), u.name, c.author_name) AS author,
    p.slug, COALESCE(p.title, c.page_title) AS title FROM page_comments c
    LEFT JOIN users u ON u.id = c.user_id LEFT JOIN pages p ON p.id = c.page_id` +
    (before ? " WHERE c.id < CAST(? AS UNSIGNED)" : "") + " ORDER BY c.id DESC LIMIT 26", before ? [before] : []);
  return { next: rows.length > 25 ? String(rows[24].id) : null, items: rows.slice(0, 25).map(row => ({
    ...row, id: String(row.id), history: (typeof row.history === "string" ? JSON.parse(row.history) : row.history) ?? [],
    created_at: date(row.created_at), edited_at: date(row.edited_at), deleted_at: date(row.deleted_at),
  })) };
}

interface CommentEvent {
  action: "new" | "update" | "delete";
  id: string;
  page: { slug: string; title: string };
  actor: Record<string, unknown>;
  body: string;
  previous: string | null;
  replyRecipient: string | null;
}

function inputCommentId(value: unknown) {
  if (value == null) return null;
  if (typeof value === "number" && Number.isSafeInteger(value)) return commentId(String(value));
  if (typeof value === "string") return commentId(value);
  throw new AccountError(422, "invalid_comment_id", "Identificador de comentário inválido.");
}

export async function writeComment(db: Connection, slug: string, body: Record<string, unknown>,
  actor: Record<string, unknown>) {
  const action = body.action ?? "new";
  if (action !== "new" && action !== "update" && action !== "delete") {
    throw new AccountError(422, "invalid_action", "Ação inválida.");
  }
  let text = action === "delete" || typeof body.body !== "string" ? "" : phpTrim(body.body);
  if (action !== "delete" && (!text || [...text].length > 4000 || /[\uD800-\uDFFF]/u.test(text))) {
    throw new AccountError(422, "invalid_comment", "Escreva um comentário de até 4.000 caracteres.");
  }
  const actorId = Number(actor.ID);
  let id: string;
  let event: CommentEvent | null = null;
  await db.beginTransaction();
  try {
    const page = await commentPage(db, slug, true);
    let recipient: string | null = null;
    let previous: string | null = null;
    const findComment = async (input: unknown) => {
      const [rows] = await pageQuery(db, `SELECT * FROM page_comments WHERE page_id = ?
        AND id = CAST(? AS UNSIGNED) AND deleted_at IS NULL FOR UPDATE`, [page.id, inputCommentId(input)]);
      if (!rows[0]) throw new AccountError(404, "comment_not_found", "Comentário não encontrado.");
      return rows[0];
    };
    if (action === "new") {
      await pageQuery(db, "SELECT id FROM users WHERE id = ? FOR UPDATE", [actorId]);
      const [recent] = await pageQuery(db, `SELECT COUNT(*) AS total FROM page_comments
        WHERE user_id = ? AND created_at >= UTC_TIMESTAMP() - INTERVAL 1 MINUTE`, [actorId]);
      if (Number(recent[0]?.total) >= 5) {
        throw new AccountError(429, "comment_rate_limit", "Aguarde um minuto para publicar outro comentário.");
      }
      const parent = body.parent_id == null ? null : await findComment(body.parent_id);
      if (parent && Number(parent.user_id) !== actorId) {
        const [users] = await pageQuery(db, "SELECT email FROM users WHERE id = ? AND is_active = 1", [parent.user_id]);
        recipient = users[0]?.email ?? null;
      }
      await pageQuery(db, `INSERT INTO page_comments (page_id, page_title, user_id, author_name, parent_id, thread_id, body, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())`, [
        page.id, page.title || page.slug, actorId, String(actor.APELIDO || actor.NOME),
        parent?.id ?? null, parent?.thread_id ?? parent?.id ?? null, text,
      ]);
      const [inserted] = await pageQuery(db, "SELECT CAST(LAST_INSERT_ID() AS CHAR) AS id", []);
      id = inserted[0].id;
    } else {
      const existing = await findComment(body.id);
      id = String(existing.id);
      if (Number(existing.user_id) !== actorId && !(action === "delete" && actor.role === "admin")) {
        throw new AccountError(403, "permission_denied", "Você não pode alterar este comentário.");
      }
      previous = existing.body;
      if (action === "delete") {
        text = existing.body;
        await pageQuery(db, "UPDATE page_comments SET deleted_at = UTC_TIMESTAMP() WHERE id = CAST(? AS UNSIGNED)", [id]);
      } else if (previous !== text) {
        const history = (typeof existing.history === "string" ? JSON.parse(existing.history) : existing.history) ?? [];
        history.push({ comment: previous, datetime: date(existing.edited_at ?? existing.created_at) });
        await pageQuery(db, `UPDATE page_comments SET body = ?, history = ?, edited_at = UTC_TIMESTAMP()
          WHERE id = CAST(? AS UNSIGNED)`, [text, JSON.stringify(history), id]);
      }
    }
    if (action !== "update" || previous !== text) {
      event = { action, id, page: { slug: page.slug, title: page.title || page.slug }, actor,
        body: text, previous, replyRecipient: recipient };
    }
    await db.commit();
  } catch (failure) {
    await db.rollback();
    throw failure;
  }
  return { id, event };
}

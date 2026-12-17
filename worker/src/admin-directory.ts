import type { Connection } from "mysql2/promise";
import { AccountError, localTime } from "./account-session";
import { profilePhoto } from "./page-comments";
import { pageQuery } from "./page-relations";
import { phpTrim } from "./page-templates";

export const noCategory = `p.kind NOT IN ('image', 'system') AND p.slug NOT LIKE '@%'
  AND p.source REGEXP '[^[:space:]]'
  AND NOT EXISTS (SELECT 1 FROM page_categories c WHERE c.page_id = p.id)
  AND NOT EXISTS (SELECT 1 FROM page_categories c WHERE c.category_id = p.id)
  AND NOT EXISTS (SELECT 1 FROM page_redirects r WHERE r.page_id = p.id)`;
const sourceLength = "CHAR_LENGTH(TRIM(REPLACE(REPLACE(REPLACE(COALESCE(p.source, ''), CHAR(9), ' '), CHAR(10), ' '), CHAR(13), ' ')))";
type Id = string | number;
type Args = (string | number | null)[];
type Body = Record<string, unknown>;

export function adminGuard(actor: Body) {
  if (actor.role !== "admin") throw new AccountError(403, "permission_denied", "Acesso restrito a administradores.");
}
export function positiveId(input: unknown) {
  if (typeof input === "number" && Number.isSafeInteger(input) && input > 0) return String(input);
  const value = typeof input === "string" ? phpTrim(input) : "";
  return /^\+?[1-9][0-9]{0,18}$/.test(value) && BigInt(value) <= 9223372036854775807n ? BigInt(value).toString() : null;
}
function pageIndex(query: URLSearchParams) {
  return Number(positiveId(query.get("page")) ?? 1);
}
export function like(query: URLSearchParams, limit: number) {
  const term = [...phpTrim(query.get("q") ?? "")].slice(0, limit).join("");
  return term ? "%" + term.replace(/[!%_]/g, character => "!" + character) + "%" : "";
}

export async function adminTransaction<T>(db: Connection, run: () => Promise<T>) {
  await db.beginTransaction();
  try {
    const result = await run();
    await db.commit();
    return result;
  } catch (failure) {
    await db.rollback();
    throw failure;
  }
}

async function grid(db: Connection, query: URLSearchParams, from: string, filters: string[], args: Args,
  columns: string, order: string, size: number, maxPage = Infinity) {
  const where = filters.length ? " WHERE " + filters.join(" AND ") : "";
  const [count] = await pageQuery(db, "SELECT COUNT(*) AS total FROM " + from + where, args);
  const total = Number(count[0].total);
  const page = Math.min(pageIndex(query), maxPage, Math.max(1, Math.ceil(total / size)));
  const [items] = await pageQuery(db, `SELECT ${columns} FROM ${from}${where} ORDER BY ${order} LIMIT ? OFFSET ?`,
    [...args, size, (page - 1) * size]);
  return { total, page, page_size: size, items };
}

export async function adminPages(db: Connection, query: URLSearchParams) {
  const filters: string[] = [];
  const args: Args = [];
  const pattern = like(query, 250);
  if (query.get("uncategorized") === "1") filters.push(noCategory);
  if (pattern) {
    filters.push("(p.title LIKE (? COLLATE utf8mb4_unicode_ci) ESCAPE '!' OR p.slug LIKE (? COLLATE utf8mb4_bin) ESCAPE '!')");
    args.push(pattern, pattern);
  }
  const content = query.get("content");
  if (content === "yes") filters.push(sourceLength + " > 0");
  if (content === "no") filters.push(sourceLength + " = 0");
  const result = await grid(db, query, "pages p", filters, args,
    "p.id, p.slug, COALESCE(NULLIF(p.title, ''), p.slug) AS title, " + sourceLength + " AS characters", "title, p.id", 30);
  const ids = result.items.map(item => item.id as Id);
  const categories = new Map<string, { slug: string; title: string }[]>();
  if (ids.length) {
    const [tags] = await pageQuery(db, `SELECT c.page_id, p.slug, COALESCE(NULLIF(p.title, ''), p.slug) AS title
      FROM page_categories c JOIN pages p ON p.id = c.category_id
      WHERE c.page_id IN (${ids.map(() => "?").join(",")}) ORDER BY c.position, c.id`, ids);
    for (const tag of tags) {
      const id = String(tag.page_id);
      const group = categories.get(id) ?? [];
      group.push({ slug: tag.slug, title: tag.title });
      categories.set(id, group);
    }
  }
  return { ...result, items: result.items.map(item => ({ ...item, categories: categories.get(String(item.id)) ?? [] })) };
}

export async function removePage(db: Connection, body: Body) {
  const id = positiveId(body.id);
  if (!id) throw new AccountError(422, "invalid_page", "Página inválida.");
  return adminTransaction(db, async () => {
    const [pages] = await pageQuery(db, "SELECT identifier FROM pages WHERE id = ? FOR UPDATE", [id]);
    if (!pages[0]) throw new AccountError(404, "page_not_found", "Página não encontrada.");
    await pageQuery(db, `INSERT INTO page_missing_links (page_id, href, position, fragment, link_text)
      SELECT page_id, ?, position, fragment, link_text FROM page_links WHERE target_page_id = ? AND page_id <> ?`,
    ["/" + pages[0].identifier, id, id]);
    for (const table of ["page_includes", "page_redirects"]) {
      await pageQuery(db, `INSERT INTO page_rebuild_queue (page_id)
        SELECT DISTINCT page_id FROM ${table} WHERE target_page_id = ? AND page_id <> ?
        ON DUPLICATE KEY UPDATE queued_at = CURRENT_TIMESTAMP`, [id, id]);
      await pageQuery(db, `DELETE FROM ${table} WHERE target_page_id = ?`, [id]);
    }
    await pageQuery(db, "DELETE FROM page_categories WHERE category_id = ?", [id]);
    await pageQuery(db, "DELETE FROM page_links WHERE target_page_id = ?", [id]);
    for (const table of ["page_categories", "page_external_links", "page_headings", "page_includes", "page_links",
      "page_images", "page_missing_links", "page_rebuild_queue", "page_redirects", "page_revisions",
      "page_templates", "page_videos", "page_visits"]) {
      await pageQuery(db, `DELETE FROM ${table} WHERE page_id = ?`, [id]);
    }
    await pageQuery(db, "DELETE FROM pages WHERE id = ?", [id]);
    return { removed: true };
  });
}

export async function adminImages(db: Connection, query: URLSearchParams, level: number) {
  const field = query.get("sort") === "size" ? "f.size_bytes" : "i.created_at";
  const direction = query.get("direction") === "asc" ? "ASC" : "DESC";
  const result = await grid(db, query, "images i LEFT JOIN files f ON f.id = i.file_id", [], [],
    "i.id, i.slug, i.title, i.created_at, i.meta, i.access_level_id, f.size_bytes, f.mime_type, f.storage_key",
    `(${field} IS NULL), ${field} ${direction}, i.id ${direction}`, 24);
  return { ...result, items: result.items.map(row => {
    const { meta, storage_key, access_level_id, ...item } = row;
    const data = (typeof meta === "string" ? JSON.parse(meta) : meta) ?? {};
    return { ...item, width: data.width ?? null, height: data.height ?? null,
      extension: data.extension ?? (storage_key ? storage_key.split(".").at(-1) : null),
      has_file: storage_key !== null, is_public: Number(access_level_id) <= level };
  }) };
}

export async function adminUsers(db: Connection, query: URLSearchParams, media: string) {
  const filters: string[] = [];
  const args: Args = [];
  const pattern = like(query, 150);
  if (pattern) {
    filters.push("(" + ["name", "display_name", "email"]
      .map(field => field + " LIKE (? COLLATE utf8mb4_unicode_ci) ESCAPE '!'").join(" OR ") + ")");
    args.push(pattern, pattern, pattern);
  }
  if (query.get("photo") === "yes") filters.push("NULLIF(TRIM(avatar_filename), '') IS NOT NULL");
  if (query.get("photo") === "no") filters.push("NULLIF(TRIM(avatar_filename), '') IS NULL");
  const role = query.get("role");
  if (role && ["admin", "user", "reader"].includes(role)) {
    filters.push("role = ? COLLATE utf8mb4_unicode_ci"); args.push(role);
  }
  if (query.get("status") === "active") filters.push("is_active = 1");
  if (query.get("status") === "inactive") filters.push("COALESCE(is_active, 0) <> 1");
  const sort = query.get("sort") === "created_at" ? "created_at" : "COALESCE(NULLIF(name, ''), display_name, email)";
  const direction = query.get("direction") === "desc" ? "DESC" : "ASC";
  const result = await grid(db, query, "users", filters, args,
    "id, name, display_name, email, created_at, public_id, is_active, role, NULLIF(TRIM(avatar_filename), '') AS FOTO",
    `${sort} ${direction}, id ${direction}`, 30, 100000);
  return { ...result, items: result.items.map(({ FOTO, ...user }) => ({ ...user, photo: profilePhoto(media, FOTO) })) };
}

export async function changeUser(db: Connection, actor: Body, body: Body, storage?: Pick<R2Bucket, "delete">) {
  const id = positiveId(body.id);
  const action = body.action;
  const role = typeof body.role === "string" ? body.role : "";
  if (!id || (action !== "delete" && action !== "role") || (action === "role" && !["reader", "user", "admin"].includes(role))) {
    throw new AccountError(422, "invalid_user_action", "Usuário ou papel inválido.");
  }
  if (String(actor.ID) === id) {
    throw new AccountError(403, "self_user_change", "Você não pode excluir sua própria conta nem alterar seu próprio papel.");
  }
  return adminTransaction(db, async () => {
    const [users] = await pageQuery(db, "SELECT id, avatar_filename FROM users WHERE id = ? FOR UPDATE", [id]);
    if (!users[0]) throw new AccountError(404, "user_not_found", "Usuário não encontrado.");
    if (action === "role") await pageQuery(db, "UPDATE users SET role = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?", [role, id]);
    else {
      const avatar = users[0].avatar_filename;
      await pageQuery(db, "DELETE FROM users WHERE id = ?", [id]);
      if (storage && avatar && !/[/\\\x00-\x1f\x7f]/.test(avatar) && avatar !== "." && avatar !== "..") {
        const [owners] = await pageQuery(db, "SELECT id FROM users WHERE avatar_filename = ? COLLATE utf8mb4_unicode_ci LIMIT 1 FOR UPDATE", [avatar]);
        if (owners.length === 0) {
          const object = "users/" + avatar;
          const [files] = await pageQuery(db, "SELECT id FROM files WHERE storage_key = ? FOR UPDATE", [object]);
          const file = files[0];
          const [references] = file ? await pageQuery(db, `SELECT id FROM images WHERE file_id = ?
            UNION ALL SELECT id FROM image_revisions WHERE file_id = ? LIMIT 1`, [file.id, file.id]) : [[]];
          if (!references.length) {
            if (file) await pageQuery(db, "DELETE FROM files WHERE id = ?", [file.id]);
            await storage.delete(object);
          }
        }
      }
    }
    return { id: Number(id), deleted: action === "delete" };
  });
}

const iso = (date: string | null) => date === null ? null : date.replace(" ", "T") + "Z";

export async function adminSubscribers(db: Connection, query: URLSearchParams) {
  const value = query.get("after");
  const after = value === null || phpTrim(value) === "0" ? "0" : positiveId(value);
  if (after === null) throw new AccountError(422, "invalid_cursor", "Posição inválida.");
  const active = `(COALESCE(u.is_active, 0) = 1 AND (u.role = 'admin'
    OR (period.revoked_at IS NULL AND period.ends_at > UTC_TIMESTAMP() AND selected_order.status = 'approved')))`;
  const visibility = query.get("status") === "former" ? `NOT COALESCE(${active}, 0) AND period.order_id IS NOT NULL` : active;
  const [rows] = await pageQuery(db, `SELECT u.id, u.public_id, u.name, u.display_name, u.email, u.is_active, u.role,
    period.order_id, period.starts_at, period.ends_at, period.revoked_at, selected_order.status AS order_status
    FROM users u LEFT JOIN plus_periods period ON period.order_id = (
      SELECT p.order_id FROM plus_periods p JOIN plus_orders o ON o.id = p.order_id AND o.user_id = p.user_id
      WHERE p.user_id = u.id AND p.starts_at <= UTC_TIMESTAMP() AND o.approved_at <= UTC_TIMESTAMP()
        AND (p.revoked_at IS NULL OR p.revoked_at > GREATEST(p.starts_at, o.approved_at))
      ORDER BY (p.revoked_at IS NULL AND p.ends_at > UTC_TIMESTAMP() AND o.status = 'approved') DESC,
        COALESCE(LEAST(p.ends_at, p.revoked_at), p.ends_at) DESC, p.order_id DESC LIMIT 1
    ) LEFT JOIN plus_orders selected_order ON selected_order.id = period.order_id AND selected_order.user_id = u.id
    WHERE u.id > ? AND ${visibility} ORDER BY u.id LIMIT 51`, [after]);
  const items = rows.slice(0, 50).map(row => {
    const lifetime = row.role === "admin" && !!row.is_active;
    return { id: Number(row.id), public_id: row.public_id, is_active: !!row.is_active,
      name: row.display_name || row.name, email: row.email, lifetime,
      order_id: row.order_id === null ? null : String(row.order_id),
      starts_at: lifetime ? null : iso(row.starts_at),
      ends_at: lifetime ? null : iso(row.revoked_at === null || row.revoked_at > row.ends_at ? row.ends_at : row.revoked_at),
      editable: !lifetime && !!row.is_active && row.revoked_at === null && row.order_status === "approved" };
  });
  return { items, next: rows.length > 50 ? items[49].id : null };
}

function brazilDate(value: unknown) {
  const invalid = () => new AccountError(422, "invalid_subscription_dates", "Informe a data e a hora de início e término.");
  if (typeof value !== "string" || !/^[1-9]\d{3}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/.test(value)) throw invalid();
  const civil = Date.parse(value + "Z");
  if (!Number.isFinite(civil)) throw invalid();
  let utc = civil;
  for (let attempt = 0; attempt < 3; attempt++) {
    const local = localTime(new Date(utc)).replace(" ", "T");
    if (local === value) return new Date(utc).toISOString().slice(0, 19).replace("T", " ");
    utc += civil - Date.parse(local + "Z");
  }
  throw invalid();
}

export async function updateSubscriber(db: Connection, body: Body) {
  const user = positiveId(body.user_id);
  const order = body.order_id;
  if (!user || typeof order !== "string" || !/^[1-9][0-9]{0,19}$/.test(order)) {
    throw new AccountError(422, "invalid_subscription", "Informe uma vigência válida.");
  }
  const start = brazilDate(body.starts_at);
  const end = brazilDate(body.ends_at);
  if (end <= start) throw new AccountError(422, "invalid_subscription_dates", "O término deve ser posterior ao início.");
  return adminTransaction(db, async () => {
    const [accounts] = await pageQuery(db, "SELECT role, is_active FROM users WHERE id = ? FOR UPDATE", [user]);
    const [periods] = await pageQuery(db, `SELECT p.starts_at, p.ends_at, p.revoked_at, o.status
      FROM plus_periods p JOIN plus_orders o ON o.id = p.order_id AND o.user_id = p.user_id
      WHERE p.user_id = ? AND p.order_id = CAST(? AS UNSIGNED) FOR UPDATE`, [user, order]);
    const account = accounts[0];
    const period = periods[0];
    if (!account?.is_active || account.role === "admin" || !period || period.revoked_at !== null || period.status !== "approved") {
      throw new AccountError(409, "subscription_not_editable", "Esta vigência não está disponível para edição.");
    }
    if (body.original_starts_at !== iso(period.starts_at) || body.original_ends_at !== iso(period.ends_at)) {
      throw new AccountError(409, "subscription_changed", "A vigência mudou. Atualize a lista e tente novamente.");
    }
    await pageQuery(db, "UPDATE plus_periods SET starts_at = ?, ends_at = ? WHERE order_id = CAST(? AS UNSIGNED) AND user_id = ?",
      [start, end, order, user]);
    return { updated: true };
  });
}

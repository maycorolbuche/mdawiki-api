import { Buffer } from "node:buffer";
import type { Connection } from "mysql2/promise";
import { AccountError } from "./account-session";
import { adminTransaction, positiveId } from "./admin-directory";
import { managedMediaKey, mediaContentType, validMediaKey } from "./media";
import { pageQuery } from "./page-relations";
import { writePage } from "./page-write";

type Bucket = Pick<R2Bucket, "get" | "head" | "list" | "delete">;
type Body = Record<string, unknown>;
type Id = string | number;
interface Configuration { frontend: string; media: string; level: number }

const fileRows = `SELECT f.id, f.storage_key AS media_key, f.size_bytes,
  (SELECT COUNT(*) FROM image_revisions r WHERE r.file_id = f.id) AS revisions,
  (SELECT COUNT(*) FROM images i WHERE i.file_id = f.id) AS images,
  (SELECT COUNT(DISTINCT m.page_id) FROM page_images m
    WHERE m.image_id IN (SELECT i.id FROM images i WHERE i.file_id = f.id)
      OR m.image_id IN (SELECT r.image_id FROM image_revisions r WHERE r.file_id = f.id)) AS pages FROM files f`;

function conflict(): never {
  throw new AccountError(409, "media_conflict", "O arquivo tem vínculos ou mudou desde a verificação. Atualize a lista.");
}

export async function missingImages(db: Connection, query: URLSearchParams) {
  const raw = query.get("offset");
  const offset = raw === null || raw === "0" ? 0 : Number(positiveId(raw));
  if (raw !== null && raw !== "0" && !offset) throw new AccountError(422, "invalid_pagination", "Paginação inválida.");
  const [rows] = await pageQuery(db, `SELECT i.id, i.slug, COALESCE(i.title, i.slug) AS title,
    (SELECT COUNT(*) FROM image_revisions r WHERE r.image_id = i.id) AS revisions
    FROM images i WHERE i.file_id IS NULL ORDER BY title, i.id LIMIT 51 OFFSET ?`, [offset]);
  return { items: rows.slice(0, 50), next_offset: rows.length > 50 ? offset + 50 : null };
}

async function directReference(db: Connection, key: string) {
  const [group, file] = key.split("/", 2);
  const legacy: Record<string, string> = { wiki: "@imgs_wiki/", wiki_mini: "@imgs_wiki_mini/", wiki_cp: "@imgs_wiki_cp/", users: "@imgs_user/" };
  const patterns = [key, ...(Object.hasOwn(legacy, group) ? [legacy[group] + file] : [])];
  for (const pattern of patterns) {
    for (const table of ["pages", "page_revisions"]) {
      const [rows] = await pageQuery(db, `SELECT id FROM ${table} WHERE
        INSTR(source, ? COLLATE utf8mb4_unicode_ci) > 0 OR INSTR(rendered_html, ? COLLATE utf8mb4_unicode_ci) > 0 LIMIT 1`, [pattern, pattern]);
      if (rows.length) return true;
    }
  }
  return false;
}

async function unreferencedFile(db: Connection, id: Id | null) {
  if (id === null) return null;
  const [files] = await pageQuery(db, "SELECT storage_key FROM files WHERE id = ? FOR UPDATE", [id]);
  const key = files[0]?.storage_key ?? "";
  if (!managedMediaKey(key)) return null;
  for (const table of ["images", "image_revisions"]) {
    const [rows] = await pageQuery(db, `SELECT id FROM ${table} WHERE file_id = ? LIMIT 1 FOR UPDATE`, [id]);
    if (rows.length) return null;
  }
  if (key.startsWith("users/")) {
    const [owners] = await pageQuery(db, "SELECT id FROM users WHERE avatar_filename = ? COLLATE utf8mb4_unicode_ci LIMIT 1 FOR UPDATE", [key.slice(6)]);
    if (owners.length) return null;
  }
  if (await directReference(db, key)) return null;
  await pageQuery(db, "DELETE FROM files WHERE id = ?", [id]);
  return key;
}

export async function removeMissingImage(db: Connection, body: Body) {
  const id = positiveId(body.id);
  if (!id) throw new AccountError(422, "invalid_image", "Imagem inválida.");
  return adminTransaction(db, async () => {
    const [images] = await pageQuery(db, "SELECT file_id FROM images WHERE id = ? FOR UPDATE", [id]);
    if (!images[0] || images[0].file_id !== null) conflict();
    const [revisions] = await pageQuery(db, "SELECT file_id FROM image_revisions WHERE image_id = ? FOR UPDATE", [id]);
    await pageQuery(db, "DELETE FROM image_revisions WHERE image_id = ?", [id]);
    await pageQuery(db, "DELETE FROM page_images WHERE image_id = ?", [id]);
    await pageQuery(db, "DELETE FROM images WHERE id = ?", [id]);
    for (const file of new Set<Id>(revisions.map(row => row.file_id))) await unreferencedFile(db, file);
    return { removed: true };
  });
}

export async function auditFiles(db: Connection, storage: Bucket, level: number) {
  const inventory = new Map<string, number>();
  for (const prefix of ["articles/", "users/", "wiki/", "wiki_mini/", "wiki_cp/"]) {
    let cursor: string | undefined;
    do {
      const list = await storage.list({ prefix, cursor });
      for (const object of list.objects) {
        if (managedMediaKey(object.key)) inventory.set(object.key, object.size);
      }
      cursor = list.truncated ? list.cursor : undefined;
    } while (cursor);
  }
  const [images] = await pageQuery(db, `SELECT i.id, i.slug, i.title, i.access_level_id, f.storage_key AS media_key, f.size_bytes,
    (SELECT COUNT(*) FROM image_revisions r WHERE r.image_id = i.id) AS revisions
    FROM images i JOIN files f ON f.id = i.file_id WHERE NOT EXISTS (SELECT 1 FROM page_images m WHERE m.image_id = i.id)
    ORDER BY i.title, i.id`, []);
  const unlinked = images.filter(image => inventory.has(image.media_key)).map(image => ({
    ...image, kind: "image", locations: ["r2"], public_images: Number(image.access_level_id) <= level
      ? [{ slug: image.slug, title: image.title }] : [],
  }));
  const [users] = await pageQuery(db, "SELECT id, avatar_filename FROM users WHERE avatar_filename IS NOT NULL AND avatar_filename <> ''", []);
  const avatars = new Set(users.map(user => "users/" + user.avatar_filename));
  const known = new Set(avatars);
  const missing: Record<string, unknown>[] = users.flatMap(user => {
    const key = "users/" + user.avatar_filename;
    return managedMediaKey(key) && !inventory.has(key) ? [{ kind: "avatar", id: user.id, media_key: key }] : [];
  });
  const [files] = await pageQuery(db, fileRows + " ORDER BY f.id", []);
  for (const file of files) {
    const key = file.media_key;
    known.add(key);
    if (managedMediaKey(key) && !inventory.has(key)) {
      missing.push({ ...file, kind: "file", locations: [], avatar_in_use: avatars.has(key) });
    }
  }
  const orphan = [...inventory].flatMap(([key, size]) => known.has(key)
    ? [] : [{ kind: "object", media_key: key, location: "r2", size_bytes: size }]);
  return { unlinked, orphan, missing, locations: ["r2"] };
}

export async function previewFile(storage: Bucket, key: string, location: string | null) {
  if (!managedMediaKey(key) || (location !== null && location !== "r2" && location !== "local")) {
    throw new AccountError(422, "invalid_media", "Selecione um arquivo válido.");
  }
  const object = location === "local" ? null : await storage.get(key);
  if (!object) throw new AccountError(404, "media_not_found", "Arquivo ausente.");
  if (object.size > 5_000_000) {
    await object.body.cancel();
    throw new AccountError(422, "media_too_large", "Arquivo grande demais para pré-visualização.");
  }
  return { image: "data:" + mediaContentType(key) + ";base64," + Buffer.from(await object.arrayBuffer()).toString("base64") };
}

export async function originalImage(db: Connection, storage: Bucket, input: string) {
  const id = positiveId(input);
  if (!id) throw new AccountError(422, "invalid_image", "Imagem inválida.");
  const [files] = await pageQuery(db, "SELECT f.storage_key FROM images i JOIN files f ON f.id = i.file_id WHERE i.id = ?", [id]);
  const key = files[0]?.storage_key ?? "";
  const type = validMediaKey(key) ? mediaContentType(key) : null;
  const object = type ? await storage.get(key) : null;
  if (!object || !type) throw new AccountError(404, "media_not_found", "Arquivo de imagem não encontrado.");
  return { body: object.body, type };
}

export async function removeFile(db: Connection, storage: Bucket, body: Body, config: Configuration) {
  const action = body.action;
  const key = body.media_key;
  const id = positiveId(body.id);
  if (typeof key !== "string" || !managedMediaKey(key) || typeof action !== "string" ||
    !["unlinked_image", "orphan", "missing_file", "missing_avatar", "avatar_record"].includes(action) ||
    (action !== "orphan" && !id)) {
    throw new AccountError(422, "invalid_media", "Selecione um arquivo válido.");
  }
  const objects: string[] = [];
  await adminTransaction(db, async () => {
    if (action === "unlinked_image") {
      const [images] = await pageQuery(db, `SELECT i.file_id, f.storage_key FROM images i JOIN files f ON f.id = i.file_id
        WHERE i.id = ? FOR UPDATE`, [id]);
      const [pages] = await pageQuery(db, "SELECT page_id FROM page_images WHERE image_id = ? LIMIT 1 FOR UPDATE", [id]);
      if (images[0]?.storage_key !== key || pages.length) conflict();
      const [previous] = await pageQuery(db, "SELECT file_id FROM image_revisions WHERE image_id = ? FOR UPDATE", [id]);
      const files = new Set<Id>([images[0].file_id, ...previous.map(row => row.file_id)]);
      await pageQuery(db, "DELETE FROM image_revisions WHERE image_id = ?", [id]);
      await pageQuery(db, "DELETE FROM images WHERE id = ?", [id]);
      for (const file of files) {
        const orphan = await unreferencedFile(db, file);
        if (orphan) objects.push(orphan);
      }
      return;
    }
    const [files] = await pageQuery(db, "SELECT id FROM files WHERE storage_key = ? FOR UPDATE", [key]);
    const file = files[0];
    const avatar = key.startsWith("users/") ? key.slice(6) : null;
    const [users] = avatar === null ? [[]] : await pageQuery(db,
      "SELECT id FROM users WHERE avatar_filename = ? COLLATE utf8mb4_unicode_ci FOR UPDATE", [avatar]);
    const stored = await storage.head(key);
    if (action === "orphan") {
      if (file || users.length || body.location !== "r2" || !stored || await directReference(db, key)) conflict();
      await storage.delete(key);
    } else if (action === "avatar_record") {
      if (!file || String(file.id) !== id || !users.length || !stored || !await unreferencedAvatarRecord(db, id)) conflict();
      await pageQuery(db, "DELETE FROM files WHERE id = ?", [id]);
    } else if (action === "missing_avatar") {
      if (stored || !users.some(user => String(user.id) === id)) conflict();
      await pageQuery(db, "UPDATE users SET avatar_filename = NULL WHERE id = ? AND avatar_filename = ? COLLATE utf8mb4_unicode_ci", [id, avatar]);
    } else {
      if (!file || String(file.id) !== id || stored) conflict();
      const [linked] = await pageQuery(db, `SELECT DISTINCT p.slug, p.id FROM pages p
        WHERE p.kind NOT IN ('image', 'system') AND (INSTR(p.rendered_html, ? COLLATE utf8mb4_unicode_ci) > 0 OR EXISTS (
          SELECT 1 FROM page_images m JOIN images i ON i.id = m.image_id WHERE m.page_id = p.id AND i.file_id = ?
        )) ORDER BY p.id`, [key, id]);
      await pageQuery(db, "UPDATE images SET file_id = NULL, meta = '{}' WHERE file_id = ?", [id]);
      for (const page of linked) await writePage(db, page.slug, {}, { role: "admin", ID: 0 }, config, "rebuild", undefined, false);
      await pageQuery(db, "DELETE FROM image_revisions WHERE file_id = ?", [id]);
      await pageQuery(db, "DELETE FROM files WHERE id = ?", [id]);
    }
  });
  if (action !== "unlinked_image") return { removed: true };
  let pending_cleanup = 0;
  for (const object of objects) {
    try {
      const [again] = await pageQuery(db, "SELECT id FROM files WHERE storage_key = ?", [object]);
      if (!again.length) await storage.delete(object);
    } catch { pending_cleanup++; }
  }
  return { removed: true, pending_cleanup };
}

async function unreferencedAvatarRecord(db: Connection, id: Id | null) {
  for (const table of ["images", "image_revisions"]) {
    const [rows] = await pageQuery(db, `SELECT id FROM ${table} WHERE file_id = ? LIMIT 1 FOR UPDATE`, [id]);
    if (rows.length) return false;
  }
  return true;
}

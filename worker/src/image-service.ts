import { createHash, randomBytes } from "node:crypto";
import { Buffer } from "node:buffer";
import { imageSize } from "image-size";
import type { Connection, RowDataPacket } from "mysql2/promise";
import { AccountError } from "./account-session";
import { encodePathSegment } from "./article-html";
import { activePlus } from "./page-comments";
import { pageAddress } from "./page-address";
import { pageQuery } from "./page-relations";
import { writePage } from "./page-write";
import type { wikiMail } from "./wiki-mail";

interface Config { frontend: string; media: string; level: number }
type Bucket = Pick<R2Bucket, "get" | "put">;
type User = Record<string, unknown>;
type Id = string | number;
type Mail = Pick<ReturnType<typeof wikiMail>, "event">;
const maximumBytes = 5_000_000;
const formats: Record<string, [extension: string, mime: string]> = {
  jpg: ["jpg", "image/jpeg"], png: ["png", "image/png"], gif: ["gif", "image/gif"], webp: ["webp", "image/webp"],
};

function dimensions(bytes: Uint8Array) {
  try {
    const value = imageSize(bytes);
    if (!value.type || !formats[value.type] || !value.width || !value.height) return null;
    const [extension, mime] = formats[value.type];
    return { width: value.width, height: value.height, extension, mime };
  } catch {
    return null;
  }
}

function upload(data: unknown, avatar = false) {
  if (avatar && typeof data === "string" && data.startsWith("data:image/svg+xml")) {
    throw new AccountError(422, "invalid_profile_photo",
      "Recorte a foto antes de enviar. A foto de perfil deve ser uma imagem quadrada PNG, JPEG, GIF ou WebP.");
  }
  const pattern = avatar ? /^data:image\/(?:png|jpeg|gif|webp);base64,([A-Za-z0-9+/=\r\n]+)$/
    : /^data:image\/(?:png|jpeg|gif|webp);base64,([A-Za-z0-9+/=]+)$/;
  const match = typeof data === "string" && data.length <= 7_000_000 ? pattern.exec(data) : null;
  const content = match?.[1].replace(/[\r\n]/g, "") ?? "";
  const noPadding = content.replace(/=+$/, "");
  const bytes = Buffer.from(content, "base64");
  const validEncoding = !!noPadding && !/=/.test(noPadding) && /^([A-Za-z0-9+/]+)(?:={0,2})$/.test(content) &&
    bytes.toString("base64").replace(/=+$/, "") === noPadding;
  const size = validEncoding && bytes.byteLength <= maximumBytes ? dimensions(bytes) : null;
  if (!size || size.width * size.height > 20_000_000) {
    throw new AccountError(422, "invalid_upload", avatar ? "Imagem inválida ou com dimensões excessivas."
      : "Envie uma imagem PNG, JPEG, GIF ou WebP de até 5 MB e 20 megapixels.");
  }
  if (avatar && size.width !== size.height) {
    throw new AccountError(422, "invalid_profile_photo", "A foto de perfil deve ser quadrada. Recorte a imagem antes de enviar.");
  }
  return { bytes, size };
}

function imageUrl(config: Config, key: string | null) { return key === null ? null : config.media.replace(/\/+$/, "") + "/" + key; }

async function lookup(db: Connection, name: string, lock = false) {
  const { identifier } = pageAddress(name.replace(/^imagem@/iu, ""));
  if (!identifier) return null;
  const [rows] = await pageQuery(db, `SELECT i.*, f.storage_key FROM images i LEFT JOIN files f ON f.id = i.file_id
    WHERE i.identifier = ?` + (lock ? " FOR UPDATE" : ""), [identifier]);
  return rows[0] ?? null;
}

function imageNotFound() { return new AccountError(404, "image_not_found", "Imagem não encontrada."); }

export async function showImage(db: Connection, name: string, config: Config) {
  const image = await lookup(db, name);
  if (!image || Number(image.access_level_id) > config.level) throw imageNotFound();
  const [pages] = await pageQuery(db, `SELECT DISTINCT p.id, p.slug, COALESCE(p.title, p.slug) AS title
    FROM page_images m JOIN pages p ON p.id = m.page_id WHERE m.image_id = ?
      AND p.is_searchable = 1 AND p.kind <> 'system' ORDER BY title, p.id`, [image.id]);
  const [history] = await pageQuery(db, `SELECT r.id, r.created_at, f.storage_key, u.id AS author_id,
    COALESCE(NULLIF(u.display_name, ''), NULLIF(u.name, '')) AS author,
    CASE WHEN u.is_active = 1 THEN u.public_id END AS author_profile_id
    FROM image_revisions r JOIN files f ON f.id = r.file_id LEFT JOIN users u ON u.id = r.created_by
    WHERE r.image_id = ? AND r.access_level_id <= ? ORDER BY r.created_at DESC, r.id DESC`, [image.id, config.level]);
  const active = await activePlus(db, history.map(row => row.author_id));
  const meta = typeof image.meta === "string" ? JSON.parse(image.meta) : image.meta;
  return { slug: image.slug, title: image.title, url: imageUrl(config, image.storage_key), version: String(image.file_id ?? ""),
    meta: meta && !Array.isArray(meta) && Object.keys(meta).length === 0 ? [] : meta, pages,
    history: history.map(row => ({
      id: row.id, author: row.author, author_profile_id: row.author_profile_id, created_at: row.created_at,
      author_plus_active: active.has(String(row.author_id)), url: imageUrl(config, row.storage_key),
    })) };
}

async function revision(db: Connection, image: Id, file: Id, level: number, author: Id | null, createdAt: string | null = null) {
  await pageQuery(db, `INSERT INTO image_revisions (image_id, file_id, created_at, access_level_id, created_by)
    VALUES (?, ?, COALESCE(?, CURRENT_TIMESTAMP), ?, ?)`, [image, file, createdAt, level, author]);
}

async function rebuildLinked(db: Connection, imageId: Id, config: Config) {
  const [linked] = await pageQuery(db, `SELECT p.slug FROM pages p WHERE p.kind NOT IN ('system', 'image')
    AND EXISTS (SELECT 1 FROM page_images m WHERE m.page_id = p.id AND m.image_id = ?) ORDER BY p.id`, [imageId]);
  for (const page of linked) await writePage(db, page.slug, {}, { role: "admin", ID: 0 }, config, "rebuild", undefined, false);
}

async function replaceImage(db: Connection, image: RowDataPacket, file: Id | null,
  metadata: string, actor: number, config: Config) {
  const [latest] = await pageQuery(db, `SELECT file_id FROM image_revisions WHERE image_id = ?
    ORDER BY created_at DESC, id DESC LIMIT 1`, [image.id]);
  const level = Number(image.access_level_id);
  if (image.file_id !== null && String(image.file_id) !== String(latest[0]?.file_id ?? "")) {
    await revision(db, image.id, image.file_id, level, image.updated_by ?? image.created_by, image.updated_at ?? image.created_at);
  }
  await pageQuery(db, "UPDATE images SET file_id = ?, meta = ?, updated_by = ?, updated_at = NOW() WHERE id = ?",
    [file, metadata, actor, image.id]);
  if (file !== null) await revision(db, image.id, file, level, actor);
  await rebuildLinked(db, image.id, config);
}

export async function editImage(db: Connection, bucket: Bucket, name: string, body: Record<string, unknown>,
  user: User, config: Config, mail: Mail) {
  const actorLevel = Number(user.NIVEL);
  if (actorLevel < 1) throw new AccountError(403, "permission_denied", "Você não pode enviar imagens.");
  const actor = Number(user.ID);
  const mode = body.clear === true ? "clear" : Object.hasOwn(body, "revision_id") ? "restore" : "upload";
  const address = pageAddress(name);
  if (mode === "upload" && (!address.identifier || name.includes("@") ||
      [...address.slug].length > 250 || [...address.identifier].length > 250)) {
    throw new AccountError(422, "invalid_image_name", "Informe um nome de imagem válido.");
  }
  const uploaded = mode === "upload" ? upload(body.data) : null;
  const revisionId = typeof body.revision_id === "number" && Number.isSafeInteger(body.revision_id)
    ? String(body.revision_id) : typeof body.revision_id === "string" ? body.revision_id.trim() : "";
  if (mode === "restore" && (!/^\+?[1-9][0-9]{0,18}$/.test(revisionId) || BigInt(revisionId) > 9223372036854775807n)) {
    throw new AccountError(422, "invalid_revision", "Informe uma revisão válida.");
  }
  let action: "new" | "update" | "delete" | undefined;
  let slug = address.slug;
  let title = slug.replace(/[-_]/g, " ");
  let objectKey: string | null = null;
  let metadata: Record<string, unknown> = {};

  await db.beginTransaction();
  try {
    const image = await lookup(db, name, true);
    const level = Number(image?.access_level_id ?? config.level);
    if (mode !== "upload" && (!image || level > Math.min(actorLevel, config.level))) throw imageNotFound();
    if (level > actorLevel || level > config.level) {
      throw new AccountError(403, "permission_denied", "Você não pode alterar esta imagem.");
    }
    if (body.base_version !== String(image?.file_id ?? "")) {
      const ending = mode === "clear" ? "excluir" : mode === "restore" ? "restaurar" : "enviar";
      throw new AccountError(409, "edit_conflict", "A imagem mudou. Atualize a página antes de " + ending + ".");
    }
    if (image) {
      slug = image.slug;
      title = image.title ?? slug;
    }

    if (mode === "clear") {
      if (image?.file_id != null) {
        metadata = typeof image.meta === "string" ? JSON.parse(image.meta) : image.meta;
        objectKey = image.storage_key;
        await replaceImage(db, image, null, "{}", actor, config);
        action = "delete";
      }
    } else if (mode === "restore") {
      const [rows] = await pageQuery(db, `SELECT r.file_id, f.storage_key FROM image_revisions r JOIN files f ON r.file_id = f.id
        WHERE r.image_id = ? AND r.id = CAST(? AS UNSIGNED) AND r.access_level_id <= ?`, [image?.id, revisionId, level]);
      const row = rows[0];
      const object = row ? await bucket.get(row.storage_key) : null;
      if (!object) throw new AccountError(404, "revision_not_found", "O arquivo desta revisão não está disponível.");
      if (String(image?.file_id) !== String(row.file_id) && image) {
        const size = dimensions(new Uint8Array(await object.arrayBuffer()));
        objectKey = row.storage_key;
        metadata = { extension: row.storage_key.split(".").at(-1), width: size?.width ?? null,
          height: size?.height ?? null, size_bytes: object.size };
        await replaceImage(db, image, row.file_id, JSON.stringify(metadata), actor, config);
        action = image.file_id === null ? "new" : "update";
      } else {
        await object.body.cancel();
      }
    } else if (uploaded) {
      const { bytes, size } = uploaded;
      const hash = createHash("sha256").update(bytes).digest("hex");
      objectKey = "articles/" + hash + "." + size.extension;
      await bucket.put(objectKey, bytes, { httpMetadata: { contentType: size.mime } });
      await pageQuery(db, `INSERT INTO files (sha256, storage_key, mime_type, size_bytes)
        VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id`, [hash, objectKey, size.mime, bytes.byteLength]);
      const [files] = await pageQuery(db, "SELECT id FROM files WHERE storage_key = ? FOR UPDATE", [objectKey]);
      const file = files[0].id;
      metadata = { extension: size.extension, width: size.width, height: size.height, size_bytes: bytes.byteLength };
      if (!image) {
        await pageQuery(db, `INSERT INTO images (identifier, slug, title, meta, file_id, access_level_id, created_by, created_at, updated_by, updated_at)
          VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?, NOW())`,
        [address.identifier, slug, title, JSON.stringify(metadata), file, level, actor, actor]);
        const [created] = await pageQuery(db, "SELECT LAST_INSERT_ID() AS id", []);
        await revision(db, created[0].id, file, level, actor);
        await rebuildLinked(db, created[0].id, config);
        action = "new";
      } else if (String(image.file_id) !== String(file)) {
        await replaceImage(db, image, file, JSON.stringify(metadata), actor, config);
        action = image.file_id === null ? "new" : "update";
      }
    }
    await db.commit();
  } catch (failure) {
    await db.rollback();
    if (mode === "upload" && failure instanceof Error && "errno" in failure && failure.errno === 1062) {
      throw new AccountError(409, "edit_conflict", "A imagem já existe. Atualize a página antes de enviar.");
    }
    throw failure;
  }
  if (action) await mail.event("img", action, title, user, {
    Endereço: slug, Arquivo: imageUrl(config, objectKey), Formato: metadata.extension ?? null,
    Largura: metadata.width ?? null, Altura: metadata.height ?? null, "Tamanho em bytes": metadata.size_bytes ?? null,
  }, "/i/" + encodePathSegment(slug));
  return showImage(db, slug, config);
}

export async function updateAvatar(db: Connection, bucket: Bucket, body: Record<string, unknown>,
  user: RowDataPacket, config: Config, mail: Mail) {
  if (body.clear === true) {
    if (user.FOTO !== null) {
      await pageQuery(db, "UPDATE users SET avatar_filename = NULL, updated_at = NOW() WHERE id = ?", [user.ID]);
      await mail.event("user", "update", user.NOME || user.EMAIL, user, { "Foto de perfil": "Removida" });
    }
    return { url: null };
  }
  const { bytes, size } = upload(body.data, true);
  const filename = randomBytes(16).toString("hex") + "." + size.extension;
  await bucket.put("users/" + filename, bytes, { httpMetadata: { contentType: size.mime } });
  await pageQuery(db, "UPDATE users SET avatar_filename = ?, updated_at = NOW() WHERE id = ?", [filename, user.ID]);
  const url = imageUrl(config, "users/" + filename);
  await mail.event("user", "update", user.NOME || user.EMAIL, user, { "Foto de perfil": url });
  return { url, filename, width: size.width, height: size.height };
}

import { Buffer } from "node:buffer";
import { createHash } from "node:crypto";
import type { Connection, RowDataPacket } from "mysql2/promise";
import { pageAddress } from "./page-address";
import { revisionImageLinks } from "./article-html";
import { AccountError } from "./account-session";
import { normalizeTemplates, phpTrim } from "./page-templates";

export function newAddress(value: string) {
  if (value.includes("@")) throw new AccountError(422, "invalid_slug", "Este endereço é reservado.");
  const address = pageAddress(value);
  if ([...address.identifier].length < 2 || [...address.identifier].length > 250 || [...address.slug].length > 250) {
    throw new AccountError(422, "invalid_slug", "Endereço de página inválido.");
  }
  return address;
}

export function decodePageSlug(encoded: string) {
  let slug: string;
  try {
    slug = decodeURIComponent(encoded);
  } catch {
    throw new AccountError(422, "invalid_slug", "Endereço inválido.");
  }
  return validatePageSlug(slug);
}

export function validatePageSlug(slug: string) {
  if (!slug || [...slug].length > 250 || /[\/\\\x00-\x1f\x7f?#]/.test(slug)) {
    throw new AccountError(422, "invalid_slug", "Endereço inválido.");
  }
  return slug;
}

function phpSerialize(value: unknown): string {
  if (value === null) return "N;";
  if (typeof value === "boolean") return value ? "b:1;" : "b:0;";
  if (typeof value === "number" && Number.isSafeInteger(value)) return `i:${value};`;
  if (typeof value === "bigint") return `i:${value};`;
  if (typeof value === "string") return `s:${Buffer.byteLength(value)}:"${value}";`;
  if (value && typeof value === "object") {
    const entries = Object.entries(value);
    const members = entries.map(([key, item]) => phpSerialize(Array.isArray(value) ? Number(key) : key) + phpSerialize(item));
    return `a:${entries.length}:{${members.join("")}}`;
  }
  throw new Error("Unexpected value in page version");
}

function databaseInteger(value: string | number | null) {
  return value === null ? null : BigInt(value);
}

export function pageVersion(page: RowDataPacket, categoryIds: (number | string)[], templates: unknown, destinationId: string | number | null) {
  return createHash("sha256").update(phpSerialize([
    databaseInteger(page.id), page.title, page.source, "markdown", page.updated_at, databaseInteger(page.updated_by),
    categoryIds.map(databaseInteger), templates, databaseInteger(destinationId),
  ])).digest("hex");
}

export async function existingPage(db: Connection, slug: string, lock = false) {
  const { identifier } = pageAddress(slug);
  const [pages] = await db.query<RowDataPacket[]>(
    "SELECT id, slug, identifier, title, kind, source, updated_at, updated_by, rendered_html, rebuilt_at, is_searchable FROM pages WHERE identifier = ?" + (lock ? " FOR UPDATE" : ""), [Buffer.from(identifier)]);
  const page = pages[0];
  if (page?.kind === "system") throw new AccountError(404, "not_found", "Página não encontrada.");
  if (page?.kind === "image") throw new AccountError(501, "image_editor_unavailable", "O editor de imagens ainda está em migração.");
  return page;
}

export async function pageState(db: Connection, page: RowDataPacket) {
  const [categories] = await db.query<RowDataPacket[]>(`
    SELECT p.id, p.slug, COALESCE(p.title, p.slug) AS title
    FROM page_categories c JOIN pages p ON p.id = c.category_id WHERE c.page_id = ? ORDER BY c.position, c.id`, [page.id]);
  const [redirects] = await db.query<RowDataPacket[]>(`
    SELECT p.id, p.slug FROM page_redirects r JOIN pages p ON p.id = r.target_page_id
    WHERE r.page_id = ? ORDER BY r.position, r.id LIMIT 1`, [page.id]);
  const [storedTemplates] = await db.query<RowDataPacket[]>(
    "SELECT template, meta FROM page_templates WHERE page_id = ?", [page.id]);
  const templates = normalizeTemplates(storedTemplates.map(row => ({
    template: row.template, meta: typeof row.meta === "string" ? JSON.parse(row.meta) : row.meta,
  })), true);
  const redirect = redirects[0];
  return { categories, templates, redirect_slug: redirect?.slug ?? null,
    base_version: pageVersion(page, categories.map(category => category.id), templates, redirect?.id ?? null) };
}

export async function editor(db: Connection, user: Record<string, unknown>, slug: string, title?: string) {
  if (user.role !== "admin" && user.role !== "user") {
    throw new AccountError(403, "permission_denied", "Você não tem permissão para alterar páginas.");
  }
  if (title !== undefined) {
    const trimmed = phpTrim(title);
    const address = pageAddress(trimmed);
    if ([...trimmed].length > 250 || !address.identifier) {
      throw new AccountError(422, "invalid_page", "Título inválido.");
    }
    const destination = newAddress(address.slug);
    return { slug: destination.identifier === newAddress(slug).identifier ? null : destination.slug };
  }
  const page = await existingPage(db, slug);
  const [options] = await db.query<RowDataPacket[]>(`
    SELECT p.slug, COALESCE(p.title, p.slug) AS title FROM pages p
    WHERE p.is_searchable = 1 AND p.kind NOT IN ('image', 'system')
      AND EXISTS (SELECT 1 FROM page_categories c WHERE c.category_id = p.id)
    ORDER BY title, p.id`);
  const common = { format: "markdown", media: false, category_options: options, ai_available: false };
  if (!page) {
    const address = newAddress(slug);
    return { ...common, slug: address.slug, title: address.slug.replaceAll("-", " "), source: "",
      base_version: "", exists: false, categories: [], templates: [], redirect_slug: null };
  }
  return { ...common, ...await pageState(db, page),
    slug: page.slug, title: page.title, source: page.source ?? "", exists: true };
}

export async function history(db: Connection, user: Record<string, unknown>, slug: string, before: bigint,
  photoUrl: (file: string | null) => string | null) {
  const page = await existingPage(db, slug);
  if (!page) throw new AccountError(404, "not_found", "Página não encontrada.");
  const [rows] = await db.query<RowDataPacket[]>(`
    SELECT r.revision_number AS id, r.title, COALESCE(r.source, '') AS source,
      r.category_ids, r.templates, u.id AS author_id, target.slug AS redirect_slug, r.created_at,
      COALESCE(NULLIF(u.display_name, ''), u.name) AS author, u.avatar_filename AS FOTO,
      CASE WHEN u.is_active = 1 THEN u.public_id END AS author_profile_id
    FROM page_revisions r LEFT JOIN users u ON u.id = r.created_by
    LEFT JOIN pages target ON target.id = r.redirect_target_id
    WHERE r.page_id = ? AND r.revision_number < CAST(? AS UNSIGNED)
      AND COALESCE(r.access_level_id, 1) <= ? AND COALESCE(r.is_expired, 0) = 0
    ORDER BY r.revision_number DESC LIMIT 51`, [page.id, before.toString(), Math.max(1, Number(user.NIVEL))]);
  const parse = (value: unknown) => typeof value === "string" ? JSON.parse(value) : value;
  const visible = rows.slice(0, 50);
  const categoriesByRevision = visible.map(row => (parse(row.category_ids) ?? []) as (number | string)[]);
  const uniqueIds = [...new Set(categoriesByRevision.flat().map(String))];
  const categories = new Map<string, RowDataPacket>();
  for (let start = 0; start < uniqueIds.length; start += 500) {
    const ids = uniqueIds.slice(start, start + 500);
    const [names] = await db.query<RowDataPacket[]>(
      "SELECT id, identifier AS `key`, COALESCE(title, slug) AS title FROM pages WHERE id IN (?)", [ids]);
    for (const row of names) categories.set(String(row.id), row);
  }
  const authors = [...new Set(visible.map(row => row.author_id).filter(Boolean))];
  const activeAuthors = new Set<string>();
  if (authors.length > 0) {
    const now = new Date().toISOString().slice(0, 19).replace("T", " ");
    const [active] = await db.query<RowDataPacket[]>(`
      SELECT u.id FROM users u WHERE u.id IN (?) AND u.is_active = 1 AND (u.role = 'admin' OR EXISTS (
        SELECT 1 FROM plus_periods periods JOIN plus_orders orders
          ON orders.user_id = periods.user_id AND orders.id = periods.order_id
        WHERE periods.user_id = u.id AND periods.revoked_at IS NULL
          AND periods.starts_at <= ? AND periods.ends_at > ? AND orders.status = 'approved' AND orders.approved_at <= ?
      ))`, [authors, now, now, now]);
    for (const author of active) activeAuthors.add(String(author.id));
  }
  const revisions = visible.map((row, index) => {
    const { FOTO, category_ids: _categoryIds, author_id, templates, ...data } = row;
    const names = new Map<string, { key: string; title: string }>();
    for (const id of categoriesByRevision[index]) {
      const found = categories.get(String(id));
      const key = found?.key ?? "deleted:" + id;
      names.set(key, { key, title: found?.title ?? `Categoria excluída (#${id})` });
    }
    return { ...data, templates: parse(templates) ?? [], categories: [...names.values()],
      author_plus_active: activeAuthors.has(String(author_id)), author_photo: photoUrl(FOTO) };
  });
  return { title: page.title, revisions, next_cursor: rows.length > 50 ? Number(visible.at(-1)?.id) : null,
    base_version: (await pageState(db, page)).base_version };
}


export async function historyRevision(db: Connection, user: Record<string, unknown>, slug: string,
  revision: bigint, frontend: string, maxLevel: number) {
  const page = await existingPage(db, slug);
  if (!page) throw new AccountError(404, "not_found", "Página não encontrada.");
  const [rows] = await db.query<RowDataPacket[]>(`
    SELECT rendered_html FROM page_revisions WHERE page_id = ?
      AND revision_number = CAST(? AS UNSIGNED)
      AND COALESCE(access_level_id, 1) <= ? AND COALESCE(is_expired, 0) = 0`,
    [page.id, revision.toString(), Math.max(1, Number(user.NIVEL))]);
  if (!rows[0]) throw new AccountError(404, "not_found", "Revisão não encontrada.");
  return { html: await revisionImageLinks(db, rows[0].rendered_html ?? "", frontend, maxLevel) };
}

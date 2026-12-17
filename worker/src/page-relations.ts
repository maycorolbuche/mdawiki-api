import type { Connection, RowDataPacket } from "mysql2/promise";
import { Buffer } from "node:buffer";
import { AccountError } from "./account-session";
import { pageAddress } from "./page-address";
import type { RenderedPage } from "./markdown-renderer";
import { phpTrim } from "./page-templates";

type Id = string | number;
type Param = string | number | boolean | null;

// Encode strings as hex through mysql2 and convert explicitly to text, even under NO_BACKSLASH_ESCAPES.
export function pageQuery(db: Connection, sql: string, parameters: Param[]) {
  const parts = sql.split("?");
  if (parts.length !== parameters.length + 1) throw new Error("Incorrect number of SQL parameters");
  const statement = parameters.reduce<string>((query, value, index) =>
    query + (typeof value === "string" ? "CONVERT(? USING utf8mb4)" : "?") + parts[index + 1], parts[0]);
  return db.query<RowDataPacket[]>(statement, parameters.map(value =>
    typeof value === "string" ? Buffer.from(value) : value));
}

async function target(db: Connection, slug: string, lock = false) {
  const { identifier } = pageAddress(slug);
  if (!identifier) return null;
  const [rows] = await pageQuery(db,
    "SELECT id, kind, slug, source, is_searchable FROM pages WHERE identifier = ?" + (lock ? " FOR UPDATE" : ""),
    [identifier]);
  return rows[0] ?? null;
}

export async function resolveMissing(db: Connection, id: Id, identifier: string) {
  const href = "/" + identifier;
  await pageQuery(db, `INSERT INTO page_links (page_id, target_page_id, position, fragment, link_text)
    SELECT page_id, ?, position, fragment, link_text FROM page_missing_links WHERE href = ?`, [id, href]);
  await pageQuery(db, "DELETE FROM page_missing_links WHERE href = ?", [href]);
}

export async function editedCategories(db: Connection, values: unknown, now: string) {
  if (!Array.isArray(values)) throw new AccountError(422, "invalid_category", "Informe uma lista de categorias.");
  const ids = new Set<string>();
  for (const value of values) {
    const title = typeof value === "string" ? phpTrim(value) : "";
    if (!title || [...title].length > 250 || /[@/\x00-\x1f\x7f]/u.test(title)) {
      throw new AccountError(422, "invalid_category", "Informe um nome de categoria válido.");
    }
    let existing = await target(db, title);
    if (!existing) {
      const { slug, identifier } = pageAddress(title);
      if ([...identifier].length < 2 || [...identifier].length > 250) {
        throw new AccountError(422, "invalid_category", "Informe um nome de categoria válido.");
      }
      await pageQuery(db, `INSERT INTO pages (identifier, slug, title, kind, source, rendered_html, plain_text,
        is_searchable, view_count, created_at, updated_at, rebuilt_at)
        VALUES (?, ?, ?, 'article', '', '', '', 1, 0, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id`,
        [identifier, slug, title, now, now, now]);
      existing = await target(db, slug, true);
      if (existing && !["image", "system"].includes(existing.kind)) await resolveMissing(db, existing.id, identifier);
    }
    if (!existing || ["image", "system"].includes(existing.kind)) {
      throw new AccountError(422, "invalid_category", "Informe uma página válida para a categoria.");
    }
    ids.add(String(existing.id));
  }
  return [...ids];
}

export async function redirectDestination(db: Connection, id: Id) {
  const [rows] = await pageQuery(db, `SELECT p.id, p.slug FROM page_redirects r
    JOIN pages p ON p.id = r.target_page_id WHERE r.page_id = ? ORDER BY r.position, r.id LIMIT 1`, [id]);
  return rows[0] ?? null;
}

export async function validateRedirect(db: Connection, slug: unknown, id: Id): Promise<Id | null> {
  if (slug === null) return null;
  if (typeof slug !== "string" || !phpTrim(slug) || [...slug].length > 250 || /[/@?#\x00-\x1f]/u.test(slug)) {
    throw new AccountError(422, "invalid_redirect", "Informe uma página de destino válida.");
  }
  let page = await target(db, slug);
  const destination: Id | null = page?.id ?? null;
  const seen = new Set([String(id)]);
  while (page?.is_searchable && page.kind === "article") {
    if (seen.has(String(page.id))) {
      throw new AccountError(422, "invalid_redirect", "O redirecionamento não pode apontar para si mesmo nem formar um ciclo.");
    }
    seen.add(String(page.id));
    const next = await redirectDestination(db, page.id);
    if (!next) {
      if (phpTrim(page.source ?? "")) return destination;
      break;
    }
    page = await target(db, next.slug);
  }
  throw new AccountError(422, "invalid_redirect", "Escolha uma página pública com conteúdo como destino.");
}

function field(value: string) { return [...value].slice(0, 250).join(""); }

function missingHref(slug: string) {
  if (/[/\\\x00-\x1f\x7f?#]|^(?:page@|imagem@)/iu.test(slug)) return null;
  const { identifier } = pageAddress(slug);
  return [...identifier].length >= 2 && [...identifier].length <= 250 ? "/" + identifier : null;
}

function pathOf(url: string) {
  try { return new URL(url, "https://placeholder.invalid").pathname; } catch { return ""; }
}

export async function replaceRelations(db: Connection, page: Id, rendered: RenderedPage,
  categories: string[], redirectId: Id | null) {
  for (const table of ["page_categories", "page_links", "page_missing_links", "page_external_links",
    "page_redirects", "page_includes", "page_headings", "page_images", "page_videos"]) {
    await pageQuery(db, `DELETE FROM ${table} WHERE page_id = ?`, [page]);
  }
  for (const [position, id] of categories.entries()) {
    await pageQuery(db, "INSERT INTO page_categories (page_id, category_id, position) VALUES (?, ?, ?)", [page, id, position + 1]);
  }
  for (const [position, link] of rendered.links.entries()) {
    const row = await target(db, link.slug);
    const href = missingHref(link.slug);
    if (row) await pageQuery(db, `INSERT INTO page_links (page_id, target_page_id, position, fragment, link_text)
      VALUES (?, ?, ?, ?, ?)`, [page, row.id, position + 1, field(link.hash), field(link.title)]);
    else if (href) await pageQuery(db, `INSERT INTO page_missing_links (page_id, href, position, fragment, link_text)
      VALUES (?, ?, ?, ?, ?)`, [page, href, position + 1, field(link.hash), field(link.title)]);
  }
  for (const [position, link] of rendered.external_links.entries()) {
    await pageQuery(db, `INSERT INTO page_external_links (page_id, position, href, link_text) VALUES (?, ?, ?, ?)`,
      [page, position + 1, field(link.url), field(link.title)]);
  }
  if (redirectId !== null && String(page) !== String(redirectId)) {
    await pageQuery(db, "INSERT INTO page_redirects (page_id, target_page_id, position) VALUES (?, ?, 1)", [page, redirectId]);
  }
  for (const [position, [name, section]] of rendered.includes.entries()) {
    const row = await target(db, phpTrim(name));
    if (row && String(page) !== String(row.id)) {
      await pageQuery(db, `INSERT INTO page_includes (page_id, target_page_id, position, section_anchor) VALUES (?, ?, ?, ?)`,
        [page, row.id, position + 1, field(section)]);
    }
  }
  for (const [position, heading] of rendered.headings.entries()) {
    await pageQuery(db, `INSERT INTO page_headings (page_id, position, title, heading_key, anchor, heading_level)
      VALUES (?, ?, ?, ?, ?, ?)`, [page, position + 1, field(heading.title), field(heading.id), field(heading.id), heading.level]);
  }
  for (const [position, video] of rendered.videos.entries()) {
    await pageQuery(db, "INSERT INTO page_videos (page_id, position, url) VALUES (?, ?, ?)", [page, position + 1, field(video)]);
  }
  const referencedPaths = new Set(rendered.image_refs.map(ref => pathOf(ref.url)));
  let position = 0;
  for (const ref of rendered.image_refs) {
    let id = ref.image_id;
    if (id === null) {
      const address = pageAddress(ref.name);
      if (!address.identifier || [...address.slug].length > 250 || [...address.identifier].length > 250) continue;
      const [existing] = await pageQuery(db, "SELECT id FROM images WHERE identifier = ?", [address.identifier]);
      id = existing[0]?.id ?? null;
      if (id === null) {
        await pageQuery(db, `INSERT INTO images (identifier, slug, title, meta, file_id)
          VALUES (?, ?, ?, '{}', NULL) ON DUPLICATE KEY UPDATE id = id`,
          [address.identifier, address.slug, address.slug.replaceAll("-", " ")]);
        const [stored] = await pageQuery(db, "SELECT id FROM images WHERE identifier = ? FOR UPDATE", [address.identifier]);
        id = stored[0]?.id ?? null;
      }
    }
    if (id !== null) await pageQuery(db, `INSERT INTO page_images (page_id, image_id, position, is_template)
      VALUES (?, ?, ?, ?)`, [page, id, ++position, ref.template === "S" ? 1 : 0]);
  }
  for (const url of rendered.images) {
    const path = pathOf(url);
    const match = /(?:^|\/)(articles\/[a-f0-9]{64}\.[a-z0-9]+)$/.exec(path);
    if (referencedPaths.has(path) || !match) continue;
    const [rows] = await pageQuery(db, `SELECT i.id FROM images i JOIN files f ON f.id = i.file_id
      WHERE f.storage_key = ? ORDER BY i.id`, [match[1]]);
    for (const row of rows) await pageQuery(db, `INSERT INTO page_images (page_id, image_id, position, is_template)
      VALUES (?, ?, ?, 0)`, [page, row.id, ++position]);
  }
}

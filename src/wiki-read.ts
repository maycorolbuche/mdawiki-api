import type { Connection, ResultSetHeader } from "mysql2/promise";
import { decodeHTML } from "entities";
import { caseFold } from "unicode-case-folding";
import { AccountError } from "./account-session";
import { adminTransaction } from "./admin-directory";
import { encodePathSegment } from "./article-html";
import { activePlus, profilePhoto } from "./page-comments";
import { pageAddress } from "./page-address";
import { pageQuery } from "./page-relations";
import { normalizeTemplates, phpTrim } from "./page-templates";
import { publicPage } from "./public-catalog";
import { escapeHtml } from "./template-html";

const articles = `p.kind = 'article' AND p.is_searchable = 1 AND CHAR_LENGTH(p.identifier) > 1
  AND CHAR_LENGTH(TRIM(REPLACE(REPLACE(REPLACE(COALESCE(p.source, ''), CHAR(9), ' '), CHAR(10), ' '), CHAR(13), ' '))) > 0`;
type Body = Record<string, unknown>;
type Id = string | number;

export function normalizedWords(value: string) {
  return caseFold(value).normalize("NFD").replace(/\p{M}+/gu, "").replace(/[^\p{L}\p{N}]+/gu, " ").trim();
}

async function listDisambiguations(db: Connection) {
  const [rows] = await pageQuery(db, "SELECT id, name, slug, terms FROM disambiguations ORDER BY name, id", []);
  return rows.map(({ id, name, slug, terms }) => ({
    id, name, slug, terms: (typeof terms === "string" ? JSON.parse(terms) : terms) as string[],
  }));
}

export async function disambiguations(db: Connection, slug?: string) {
  if (slug === undefined) return listDisambiguations(db);

  const { identifier } = pageAddress(slug);
  const [groups] = await pageQuery(db, "SELECT id, name, slug FROM disambiguations WHERE identifier = ?", [identifier]);
  const [direct] = groups;
  let group = direct && { id: direct.id, name: direct.name, slug: direct.slug };
  const term = normalizedWords(slug);
  if (!group && identifier && term) {
    const match = (await listDisambiguations(db)).find(candidate =>
      candidate.terms.some((entry) => normalizedWords(entry) === term));
    if (match) group = { id: match.id, name: match.name, slug: match.slug };
  }
  if (!group) throw new AccountError(404, "not_found", "Desambiguação não encontrada.");
  const [pages] = await pageQuery(db, `SELECT p.slug, p.title FROM disambiguation_pages d JOIN pages p ON p.id = d.page_id
    WHERE d.disambiguation_id = ? AND ${articles} ORDER BY p.title, p.id`, [group.id]);
  return { ...group, pages };
}

export async function removeDisambiguation(db: Connection, body: Body) {
  const id = body.id;
  if ((typeof id !== "string" && typeof id !== "number") || !/^[1-9][0-9]*$/.test(String(id))) {
    throw new AccountError(422, "invalid_disambiguation", "Informe uma desambiguação válida.");
  }
  const [result] = await db.query<ResultSetHeader>("DELETE FROM disambiguations WHERE id = ?", [id]);
  if (result.affectedRows === 0) throw new AccountError(404, "not_found", "Desambiguação não encontrada.");
  return { deleted: true };
}

export async function saveDisambiguation(db: Connection, body: Body) {
  const name = typeof body.name === "string" ? phpTrim(body.name) : "";
  if (!name || [...name].length > 250 || !Array.isArray(body.terms) || body.terms.length > 50) {
    throw new AccountError(422, "invalid_disambiguation", "Informe um nome e até 50 termos de busca.");
  }
  const { slug, identifier } = pageAddress(name);
  if (!identifier || [...slug].length > 250 || [...identifier].length > 250) {
    throw new AccountError(422, "invalid_disambiguation", "Informe um nome válido.");
  }
  const unique = new Map<string, string>();
  for (const term of body.terms) {
    if (typeof term !== "string" || [...term].length > 100 || !normalizedWords(term)) {
      throw new AccountError(422, "invalid_disambiguation", "Cada termo deve conter de 1 a 100 caracteres e ao menos uma letra ou número.");
    }
    const key = normalizedWords(term);
    if (!unique.has(key)) unique.set(key, phpTrim(term));
  }
  if (!unique.size) throw new AccountError(422, "invalid_disambiguation", "Informe pelo menos um termo.");
  const requested = body.id;
  const terms = [...unique.values()];
  if (requested != null && ((typeof requested !== "string" && typeof requested !== "number") || !/^\d+$/.test(String(requested)))) {
    throw new AccountError(404, "not_found", "Desambiguação não encontrada.");
  }
  try {
    return await adminTransaction(db, async () => {
      let id: Id;
      const values = [name, slug, identifier, JSON.stringify(terms)];
      if (requested == null) {
        await pageQuery(db, "INSERT INTO disambiguations (name, slug, identifier, terms) VALUES (?, ?, ?, ?)", values);
        const [rows] = await pageQuery(db, "SELECT CAST(LAST_INSERT_ID() AS CHAR) AS id", []);
        id = rows[0].id;
      } else {
        id = requested as Id;
        const [existing] = await pageQuery(db, "SELECT id FROM disambiguations WHERE id = ? FOR UPDATE", [id]);
        if (!existing.length) throw new AccountError(404, "not_found", "Desambiguação não encontrada.");
        await pageQuery(db, "UPDATE disambiguations SET name = ?, slug = ?, identifier = ?, terms = ? WHERE id = ?", [...values, id]);
      }
      await pageQuery(db, "DELETE FROM disambiguation_pages WHERE disambiguation_id = ?", [id]);
      const [pages] = await pageQuery(db, "SELECT p.id, p.title FROM pages p WHERE " + articles + " AND p.title IS NOT NULL", []);
      for (const page of pages) {
        const match = " " + normalizedWords(page.title) + " ";
        if ([...unique.keys()].some(term => match.includes(" " + term + " "))) {
          await pageQuery(db, "INSERT INTO disambiguation_pages (disambiguation_id, page_id) VALUES (?, ?)", [id, page.id]);
        }
      }
      return { id, name, slug, terms };
    });
  } catch (failure) {
    if (failure instanceof Error && "errno" in failure && failure.errno === 1062) {
      throw new AccountError(409, "duplicate_disambiguation", "Já existe uma desambiguação com esse endereço.");
    }
    throw failure;
  }
}

export async function publicProfile(db: Connection, id: string, offset: number, level: number, media: string) {
  const [users] = await pageQuery(db, `SELECT id, name, display_name, birth_date, city, state_code, club, association,
    club_type, biography, avatar_filename AS FOTO FROM users WHERE public_id = ? AND is_active = 1`, [id]);
  if (!users[0]) throw new AccountError(404, "user_not_found", "Perfil não encontrado.");
  const { id: rowId, FOTO, ...profile } = users[0];
  const [edits] = await pageQuery(db, `SELECT p.slug, COALESCE(NULLIF(p.title, ''), p.slug) AS title, MAX(r.created_at) AS edited_at
    FROM page_revisions r JOIN pages p ON p.id = r.page_id
    WHERE r.created_by = ? AND COALESCE(r.access_level_id, 1) <= ? AND COALESCE(r.is_expired, 0) = 0
      AND ${publicPage} AND p.kind <> 'image'
    GROUP BY p.id, p.slug, p.title ORDER BY edited_at DESC, p.id DESC LIMIT 21 OFFSET ?`, [rowId, level, offset]);
  return { ...profile, photo: profilePhoto(media, FOTO), edited_pages: edits.slice(0, 20),
    next_edits_offset: edits.length > 20 ? offset + 20 : null, plus_active: (await activePlus(db, [rowId])).has(String(rowId)) };
}

export async function imageSuggestions(db: Connection, raw: string, level: number) {
  if ([...raw].length > 100) throw new AccountError(422, "invalid_search", "Busca inválida.");
  const term = phpTrim(raw);
  if ([...term].length < 2) return { items: [] };
  const pattern = "%" + term.replace(/[!%_]/g, character => "!" + character) + "%";
  const [items] = await pageQuery(db, `SELECT slug, COALESCE(title, slug) AS title FROM images
    WHERE access_level_id <= ? AND (title LIKE (? COLLATE utf8mb4_unicode_ci) ESCAPE '!'
      OR slug LIKE (? COLLATE utf8mb4_unicode_ci) ESCAPE '!') ORDER BY title, id LIMIT 8`, [level, pattern, pattern]);
  return { items };
}

export async function statistics(db: Connection, level: number) {
  const [rows] = await pageQuery(db, `SELECT COUNT(*) AS pages, (SELECT COUNT(*) FROM images WHERE access_level_id <= ?) AS images,
    SUM(p.view_count) AS views FROM pages p WHERE ${publicPage}`, [level]);
  return { pages: Number(rows[0].pages), images: Number(rows[0].images), views: Number(rows[0].views) };
}

export async function rebuildCatalog(db: Connection, limit: number, offset: number) {
  const [rows] = await pageQuery(db, `SELECT p.id, p.slug, COALESCE(p.title, p.slug) AS title
    FROM page_rebuild_queue q JOIN pages p ON p.id = q.page_id WHERE p.kind NOT IN ('image','system')
    ORDER BY title, p.id LIMIT ? OFFSET ?`, [limit + 1, offset]);
  return { type: "atualizar", items: rows.slice(0, limit), next_offset: rows.length > limit ? offset + limit : null };
}

function xmlText(value: unknown) {
  return escapeHtml(String(value ?? "").replace(/[^\u0009\u000A\u000D\u0020-\uD7FF\uE000-\uFFFD\u{10000}-\u{10FFFF}]/gu, ""));
}

function xmlElement(name: string, value: unknown): string {
  if (value && typeof value === "object") {
    if (Array.isArray(value)) return `<${name}>${value.map(item => xmlElement("item", item)).join("")}</${name}>`;
    return `<${name}>${Object.entries(value).map(([key, item]) => xmlElement(key, item)).join("")}</${name}>`;
  }
  return `<${name}>${xmlText(value)}</${name}>`;
}

export async function developerExport(db: Connection, junior: boolean, user: Body | null, format: string | null, frontend: string) {
  if (!user) throw new AccountError(401, "plus_login_required", "Este download é exclusivo para assinantes Plus. Faça login para continuar.");
  const id = Number(user.ID);
  if (!(await activePlus(db, [id])).has(String(id))) {
    throw new AccountError(403, "plus_required", "Você precisa de uma assinatura Plus ativa para baixar este material.");
  }
  if (format !== "json" && format !== "xml") throw new AccountError(422, "invalid_format", "Escolha o formato JSON ou XML.");
  const template = junior ? "adventurer_honor" : "pathfinder_honor";
  const filter = junior ? "" : ` AND EXISTS (SELECT 1 FROM page_categories c JOIN pages category ON category.id = c.category_id
    WHERE c.page_id = p.id AND category.identifier = 'especialidades' AND category.is_searchable = 1 AND category.kind <> 'system')`;
  const [rows] = await pageQuery(db, `SELECT p.slug, COALESCE(p.title, p.slug) AS title, COALESCE(p.source, '') AS markdown, t.meta
    FROM page_templates t JOIN pages p ON p.id = t.page_id WHERE t.template = ? COLLATE utf8mb4_unicode_ci AND ${publicPage}${filter}
    ORDER BY p.title, p.id`, [template]);
  const pages = rows.map(page => ({
    slug: page.slug, title: decodeHTML(page.title), url: frontend.replace(/\/+$/, "") + "/" + encodePathSegment(page.slug) + "/",
    markdown: page.markdown, meta: normalizeTemplates([{ template, meta: typeof page.meta === "string" ? JSON.parse(page.meta) : page.meta }], true)[0].meta,
  }));
  const data = { extracted_at: new Date().toISOString().replace(/\.\d{3}Z$/, "Z"),
    type: junior ? "Especialidades de Aventureiros" : "Especialidades de Desbravadores", pages };
  const body = format === "json" ? JSON.stringify(data)
    : '<?xml version="1.0" encoding="UTF-8"?>\n<materiais extracted_at="' + data.extracted_at + '" type="' +
      xmlText(data.type) + '">' + pages.map(page => xmlElement("page", page)).join("") + "</materiais>\n";
  return { body, type: format === "json" ? "application/json" : "application/xml",
    filename: "mdawiki-especialidades" + (junior ? "-aventureiros" : "") + "." + format };
}

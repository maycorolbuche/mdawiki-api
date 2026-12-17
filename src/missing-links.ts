import type { Connection } from "mysql2/promise";
import MarkdownIt from "markdown-it";
import { decodeHTML } from "entities";
import { AccountError } from "./account-session";
import { adminTransaction, like, positiveId } from "./admin-directory";
import { decodeWikiUri } from "./markdown-syntax";
import { pageAddress } from "./page-address";
import { pageState } from "./page-editor";
import { pageQuery } from "./page-relations";
import { writePage } from "./page-write";

const parser = new MarkdownIt({ html: true });
interface Config { frontend: string; media: string; level: number }

function missingHref(slug: string) {
  if (/[/\\\x00-\x1f\x7f?#]|^(?:page@|imagem@)/iu.test(slug)) return null;
  const { identifier } = pageAddress(slug);
  return [...identifier].length >= 2 && [...identifier].length <= 250 ? "/" + identifier : null;
}

export async function missingLinksAdmin(db: Connection, query: URLSearchParams) {
  const size = 30;
  const base = `SELECT m.href AS id, SUBSTRING(m.href, 2) AS slug, COUNT(*) AS reference_count,
    COALESCE(MIN(NULLIF(m.link_text, '')), REPLACE(SUBSTRING(m.href, 2), '-', ' ')) AS title,
    MIN(CASE WHEN REPLACE(REPLACE(TRIM(m.link_text), ' ', '-'), '_', '-') = SUBSTRING(m.href, 2) COLLATE utf8mb4_unicode_ci
      THEN m.link_text END) AS slug_title FROM page_missing_links m JOIN pages p ON p.id = m.page_id
    WHERE NOT EXISTS (SELECT 1 FROM pages target WHERE target.identifier = SUBSTRING(m.href, 2))
    GROUP BY m.href`;
  const from = " FROM (" + base + ") missing";
  const pattern = like(query, 250);
  const filter = pattern ? " WHERE title LIKE (? COLLATE utf8mb4_unicode_ci) ESCAPE '!' OR slug COLLATE utf8mb4_unicode_ci LIKE (? COLLATE utf8mb4_unicode_ci) ESCAPE '!'" : "";
  const args = pattern ? [pattern, pattern] : [];
  const [count] = await pageQuery(db, "SELECT COUNT(*) AS total" + from + filter, args);
  const total = Number(count[0].total);
  const page = Math.min(Number(positiveId(query.get("page")) ?? 1), Math.max(1, Math.ceil(total / size)));
  const direction = query.get("order") === "asc" ? "ASC" : "DESC";
  const sort = query.get("sort") === "title" ? "title " + direction : "reference_count " + direction + ", title";
  const [rows] = await pageQuery(db, "SELECT *" + from + filter + " ORDER BY " + sort + ", id LIMIT ? OFFSET ?",
    [...args, size, (page - 1) * size]);
  const items = rows.map(({ slug_title, ...row }) => {
    const address = slug_title ? pageAddress(slug_title) : null;
    return { ...row, slug: address && "/" + address.identifier === row.id ? address.slug : row.slug };
  });
  return { items, total, page, page_size: size };
}

function destinationMatches(value: string, href: string, frontend: string) {
  const destination = decodeHTML(value);
  try {
    const url = new URL(destination, frontend);
    if (!["http:", "https:"].includes(url.protocol) ||
        !["mda.wiki.br", "www.mda.wiki.br", new URL(frontend).hostname].includes(url.hostname)) return false;
    const slug = decodeWikiUri(url.pathname.replace(/^\/+|\/+$/g, ""));
    return !!slug && missingHref(slug) === href;
  } catch {
    return false;
  }
}

function labelEnd(line: string, start: number) {
  let depth = 1;
  for (let i = start + 1; i < line.length; i++) {
    if (line[i] === "\\") { i++; continue; }
    if (line[i] === "[") depth++;
    if (line[i] === "]" && --depth === 0) return i;
  }
  return -1;
}

export function unlinkMissingMarkup(source: string, href: string, frontend: string) {
  if (!source.includes("](")) return source;
  const protectedLines = new Set<number>();
  for (const token of parser.parse(source, {})) {
    if (!["fence", "code_block", "html_block"].includes(token.type) || !token.map) continue;
    for (let i = token.map[0]; i < token.map[1]; i++) protectedLines.add(i);
  }
  return source.split(/(\r\n|\n|\r)/).map((line, index) => {
    if (index % 2 || protectedLines.has(index / 2)) return line;
    const parts: string[] = [];
    let segment = 0;
    for (let i = 0; i < line.length; i++) {
      if (line[i] === "\\") { i++; continue; }
      if (line[i] === "`") {
        const ticks = /^`+/.exec(line.slice(i))?.[0] ?? "`";
        const end = new RegExp("(?<!`)" + ticks + "(?!`)", "g");
        end.lastIndex = i + ticks.length;
        const closing = end.exec(line);
        i = closing ? closing.index + ticks.length - 1 : i + ticks.length - 1;
        continue;
      }
      if (line[i] !== "[" || line[i - 1] === "!") continue;
      const end = labelEnd(line, i);
      if (end < 0 || line[end + 1] !== "(") continue;
      const link = /^\([ \t]*(?:<([^<>]+)>|([^\s<>()]+))(?:[ \t]+(?:"[^"]*"|'[^']*'|\([^()]*\)))?[ \t]*\)/.exec(line.slice(end + 1));
      if (!link || !destinationMatches(link[1] || link[2], href, frontend)) continue;
      parts.push(line.slice(segment, i), line.slice(i + 1, end));
      segment = end + 1 + link[0].length;
      i = segment - 1;
    }
    return parts.join("") + line.slice(segment);
  }).join("");
}

export async function unlinkMissing(db: Connection, value: unknown, user: Record<string, unknown>, config: Config) {
  if (typeof value !== "string" || missingHref(value.slice(1)) !== value) {
    throw new AccountError(422, "invalid_slug", "Endereço de página inválido.");
  }
  return adminTransaction(db, async () => {
    const [target] = await pageQuery(db, "SELECT id FROM pages WHERE identifier = ? FOR UPDATE", [value.slice(1)]);
    if (target.length) throw new AccountError(409, "page_exists", "A página de destino já existe. Atualize a lista.");
    const [pages] = await pageQuery(db, `SELECT p.* FROM pages p WHERE EXISTS (
      SELECT 1 FROM page_missing_links m WHERE m.page_id = p.id AND m.href = ?) ORDER BY p.id FOR UPDATE`, [value]);
    let updated = 0;
    for (const page of pages) {
      const current = await pageState(db, page);
      const original = page.source ?? "";
      const source = unlinkMissingMarkup(original, value, config.frontend);
      const templates = structuredClone(current.templates);
      for (const template of templates) {
        if (template.template !== "person") continue;
        for (const position of template.meta.positions as Record<string, string>[]) {
          position.title = position.title.replace(/\[\[([^\[\]|]+)(?:\|([^\[\]]+))?\]\]/g,
            (match, destination: string, title?: string) => missingHref(pageAddress(destination.trim()).slug) === value
              ? title ?? destination : match);
        }
      }
      if (source === original && JSON.stringify(templates) === JSON.stringify(current.templates)) continue;
      await writePage(db, page.slug, { title: page.title, source, templates, base_version: current.base_version },
        user, config, "save", undefined, false, true);
      updated++;
    }
    const [remaining] = await pageQuery(db, `SELECT DISTINCT p.slug FROM page_missing_links m
      JOIN pages p ON p.id = m.page_id WHERE m.href = ?`, [value]);
    for (const page of remaining) await writePage(db, page.slug, {}, user, config, "rebuild", undefined, false);
    const [unsupported] = await pageQuery(db, "SELECT 1 FROM page_missing_links WHERE href = ? LIMIT 1", [value]);
    if (unsupported.length) {
      throw new AccountError(422, "unsupported_links", "Há referências em formatos que precisam ser editados manualmente. Nenhuma alteração foi salva.");
    }
    return { updated_pages: updated };
  });
}

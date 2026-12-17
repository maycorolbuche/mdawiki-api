import { Buffer } from "node:buffer";
import { decodeHTML } from "entities";
import type { Connection, RowDataPacket } from "mysql2/promise";
import { pageAddress } from "./page-address";
import { headingId } from "./markdown-syntax";

export function encodePathSegment(value: string) {
  return encodeURIComponent(value).replace(/[!'()*]/g, character =>
    "%" + character.charCodeAt(0).toString(16).toUpperCase());
}

function escapeAttribute(value: string) {
  const map: Record<string, string> = { "&": "&amp;", '"': "&quot;", "'": "&#039;", "<": "&lt;", ">": "&gt;" };
  return value.replace(/[&"'<>]/g, character => map[character]);
}

function internalSlug(href: string, frontend: URL) {
  const placeholder = "{{{url_site}}}";
  if (href.startsWith(placeholder)) {
    href = frontend.href.replace(/\/+$/, "") + "/" + href.slice(placeholder.length).replace(/^\/+/, "");
  }
  if (!/^(?:\/|https?:\/\/)/i.test(href)) return null;
  try {
    const url = new URL(href, frontend);
    if (!["http:", "https:"].includes(url.protocol) || url.username || url.password ||
      ![frontend.hostname, "mda.wiki.br", "www.mda.wiki.br"].includes(url.hostname)) return null;
    const base = frontend.pathname.replace(/\/+$/, "");
    const path = base && url.hostname === frontend.hostname && url.pathname.startsWith(base + "/")
      ? url.pathname.slice(base.length) : url.pathname;
    const slug = decodeURIComponent(path.replace(/^\/site\//i, "/").replace(/^\/+|\/+$/g, ""));
    if ([...slug].length > 250) return null;
    const name = slug.replace(/^i\//i, "");
    return !name || /[/\\\x00-\x1f]/.test(name) || /^page@/i.test(slug) ? null : slug;
  } catch {
    return null;
  }
}

export async function decorateArticleHtml(db: Connection, html: string, frontendUrl: string, maxLevel: number,
  media: string | null = null) {
  const frontend = new URL(frontendUrl);
  const anchors = /<a\b((?:"[^"]*"|'[^']*'|[^>"'])*)>([\s\S]*?)<\/a\s*>/gi;
  const images = new Map<string, RowDataPacket | null>();
  const pages = new Map<string, boolean>();
  const missing = new Map<string, { id: string; slug: string; title: string }>();
  const rendered: string[] = [];
  let offset = 0;

  for (const anchor of html.matchAll(anchors)) {
    const [original, attributes, body] = anchor;
    const href = /\s+href\s*=\s*(["'])(.*?)\1/is.exec(attributes);
    const slug = href && internalSlug(decodeHTML(href[2]), frontend);
    if (!href || !slug) continue;
    let newAttributes: string;
    let newBody = body;
    const image = /^(?:imagem@|i\/)(.+)$/iu.exec(slug);
    if (image) {
      const name = image[1];
      const identifier = pageAddress(name.replace(/^imagem@/iu, "")).identifier;
      if (!images.has(identifier) && identifier) {
        const [rows] = await db.query<RowDataPacket[]>(media
          ? `SELECT i.slug, f.storage_key FROM images i LEFT JOIN files f ON f.id = i.file_id
            WHERE i.identifier = ? AND i.access_level_id <= ?`
          : "SELECT slug FROM images WHERE identifier = ? AND access_level_id <= ?",
        [Buffer.from(identifier), maxLevel]);
        images.set(identifier, rows[0] ?? null);
      }
      const file = images.get(identifier);
      const destination = frontendUrl.replace(/\/+$/, "") + "/i/" + encodePathSegment(file?.slug || name);
      newAttributes = attributes.replace(href[0], ' href="' + escapeAttribute(destination) + '"');
      if (file && media) {
        newBody = body.replace(/(<img\b[^>]*?\s+src\s*=\s*)(["'])([^"']*)\2/gi, (src, start, _quote, path) =>
          /@imgs_wiki(?:_mini|_cp)?\/|\/(?:wiki|wiki_mini|wiki_cp)\/|\/articles\/[a-f0-9]{64}\.|img_nao_encontrada\.|^imagem@/i.test(path)
            ? start + '"' + escapeAttribute(media + "/" + (file.storage_key ?? "assets/img_nao_encontrada.svg")) + '"' : src);
      }
    } else {
      if (!media) continue;
      const identifier = pageAddress(slug).identifier;
      if (!pages.has(identifier) && identifier) {
        const [rows] = await db.query<RowDataPacket[]>("SELECT id FROM pages WHERE identifier = ?", [Buffer.from(identifier)]);
        pages.set(identifier, rows.length > 0);
      }
      if (pages.get(identifier)) continue;
      const id = headingId(slug);
      if (!missing.has(id)) {
        const title = decodeHTML(body.replace(/<[^>]*>/g, "")).trim() || slug.replaceAll("_", " ");
        missing.set(id, { id, slug, title });
      }
      const classAttribute = /(\sclass\s*=\s*)(["'])(.*?)\2/is;
      newAttributes = classAttribute.test(attributes)
        ? attributes.replace(classAttribute, (_, before, quote, css) => before + quote + css + " text-danger" + quote)
        : attributes + ' class="text-danger"';
    }
    const index = anchor.index;
    rendered.push(html.slice(offset, index), "<a" + newAttributes + ">" + newBody + "</a>");
    offset = index + original.length;
  }
  rendered.push(html.slice(offset));
  return { html: rendered.join(""), missing_links: [...missing.values()] };
}

export async function revisionImageLinks(db: Connection, html: string, frontend: string, level: number) {
  return (await decorateArticleHtml(db, html, frontend, level)).html;
}

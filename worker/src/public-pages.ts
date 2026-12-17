import type { Connection, RowDataPacket } from "mysql2/promise";
import { decodeHTML } from "entities";
import { decorateArticleHtml, encodePathSegment } from "./article-html";
import { localTime } from "./account-session";
import { pageAddress } from "./page-address";
import { pageQuery } from "./page-relations";
import { writePage } from "./page-write";
import { publicPage, mediaUrl, shorten } from "./public-catalog";

interface Config { frontend: string; media: string; level: number }
type Id = string | number;
const select = `SELECT p.id, p.slug, p.title, p.kind, p.rendered_html AS html, p.plain_text AS text,
  p.rebuilt_at, COALESCE(p.rebuilt_at, p.updated_at) AS updated_at,
  (SELECT f.storage_key FROM page_images m JOIN images i ON i.id = m.image_id JOIN files f ON f.id = i.file_id
      WHERE m.page_id = p.id AND COALESCE(m.is_template, 0) = 0 AND i.access_level_id <= ?
      ORDER BY m.position, m.id LIMIT 1) AS image
  FROM pages p WHERE ${publicPage}`;

const linkMappings = {
  "@imgs_wiki/": "wiki/", "@imgs_wiki_mini/": "wiki_mini/", "@imgs_wiki_cp/": "wiki_cp/",
  "@imgs_user/": "users/", "@imgs/": "assets/",
};

function rewriteMedia(html: string, { frontend, media }: Config) {
  const prefixes = ["https://mda.wiki.br/site/", "http://mda.wiki.br/site/", "https://www.mda.wiki.br/site/",
    "http://www.mda.wiki.br/site/", "https://mda.wiki.br/", "http://mda.wiki.br/", frontend + "/site/",
    frontend + "/", "{{{url_diretorio}}}", "{{{url_site}}}", "/site/", ""];
  for (const prefix of prefixes) {
    for (const [old, replacement] of Object.entries(linkMappings)) {
      html = html.replaceAll(prefix + old, media + "/" + replacement);
    }
  }
  return html.replaceAll("{{{url_diretorio}}}", media + "/")
    .replaceAll(media + "/assets/img_nao_encontrada.png", media + "/assets/img_nao_encontrada.svg");
}

function plain(value: string) { return decodeHTML(value.replace(/<[^>]*>/g, "")); }

async function studyMaterial(html: string) {
  const match = /<table\b[^>]*\sclass\s*=\s*['"]templ_especialidade_dbv['"][^>]*>(?:(?!<\/table>).)*<\/table>\s*<\/div>\s*<template\b[^>]*\sclass\s*=\s*['"]mda-code['"][^>]*>(.*?)<\/template>/is.exec(html);
  if (!match) return null;
  const code = plain(match[1]).trim();
  if (!/^[A-Za-z0-9][A-Za-z0-9_-]{1,39}$/.test(code)) return null;
  try {
    const response = await fetch("https://plus.mda.wiki.br/meta/" + encodePathSegment(code) + ".json",
      { redirect: "manual", signal: AbortSignal.timeout(2000), cf: { cacheTtlByStatus: { "200": 3600, "404": 300 } } });
    if (!response.ok) return null;
    const reader = response.body?.getReader();
    if (!reader) return null;
    const decoder = new TextDecoder();
    let text = "";
    let bytes = 0;
    while (true) {
      const chunk = await reader.read();
      if (chunk.done) break;
      bytes += chunk.value.byteLength;
      if (bytes > 65536) {
        await reader.cancel();
        return null;
      }
      text += decoder.decode(chunk.value, { stream: true });
    }
    const raw = (JSON.parse(text + decoder.decode()) as { url?: unknown }).url;
    if (typeof raw !== "string" || new TextEncoder().encode(raw).length > 2048) return null;
    const url = new URL(raw);
    return url.protocol === "https:" && url.hostname === "plus.mda.wiki.br" &&
      !url.username && !url.password && !url.port ? raw : null;
  } catch {
    return null;
  }
}

async function relationCards(db: Connection, from: string, where: string, args: (Id | null)[], random = false) {
  const sql = `SELECT DISTINCT p.id, p.slug, COALESCE(p.title, p.slug) AS title FROM ${from} WHERE ${where} AND ${publicPage}`;
  const [cards] = await pageQuery(db,
    random ? "SELECT * FROM (" + sql + ") AS candidates ORDER BY RAND() LIMIT 5" : sql + " ORDER BY title, p.id", args);
  return cards.map(card => ({ ...card, id: String(card.id) }));
}

export async function missingPage(db: Connection, slug: string) {
  const { identifier } = pageAddress(slug);
  const fallback = slug.replace(/[-_]/g, " ");
  if (!identifier) return { title: fallback, mentions: [] };
  const [rows] = await pageQuery(db, "SELECT id, kind, title FROM pages WHERE identifier = ?", [identifier]);
  const page = rows[0];
  const title = page?.kind !== "system" && page?.title ? page.title : fallback;
  const mentions = await relationCards(db, `(SELECT page_id FROM page_missing_links WHERE href = ?
    UNION SELECT page_id FROM page_links WHERE target_page_id = ?) l JOIN pages p ON p.id = l.page_id`,
  "p.id <> ?", ["/" + identifier, page?.id ?? null, page?.id ?? 0]);
  return { title, mentions };
}

async function present(db: Connection, row: RowDataPacket, config: Config) {
  const { frontend, media, level } = config;
  const decorated = await decorateArticleHtml(db, row.html ?? "", frontend, level, media);
  const raw = rewriteMedia(decorated.html, config);
  const html = raw.replaceAll("{{{url_site}}}", frontend + "/")
    .replace(/(href=['"])https?:\/\/mda\.wiki\.br\/([^'"<>]*)/gi, (_, start, path) => start + frontend + "/" + path);
  const [disambiguations] = await pageQuery(db, `SELECT d.name, d.slug FROM disambiguations d
    JOIN disambiguation_pages dp ON dp.disambiguation_id = d.id JOIN pages p ON p.id = dp.page_id
    WHERE p.id = ? AND p.kind = 'article' AND p.is_searchable = 1 AND CHAR_LENGTH(p.identifier) > 1
      AND CHAR_LENGTH(TRIM(REPLACE(REPLACE(REPLACE(COALESCE(p.source, ''), CHAR(9), ' '), CHAR(10), ' '), CHAR(13), ' '))) > 0
    ORDER BY d.name, d.id`, [row.id]);
  const mentions = await relationCards(db, "page_links l JOIN pages p ON p.id = l.page_id",
    "l.target_page_id = ? AND p.id <> ?", [row.id, row.id]);
  const related = await relationCards(db, `page_categories own JOIN page_categories related
    ON related.category_id = own.category_id JOIN pages p ON p.id = related.page_id`,
    "own.page_id = ? AND p.id <> ?", [row.id, row.id], true);
  const [categories] = await pageQuery(db, `SELECT p.id, p.slug, COALESCE(p.title, p.slug) AS title
    FROM page_categories c JOIN pages p ON p.id = c.category_id
    WHERE c.page_id = ? AND ${publicPage} ORDER BY c.position, c.id`, [row.id]);
  const [members] = await pageQuery(db, `SELECT p.id, p.slug, COALESCE(p.title, p.slug) AS title
    FROM page_categories c JOIN pages p ON p.id = c.page_id
    WHERE c.category_id = ? AND ${publicPage} ORDER BY p.title, p.id`, [row.id]);
  const [redirect] = await pageQuery(db, `SELECT p.slug, COALESCE(p.title, p.slug) AS title
    FROM page_redirects r JOIN pages p ON p.id = r.target_page_id
    WHERE r.page_id = ? AND ${publicPage} ORDER BY r.position, r.id LIMIT 1`, [row.id]);
  const categoryCard = (entry: RowDataPacket) => ({ id: String(entry.id), slug: entry.slug, title: entry.title });
  return {
    id: String(row.id), slug: row.slug, title: decodeHTML(row.title ?? row.slug), html,
    study_material_url: await studyMaterial(raw), description: shorten(plain(row.text ?? "")),
    image: mediaUrl(media, row.image), updated_at: row.updated_at ?? null,
    canonical_url: frontend + "/" + encodePathSegment(row.slug) + "/",
    categories: categories.map(categoryCard), disambiguations, mentions, related_pages: related,
    category_members: members.map(categoryCard), missing_links: decorated.missing_links,
    redirect_slug: redirect[0]?.slug ?? null, redirect_title: redirect[0] ? decodeHTML(redirect[0].title) : null,
    image_usage: [], read_only: row.kind === "image",
  };
}

export async function publicPages(db: Connection, limit: number, after: string, config: Config) {
  const [rows] = await pageQuery(db, select + " AND p.id > CAST(? AS UNSIGNED) ORDER BY p.id LIMIT ?",
    [config.level, after || "0", limit + 1]);
  const data = [];
  for (const row of rows.slice(0, limit)) data.push(await present(db, row, config));
  return { data, next_cursor: rows.length > limit ? data.at(-1)?.id ?? null : null };
}

export async function publicPageBySlug(db: Connection, slug: string, config: Config, rebuild: boolean,
  serializeRebuild: (write: () => Promise<unknown>) => Promise<unknown> = write => write()) {
  const { identifier } = pageAddress(slug);
  if (!identifier) return null;
  const find = () => pageQuery(db, select + " AND p.identifier = ?", [config.level, identifier]);
  let [[row]] = await find();
  if (row && row.kind !== "image" && rebuild) {
    const cutoff = localTime(new Date(Date.now() - 3 * 86400 * 1000));
    if (!row.rebuilt_at || row.rebuilt_at < cutoff) {
      const storedSlug = String(row.slug);
      await serializeRebuild(() => writePage(db, storedSlug, {}, { role: "admin", ID: 0 }, config, "rebuild", cutoff));
      [[row]] = await find();
    }
  }
  return row ? present(db, row, config) : null;
}

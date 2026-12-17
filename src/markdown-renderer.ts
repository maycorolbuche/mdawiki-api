import { randomBytes } from "node:crypto";
import { Buffer } from "node:buffer";
import MarkdownIt from "markdown-it";
import { load } from "cheerio/slim";
import type { Connection, RowDataPacket } from "mysql2/promise";
import { AccountError } from "./account-session";
import { encodePathSegment } from "./article-html";
import { pageAddress } from "./page-address";
import { normalizeTemplates, phpTrim } from "./page-templates";
import { escapeHtml, renderTemplates } from "./template-html";
import { decodeWikiUri, headingId, orderedListStart, outsideFences, wikiSection, youtubeId } from "./markdown-syntax";

const converter = new MarkdownIt({ html: true, linkify: true, maxNesting: 50 });
converter.renderer.rules.html_inline = () => "";
converter.renderer.rules.html_block = () => "";

interface RenderConfig {
  frontend: string;
  media: string;
  level: number;
}
interface ImageReference {
  name: string; url: string; image_id: number | string | null; template: "S" | "N";
}
export interface RenderedPage {
  html: string; text: string; markdown: true;
  categories: { title: string }[];
  links: { id: string; slug: string; title: string; hash: string }[];
  external_links: { url: string; title: string }[];
  includes: [string, string][];
  templates: string[];
  images: string[];
  image_refs: ImageReference[];
  videos: string[];
  headings: { title: string; id: string; level: number }[];
  redirect: null;
}

const empty = (): RenderedPage => ({ html: "", text: "", markdown: true, categories: [], links: [],
  external_links: [], includes: [], templates: [], images: [], image_refs: [], videos: [], headings: [], redirect: null });
const allowedColor = /^(?:#[0-9a-f]{3,8}|[a-z]{1,20})$/i;
const imagePlaceholder = "assets/img_nao_encontrada.svg";

export function markdownLookup(db: Connection) {
  const cache = new Map<string, RowDataPacket | null>();
  return async (name: string) => {
    const { identifier } = pageAddress(name);
    if (!identifier) return null;
    if (!cache.has(identifier)) {
      const [rows] = await db.query<RowDataPacket[]>(`
        SELECT id, slug, source, kind, is_searchable FROM pages WHERE identifier = ?`, [Buffer.from(identifier)]);
      cache.set(identifier, rows[0] ?? null);
    }
    return cache.get(identifier) ?? null;
  };
}

type PageLookup = ReturnType<typeof markdownLookup>;

export async function normalizeWikiLinks(source: string, lookup: PageLookup) {
  if (!source.includes("[[")) return source;
  const links = new Map<string, string>();
  const nonce = "mdawikiref" + randomBytes(12).toString("hex");
  const staged = outsideFences(source, line => /^(?: {4}|\t)/.test(line) ? line :
    line.replace(/(`+).*?\1|(?<![\\\[])\[\[([^\[\]]+)\]\](?![\](])/gu, (match, ticks, body: string | undefined) => {
      if (ticks || body === undefined) return match;
      const token = nonce + links.size + "x";
      links.set(token, body);
      return token;
    }));
  const replacements = new Map<string, string>();
  for (const [token, body] of links) {
    const [name, label] = body.split(/\|(.*)/s, 2);
    const target = phpTrim(name);
    let destination: string | undefined;
    if (/^https?:\/\//i.test(target)) {
      destination = "<" + target.replace(/[ <>]/g, ch => encodePathSegment(ch)) + ">";
    } else {
      const image = /^(?:imagem@|\/?i\/)(.+)$/iu.exec(target);
      if (image) {
        const address = pageAddress(image[1]);
        if (address.identifier) destination = "/i/" + address.slug;
      } else {
        const [page, hash] = target.split(/#(.*)/s, 2);
        const address = pageAddress(page);
        if (!page || address.identifier) {
          const row = page ? await lookup(page) : null;
          destination = (page ? "/" + (row?.slug ?? address.slug) : "") +
            (hash ? "#" + encodePathSegment(headingId(hash)) : "");
        }
      }
    }
    replacements.set(token, destination === undefined ? "[[" + body + "]]"
      : "[" + (label || name).replace(/[\[\]]/g, "\\$&") + "](" + destination + ")");
  }
  return staged.replace(new RegExp(nonce + "\\d+x", "g"), token => replacements.get(token) ?? token);
}

export async function renderMarkdown(db: Connection, source: string, slug: string, config: RenderConfig,
  ancestors: string[] = [], lookup = markdownLookup(db), templates: ReturnType<typeof normalizeTemplates> = []): Promise<RenderedPage> {
  const id = headingId(slug);
  if (ancestors.includes(id) || ancestors.length > 8) {
    throw new AccountError(422, "include_cycle", "Inclusão circular ou profunda demais: " + slug);
  }
  const stack = [...ancestors, id];
  const rendered = empty();
  const prefix = "mdawiki" + randomBytes(12).toString("hex");
  const tokens = new Map<string, [string, string]>();
  const stash = (kind: string, value: string) => {
    const key = prefix + tokens.size + "x";
    tokens.set(key, [kind, value]);
    return key;
  };
  const tokenPattern = new RegExp("^" + prefix + "\\d+x");
  let alphabeticalIndent: number | null = null;
  const prepared = outsideFences(source, line => {
    line = line.replace(/(`+).*?\1|\{\{(?:TamanhoTexto:[^{}\r\n]*|\/TamanhoTexto)\}\}|(?<!\\)\[([^\[\]]+)\]\{tamanho=[1-7]\}/giu,
      (match, ticks, label) => ticks ? match : (label ?? ""));
    if (alphabeticalIndent !== null && line.trim()) {
      const indent = /^ */.exec(line)?.[0].length ?? 0;
      if (indent === alphabeticalIndent - 1 && /^ *[-+*][ \t]+\S/.test(line)) line = " " + line;
      else if (indent < alphabeticalIndent) alphabeticalIndent = null;
    }
    const ordered = /^( *)([a-z]+|[IVXLCDM]+)\.(?:[ \t]+(\S.*))?[ \t]*$/.exec(line);
    if (ordered) {
      const [, indent, label, content] = ordered;
      const start = orderedListStart(label);
      if (start) {
        const roman = /^[A-Z]+$/.test(label);
        alphabeticalIndent = !roman && indent ? indent.length + label.length + 2 : null;
        const marker = "1" + "0".repeat(roman ? 0 : Math.min(8, Math.max(0, label.length - 4))) + ")";
        line = indent + marker + " ".repeat(Math.max(1, label.length + 2 - marker.length)) +
          stash(roman ? "roman" : "alpha", start) + (content ?? "");
      }
    }
    const single = /^\s*::(video|incluir)\[([^\]]+)\](?:\{([^}]+)\})?\s*$/.exec(line);
    if (single) return "\n" + stash(single[1], single[2] + "\n" + (single[3] ?? "")) + "\n";
    const block = /^\s*:::(?:(galeria|veja-tambem|alinhamento|colunas|cor)(?:\{([^}]+)\})?)?\s*$/.exec(line);
    if (block) return "\n" + stash(block[1] ?? "close", block[2] ?? "") + "\n";
    if (/^\s*<!--.*-->\s*$/.test(line)) return "";
    if (/^\s*\|/.test(line)) {
      line = line.replace(/(?<=\|)[ \t]*::video\[([^\]|\n]+)\](?:\{([^}|\n]+)\})?[ \t]*(?=\||$)/g,
        (_, target: string, options?: string) => " " + stash("video", target + "\n" + (options ?? "")) + " ");
    }
    return line.replace(/(`+).*?\1|\{(?:align|width|height|caption|link|cor|alinhamento)=[^{}]+\}|\{(?:sub|sup|sublinhado|quebra)\}/gu,
      (match, ticks) => ticks ? match : stash("attribute", match.slice(1, -1)));
  });
  const $ = load(converter.render(prepared), { xml: { xmlMode: false, decodeEntities: true, encodeEntities: "utf8" } }, false);

  for (const node of $("li").toArray()) {
    // The marker is always at the start of the first text node of the item.
    const first = $(node).contents().first();
    const textNode = first[0]?.type === "text" ? first[0] : first.contents().first()[0];
    if (textNode?.type !== "text") continue;
    const marker = tokenPattern.exec(textNode.data)?.[0];
    if (!marker) continue;
    const [kind, start] = tokens.get(marker) ?? [];
    const list = $(node).parent("ol");
    if (!list.length || (kind !== "alpha" && kind !== "roman") || !start) continue;
    if (list.children().first()[0] === node) list.attr({ type: kind === "alpha" ? "a" : "I", start });
    textNode.data = textNode.data.slice(marker.length);
  }
  for (const node of $("h1,h2,h3,h4,h5,h6").toArray()) {
    const title = $(node).text();
    const anchor = headingId(title);
    $(node).attr("id", anchor);
    rendered.headings.push({ title, id: anchor, level: Number(node.name.slice(1)) });
  }

  const blocks: string[] = [];
  for (const element of $("p,a:has(img)").toArray()) {
    if (element.name === "p") {
      const operation = tokens.get($(element).text())?.[0];
      if (operation === "close") blocks.pop();
      else if (operation && ["galeria", "veja-tambem", "alinhamento", "colunas", "cor"].includes(operation)) blocks.push(operation);
    } else if (blocks.includes("galeria")) $(element).attr("class", "wiki-gallery-item");
  }
  for (const cell of $("th,td").toArray()) {
    const token = $(cell).text();
    if (tokens.get(token)?.[0] === "video") $(cell).empty().append($("<p>").text(token));
  }

  const imageCache = new Map<string, RowDataPacket | null>();
  const findImage = async (name: string) => {
    const { identifier } = pageAddress(name.replace(/^imagem@/iu, ""));
    if (!imageCache.has(identifier)) {
      const [rows] = await db.query<RowDataPacket[]>(`
        SELECT i.id, i.slug, f.storage_key FROM images i LEFT JOIN files f ON f.id = i.file_id
        WHERE i.identifier = ? AND i.access_level_id <= ?`, [Buffer.from(identifier), config.level]);
      imageCache.set(identifier, rows[0] ?? null);
    }
    return imageCache.get(identifier);
  };

  for (const node of $("img").toArray()) {
    const item = $(node);
    const sourceUrl = item.attr("src") ?? "";
    const match = /^\/i\/([^/?#]+)$/.exec(sourceUrl);
    if (!match) {
      rendered.images.push(sourceUrl);
      continue;
    }
    const name = decodeWikiUri(match[1]);
    const file = await findImage(name);
    const url = config.media.replace(/\/+$/, "") + "/" + (file?.storage_key ?? imagePlaceholder);
    rendered.image_refs.push({ name, url, image_id: file?.id ?? null, template: "N" });
    rendered.templates.push("Imagem:" + name);
    item.attr("src", url);
    const attributes: Record<string, string> = {};
    const next = node.next;
    if (next?.type === "text") {
      let token: string | undefined;
      while ((token = tokenPattern.exec(next.data)?.[0])) {
        const [, value] = tokens.get(token) ?? [];
        if (value === undefined) break;
        const [key, option = ""] = value.split(/=(.*)/s, 2);
        attributes[key] = decodeWikiUri(option);
        next.data = next.data.slice(token.length);
      }
    }
    const alignment = attributes.align;
    const frame = $("<span>").attr("class", "wiki-image" +
      (["left", "right", "center"].includes(alignment) ? " wiki-image-" + alignment : ""));
    for (const dimension of ["height", "width"]) {
      if (/^[1-9]\d{0,3}$/.test(attributes[dimension] ?? "")) item.attr(dimension, attributes[dimension]);
    }
    if (!Object.hasOwn(attributes, "width")) item.attr("style", "max-width:150px");
    const parentIsLink = item.parent().is("a");
    item.replaceWith(frame);
    const href = attributes.link ?? "/i/" + encodePathSegment(file?.slug ?? name);
    if (!parentIsLink && href !== "-" && !/[\x00-\x20\x7f]/.test(href) && /^(?:\/(?![/\\])|https?:\/\/)/i.test(href)) {
      frame.append($("<a>").attr({ href, "data-image-click": "1" }).append(item));
    } else frame.append(item);
    if (Object.hasOwn(attributes, "caption")) {
      const caption = load(converter.render(attributes.caption), { xml: { xmlMode: false, encodeEntities: "utf8" } }, false);
      const first = caption.root().children().first();
      frame.append($("<span>").attr("class", "wiki-image-caption")
        .html(first.is("p") ? first.html() ?? "" : escapeHtml(attributes.caption)));
    }
  }

  const frontend = new URL(config.frontend);
  for (const node of $("a").toArray()) {
    const item = $(node);
    if (item.attr("data-image-click") === "1") {
      item.removeAttr("data-image-click");
      continue;
    }
    const href = item.attr("href") ?? "";
    let url: URL;
    try { url = new URL(href, frontend); } catch { continue; }
    const explicitHost = /^(?:[a-z][a-z0-9+.-]*:\/\/|\/\/)/i.test(href);
    if (!["https:", "http:"].includes(url.protocol)) continue;
    if (explicitHost && ![frontend.hostname, "mda.wiki.br", "www.mda.wiki.br"].includes(url.hostname)) {
      if (/^https?:/i.test(href)) rendered.external_links.push({ url: href, title: item.text() });
      continue;
    }
    const path = href.startsWith("#") || href.startsWith("?") || !href ? ""
      : decodeWikiUri(url.pathname.replace(/^\/+|\/+$/g, ""));
    const hash = decodeWikiUri(url.hash.slice(1));
    if ((!path && (!hash || explicitHost)) || path.includes("/")) continue;
    const address = pageAddress(path || slug);
    if (!address.identifier) continue;
    const target = await lookup(address.slug);
    const name = target?.slug ?? address.slug;
    rendered.links.push({ id: address.identifier, slug: name, title: item.text(), hash });
    item.attr("href", (path ? config.frontend.replace(/\/+$/, "") + "/" + encodePathSegment(name) : "") +
      (hash ? "#" + encodePathSegment(headingId(hash)) : ""));
  }

  const index = load($.html(), { xml: { xmlMode: false, decodeEntities: true, encodeEntities: "utf8" } }, false);
  index(".wiki-image-caption,.wiki-gallery-item").remove();
  rendered.text = phpTrim(inline(index.root().text(), tokens, prefix, true));

  const fragments = new Map<string, string>();
  for (const node of $("p").toArray()) {
    const token = $(node).text();
    const operation = tokens.get(token);
    if (!operation) continue;
    const [kind, options] = operation;
    const [target, settings = ""] = options.split("\n", 2);
    let result: string;
    if (kind === "video") {
      const video = youtubeId(target);
      if (!video) throw new AccountError(422, "invalid_video", "Vídeo não reconhecido.");
      const dimensions: Record<string, string> = { width: "560", height: "315" };
      for (const setting of settings.split(/\s+/).filter(Boolean)) {
        const pair = /^(width|height)=([1-9]\d{0,3})$/.exec(setting);
        if (!pair) throw new AccountError(422, "invalid_video", "Dimensão de vídeo inválida.");
        dimensions[pair[1]] = pair[2];
      }
      rendered.videos.push(target);
      result = `<iframe width="${dimensions.width}" height="${dimensions.height}" src="https://www.youtube-nocookie.com/embed/${video}" title="Vídeo do YouTube" loading="lazy" allowfullscreen></iframe>`;
    } else if (kind === "incluir") {
      const [path, fragment = ""] = target.replace(/^\/+/, "").split(/#(.*)/s, 2);
      const name = decodeWikiUri(path);
      let page = await lookup(name);
      const visited = new Set<unknown>();
      while (page && page.is_searchable && page.kind === "article" && !phpTrim(page.source ?? "")) {
        if (visited.has(page.id)) { page = null; break; }
        visited.add(page.id);
        const [redirects] = await db.query<RowDataPacket[]>(`
          SELECT p.slug FROM page_redirects r JOIN pages p ON p.id = r.target_page_id
          WHERE r.page_id = ? ORDER BY r.position, r.id LIMIT 1`, [page.id]);
        if (!redirects[0]) break;
        page = await lookup(redirects[0].slug);
      }
      if (!page?.is_searchable || ["system", "image"].includes(page.kind)) {
        result = "<strong>Página incluída não encontrada: " + escapeHtml(name) + "</strong>";
      } else {
        const section = settings === "parte=introducao" ? "!" : fragment;
        rendered.includes.push([page.slug, section]);
        const includedTemplates = section === "" || section === "!" ? await storedPageTemplates(db, page.id) : [];
        const included = await renderMarkdown(db, wikiSection(page.source ?? "", section, settings !== "subsecoes=nao"),
          page.slug, config, stack, lookup, includedTemplates);
        rendered.links.push(...included.links);
        rendered.external_links.push(...included.external_links);
        rendered.templates.push(...included.templates);
        rendered.images.push(...included.images);
        rendered.image_refs.push(...included.image_refs);
        rendered.videos.push(...included.videos);
        rendered.headings.push(...included.headings);
        result = included.html;
      }
    } else if (kind === "close") {
      const tag = blocks.pop();
      if (!tag) throw new AccountError(422, "invalid_block", "Fechamento de bloco sem abertura.");
      result = "</" + tag + ">";
    } else if (["galeria", "veja-tambem", "alinhamento", "cor", "colunas"].includes(kind)) {
      const tag = kind === "veja-tambem" ? "aside" : "div";
      const name = kind === "galeria" ? "imagens wiki-gallery" : kind === "veja-tambem" ? "wiki-related"
        : kind === "colunas" ? "colunas" : "";
      const color = /^valor=(.*)$/.exec(target)?.[1] ?? "";
      const style = kind === "alinhamento" ? "text-align:" +
        (target === "lado=direita" ? "right" : target === "lado=centro" ? "center" : "left")
        : kind === "cor" && allowedColor.test(color) ? "color:" + color
        : kind === "colunas" ? "column-count:" + Math.max(1, Math.min(6, parseInt(target.slice(11), 10) || 0))
        : "";
      blocks.push(tag);
      result = `<${tag} class="${name}" style="${style}">`;
    } else continue;
    fragments.set(token, result);
    $(node).replaceWith("<!--" + token + "-->");
  }
  if (blocks.length) throw new AccountError(422, "invalid_block", "Há um bloco Markdown sem fechamento.");
  rendered.html = inline($.html().replace(new RegExp("<!--(" + prefix + "\\d+x)-->", "g"),
    (_, token) => fragments.get(token) ?? ""), tokens, prefix);
  const card = empty();
  const cardHtml = await renderTemplates(templates, slug, async (target, width, template = false) => {
    const name = pageAddress(target).slug;
    if (!name) throw new AccountError(422, "invalid_page_templates", "Imagem do template inválida.");
    const file = await findImage(name);
    const url = config.media.replace(/\/+$/, "") + "/" + (file?.storage_key ?? imagePlaceholder);
    card.images.push(url);
    card.image_refs.push({ name, url, image_id: file?.id ?? null, template: template ? "S" : "N" });
    card.templates.push("Imagem:" + name);
    const size = width === "100%" ? ' style="width:100%;max-width:100%;height:auto"' : ` width="${width}"`;
    return `<a href="/i/${encodePathSegment(file?.slug ?? name)}"><img src="${escapeHtml(url)}" alt="${escapeHtml(name)}"${size}></a>`;
  }, async (target, title) => {
    const address = pageAddress(target);
    if (!address.identifier) return escapeHtml(title);
    const page = await lookup(address.slug);
    const name = page?.slug ?? address.slug;
    card.links.push({ id: address.identifier, slug: name, title, hash: "" });
    return '<a' + (page ? "" : ' class="link_nok text-danger"') + ' href="' +
      escapeHtml(config.frontend.replace(/\/+$/, "") + "/" + encodePathSegment(name) + "/") + '">' + escapeHtml(title) + "</a>";
  });
  rendered.links.unshift(...card.links);
  rendered.images.unshift(...card.images);
  rendered.image_refs.unshift(...card.image_refs);
  rendered.templates.unshift(...card.templates);
  rendered.html = cardHtml + rendered.html;
  return rendered;
}

function inline(html: string, tokens: Map<string, [string, string]>, prefix: string, plain = false) {
  const pattern = new RegExp("\\[([^\\[\\]\\n]+)\\](" + prefix + "\\d+x)", "g");
  const indexed = html.replace(pattern, (original, label: string, token: string) => {
    const [, attribute = ""] = tokens.get(token) ?? [];
    const [key, value] = attribute.split("=", 2);
    if (key === "sub" || key === "sup") return plain ? label : `<${key}>${label}</${key}>`;
    if (key === "sublinhado") return plain ? label : "<u>" + label + "</u>";
    if (key === "cor" && allowedColor.test(value ?? "")) return plain ? label : `<span style="color:${value}">${label}</span>`;
    if (key === "alinhamento" && ["centro", "direita"].includes(value)) {
      return plain ? label : `<span class="d-block ${value === "centro" ? "text-center" : "text-end"}">${label}</span>`;
    }
    return original;
  });
  return indexed.replace(new RegExp(prefix + "\\d+x", "g"), token => {
    const [kind, value] = tokens.get(token) ?? [];
    if (plain || kind !== "attribute") return "";
    return value === "quebra" ? "<br>" : escapeHtml("{" + value + "}");
  });
}


export async function storedPageTemplates(db: Connection, pageId: number | string) {
  const [rows] = await db.query<RowDataPacket[]>(
    "SELECT template, meta FROM page_templates WHERE page_id = ?", [pageId]);
  return normalizeTemplates(rows.map(row => ({
    template: row.template, meta: typeof row.meta === "string" ? JSON.parse(row.meta) : row.meta,
  })), true);
}

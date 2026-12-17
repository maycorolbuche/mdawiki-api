import { Buffer } from "node:buffer";
import type { Connection, RowDataPacket } from "mysql2/promise";
import { caseFold } from "unicode-case-folding";
import { AccountError, localTime } from "./account-session";
import { revisionImageLinks } from "./article-html";
import { normalizeWikiLinks, markdownLookup, renderMarkdown, storedPageTemplates } from "./markdown-renderer";
import { pageAddress } from "./page-address";
import { existingPage, newAddress, pageState, pageVersion } from "./page-editor";
import { editedCategories, pageQuery, redirectDestination, replaceRelations, resolveMissing, validateRedirect } from "./page-relations";
import { normalizeTemplates, phpTrim } from "./page-templates";
import { equal } from "./password";

interface Config {
  frontend: string; media: string; level: number;
  notify?: (action: "new" | "update", article: { title: string; source: string; slug: string }, actor: User) => Promise<void>;
}
type Body = Record<string, unknown>;
type User = Record<string, unknown>;
type Id = number | string;

function requireEditor(user: User, rebuild = false) {
  if (user.role !== "user" && user.role !== "admin") {
    throw new AccountError(403, "permission_denied", "Você não tem permissão para alterar páginas.");
  }
  if (rebuild && user.role !== "admin") throw new AccountError(403, "permission_denied", "Acesso restrito a administradores.");
}

function assertFormat(body: Body) {
  if (Object.hasOwn(body, "format") && body.format !== "markdown") {
    throw new AccountError(409, "edit_conflict", "Recarregue com uma versão do editor que aceite Markdown.");
  }
}

function sourceText(value: unknown) {
  if (typeof value !== "string" || Buffer.byteLength(value) > 500000 ||
      /[\uD800-\uDFFF]/u.test(value)) {
    throw new AccountError(422, "invalid_page", "Conteúdo inválido (limite de 500 KB).");
  }
  return value;
}

function parsed(value: unknown) { return typeof value === "string" ? JSON.parse(value) : value; }

export async function previewPage(db: Connection, slug: string, body: Body, user: User, config: Config) {
  requireEditor(user);
  const page = await existingPage(db, slug);
  const canonical = page?.slug ?? newAddress(slug).slug;
  const templates = Object.hasOwn(body, "templates") ? normalizeTemplates(body.templates)
    : page ? await storedPageTemplates(db, page.id) : [];
  assertFormat(body);
  const lookup = markdownLookup(db);
  const source = await normalizeWikiLinks(sourceText(body.source), lookup);
  const outcome = await renderMarkdown(db, source, canonical, config, [], lookup, templates);
  return { html: await revisionImageLinks(db, outcome.html, config.frontend, config.level) };
}

function duplicate(error: unknown) {
  return !!error && typeof error === "object" && "errno" in error && error.errno === 1062;
}

function words(value: string) {
  return caseFold(value).normalize("NFD").replace(/\p{M}+/gu, "").replace(/[^\p{L}\p{N}]+/gu, " ").trim();
}

async function syncDisambiguations(db: Connection, id: Id) {
  await pageQuery(db, "DELETE FROM disambiguation_pages WHERE page_id = ?", [id]);
  const [pages] = await pageQuery(db, `SELECT title FROM pages WHERE id = ? AND kind = 'article'
    AND is_searchable = 1 AND CHAR_LENGTH(identifier) > 1
    AND CHAR_LENGTH(TRIM(REPLACE(REPLACE(REPLACE(COALESCE(source, ''), CHAR(9), ' '), CHAR(10), ' '), CHAR(13), ' '))) > 0`, [id]);
  if (pages[0]?.title == null) return;
  const title = " " + words(pages[0].title) + " ";
  const [groups] = await pageQuery(db, "SELECT id, terms FROM disambiguations ORDER BY name, id", []);
  for (const group of groups) {
    const terms = parsed(group.terms) as string[];
    if (terms.some(term => title.includes(" " + words(term) + " "))) {
      await pageQuery(db, "INSERT INTO disambiguation_pages (disambiguation_id, page_id) VALUES (?, ?)", [group.id, id]);
    }
  }
}

async function saveTemplates(db: Connection, id: Id, before: ReturnType<typeof normalizeTemplates>,
  after: ReturnType<typeof normalizeTemplates>) {
  for (const item of before) {
    if (!after.some(candidate => candidate.template === item.template)) {
      await pageQuery(db, "DELETE FROM page_templates WHERE page_id = ? AND template = ?", [id, item.template]);
    }
  }
  for (const item of after) {
    const previous = before.find(candidate => candidate.template === item.template);
    const json = JSON.stringify(item.meta);
    if (previous && JSON.stringify(previous.meta) === json) continue;
    await pageQuery(db, `INSERT INTO page_templates (page_id, template, meta) VALUES (?, ?, ?)
      ON DUPLICATE KEY UPDATE meta = ?`, [id, item.template, json, json]);
  }
}

export async function writePage(db: Connection, slug: string, input: Body, user: User, config: Config,
  mode: "save" | "restore" | "rebuild" = "save", staleBefore?: string, ownsTransaction = true, storedTemplates = false) {
  const rebuild = mode === "rebuild";
  const restore = mode === "restore";
  requireEditor(user, rebuild);
  let revisionId: string | null = null;
  if (restore) {
    const revision = typeof input.revision === "number" && Number.isSafeInteger(input.revision)
      ? String(input.revision) : typeof input.revision === "string" ? phpTrim(input.revision) : "";
    if (!/^\+?[1-9][0-9]{0,18}$/.test(revision) || BigInt(revision) > 9223372036854775807n) {
      throw new AccountError(422, "invalid_pagination", "Paginação inválida.");
    }
    revisionId = BigInt(revision).toString();
  }
  let body = rebuild ? {} : input;
  const author = Number(user.ID);
  if (ownsTransaction) await db.beginTransaction();
  try {
    const creating = !rebuild && !restore && body.base_version === "";
    let page = await existingPage(db, slug, !creating);
    if (!page && !creating) throw new AccountError(404, "not_found", "Página não encontrada.");
    if (staleBefore !== undefined && page && (!page.is_searchable || (page.rebuilt_at && page.rebuilt_at >= staleBefore))) {
      if (ownsTransaction) await db.commit();
      return { slug: page.slug, revision: 0, base_version: "" };
    }
    const current = page ? await pageState(db, page) : null;
    if (!rebuild && (typeof body.base_version !== "string" || !equal(current?.base_version ?? "", body.base_version))) {
      throw new AccountError(409, "edit_conflict", "Outra edição foi salva. Recarregue a página antes de salvar.");
    }
    if (restore) {
      const [revisions] = await pageQuery(db, `SELECT title, COALESCE(source, '') AS source, category_ids, templates,
        redirect_target_id FROM page_revisions WHERE page_id = ? AND revision_number = CAST(? AS UNSIGNED)
        AND COALESCE(access_level_id, 1) <= ? AND COALESCE(is_expired, 0) = 0`,
        [page.id, revisionId, Number(user.NIVEL)]);
      if (!revisions[0]) throw new AccountError(404, "not_found", "Revisão não encontrada.");
      body = revisions[0];
    } else if (!rebuild) assertFormat(body);

    let title = rebuild ? page.title as string : phpTrim(typeof body.title === "string" ? body.title : "");
    if (!title || [...title].length > 250 || /[\uD800-\uDFFF]/u.test(title)) {
      throw new AccountError(422, "invalid_page", "Título inválido.");
    }
    let source = sourceText(rebuild ? page.source ?? "" : body.source);
    const now = localTime(new Date());
    const isNew = !page;
    let renamed = false;
    if (!page || (!rebuild && title !== page.title)) {
      const address = pageAddress(title);
      if (!address.identifier) throw new AccountError(422, "invalid_page", "Título inválido.");
      const destination = newAddress(address.slug);
      if (destination.identifier !== (page?.identifier ?? newAddress(slug).identifier)) {
        if (!page) throw new AccountError(422, "page_title_mismatch", "O título informado corresponde a outro endereço.",
          { slug: destination.slug });
        if (restore) title = page.title;
        else {
          const collision = new AccountError(409, "page_name_taken", "Já existe uma página com esse nome.");
          const [rows] = await pageQuery(db, "SELECT id FROM pages WHERE identifier = ?", [destination.identifier]);
          if (rows.length) throw collision;
          try {
            await pageQuery(db, "UPDATE pages SET identifier = ?, slug = ? WHERE id = ?", [destination.identifier, destination.slug, page.id]);
          } catch (failure) {
            if (duplicate(failure)) throw collision;
            throw failure;
          }
          page = { ...page, slug: destination.slug, identifier: destination.identifier } as RowDataPacket;
          renamed = true;
        }
      }
    }
    if (!page) {
      const address = newAddress(slug);
      try {
        await pageQuery(db, `INSERT INTO pages (identifier, slug, kind, is_searchable, view_count, created_by, created_at)
          VALUES (?, ?, 'article', 1, 0, ?, ?)`, [address.identifier, address.slug, author, now]);
      } catch (failure) {
        if (duplicate(failure)) throw new AccountError(409, "edit_conflict",
          "Este endereço já foi criado. Recarregue a página antes de salvar.");
        throw failure;
      }
      page = await existingPage(db, address.slug, true);
      if (!page) throw new Error("Inserted page is unavailable");
    }

    const [last] = await pageQuery(db, "SELECT MAX(revision_number) AS revision FROM page_revisions WHERE page_id = ?", [page.id]);
    let revision = Number(last[0]?.revision ?? 0);
    await pageQuery(db, "DELETE FROM page_rebuild_queue WHERE page_id = ?", [page.id]);
    const lookup = markdownLookup(db);
    if (!rebuild) source = await normalizeWikiLinks(source, lookup);
    const currentIds = current?.categories.map(category => String(category.id)) ?? [];
    let categoryIds = currentIds;
    if (restore) {
      categoryIds = [];
      for (const id of (parsed(body.category_ids) ?? []) as Id[]) {
        const [rows] = await pageQuery(db, "SELECT id FROM pages WHERE id = ?", [id]);
        if (rows.length) categoryIds.push(String(id));
      }
    } else if (Object.hasOwn(body, "categories")) categoryIds = await editedCategories(db, body.categories, now);

    const before = current?.templates ?? [];
    const templates = restore ? normalizeTemplates(parsed(body.templates) ?? [], true)
      : Object.hasOwn(body, "templates") ? normalizeTemplates(body.templates, storedTemplates) : before;
    const currentRedirect = (await redirectDestination(db, page.id))?.id ?? null;
    let redirectId = currentRedirect;
    if (restore) {
      redirectId = null;
      if (body.redirect_target_id !== null) {
        const [stored] = await pageQuery(db, "SELECT slug FROM pages WHERE id = ?", [body.redirect_target_id as Id]);
        if (!stored[0]) throw new AccountError(422, "invalid_redirect", "O destino desta revisão foi excluído.");
        redirectId = await validateRedirect(db, stored[0].slug, page.id);
      }
    } else if (Object.hasOwn(body, "redirect_slug")) redirectId = await validateRedirect(db, body.redirect_slug, page.id);

    const rendered = await renderMarkdown(db, source, page.slug, config, [], lookup, templates);
    const edited = !rebuild && (isNew || title !== page.title || source !== (page.source ?? "") ||
      JSON.stringify(categoryIds) !== JSON.stringify(currentIds) || JSON.stringify(templates) !== JSON.stringify(before) ||
      String(redirectId) !== String(currentRedirect));
    let versionPage = page;
    if (edited) {
      await saveTemplates(db, page.id, before, templates);
      revision++;
      await pageQuery(db, `INSERT INTO page_revisions
        (page_id, revision_number, slug, title, source, rendered_html, category_ids, templates, redirect_target_id,
          is_searchable, access_level_id, created_by, is_expired, created_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,0,?)`,
      [page.id, revision, page.slug, title, source, rendered.html, JSON.stringify(categoryIds), JSON.stringify(templates),
        redirectId, page.is_searchable, 1, author, now]);
      await pageQuery(db, "UPDATE pages SET title = ?, source = ?, updated_at = ?, updated_by = ? WHERE id = ?",
        [title, source, now, author, page.id]);
      await syncDisambiguations(db, page.id);
      versionPage = { ...page, title, source, updated_at: now, updated_by: author } as RowDataPacket;
    }
    await pageQuery(db, "UPDATE pages SET rendered_html = ?, plain_text = ?, rebuilt_at = ? WHERE id = ?",
      [rendered.html, rendered.text, now, page.id]);
    if (isNew || renamed) await resolveMissing(db, page.id, page.identifier);
    await replaceRelations(db, page.id, rendered, categoryIds, redirectId);
    if (renamed || page.rendered_html !== rendered.html) {
      await pageQuery(db, `INSERT INTO page_rebuild_queue (page_id) SELECT DISTINCT page_id FROM page_includes
        WHERE target_page_id = ? AND page_id <> ? ON DUPLICATE KEY UPDATE queued_at = CURRENT_TIMESTAMP`, [page.id, page.id]);
    }
    const baseVersion = pageVersion(versionPage, categoryIds, templates, redirectId);
    if (ownsTransaction) await db.commit();
    if (ownsTransaction && edited && config.notify) {
      try {
        await config.notify(isNew ? "new" : "update", { title, source, slug: page.slug }, user);
      } catch {
        console.error("MDAWiki: falha ao emitir notificação de artigo.");
      }
    }
    return { slug: page.slug, revision, base_version: baseVersion };
  } catch (failure) {
    if (ownsTransaction) await db.rollback();
    throw failure;
  }
}

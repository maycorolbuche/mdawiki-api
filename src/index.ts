import { mysqlSearch, type SearchBackend } from "./search";
import { DatabaseContractError, withDatabase } from "./database";
import { catalog, home, isCatalogType } from "./public-catalog";
import { articleMediaIsPublic, serveMedia } from "./media";
import { AccountError, openSession } from "./account-session";
import type { AuthState } from "./auth-state";
import { decodePageSlug, editor, history, historyRevision, validatePageSlug } from "./page-editor";
import { previewPage, writePage } from "./page-write";
import { missingPage, publicPageBySlug, publicPages } from "./public-pages";
import { adminComments, listComments, writeComment } from "./page-comments";
import { wikiMail, type MailEnv } from "./wiki-mail";
import { encodePathSegment } from "./article-html";
import { activateAccount, forgotPassword, registerAccount, resendActivation, resetPassword } from "./account-recovery";
import { changeEmail, changePassword, updateProfile } from "./account-profile-write";
import { plusCheckout, type CheckoutEnv } from "./plus-checkout";
import { editImage, showImage, updateAvatar } from "./image-service";
import { adminGuard, adminImages, adminPages, adminSubscribers, adminUsers, changeUser, removePage, updateSubscriber } from "./admin-directory";
import { auditFiles, missingImages, originalImage, previewFile, removeFile, removeMissingImage } from "./admin-files";
import { developerExport, disambiguations, imageSuggestions, publicProfile, rebuildCatalog, removeDisambiguation, saveDisambiguation, statistics } from "./wiki-read";
import { recordVisit } from "./visits";
import { missingLinksAdmin, unlinkMissing } from "./missing-links";
import { aiAllowed, aiAvailable, aiConfigured, suggestPage, type AiEnv } from "./page-ai";
import { isIP } from "node:net";
import { phpTrim } from "./page-templates";
import { withMediaWriteLock } from "./media-lock";

export interface Env extends MailEnv, CheckoutEnv, AiEnv {
  AUTH_STATE?: DurableObjectNamespace<AuthState>;
  APP_KEY?: string;
  HYPERDRIVE?: Hyperdrive;
  MEDIA?: R2Bucket;
  ALLOWED_ORIGINS?: string;
  MEDIA_PUBLIC_URL?: string;
  PUBLIC_MAX_LEVEL?: string;
  SESSION_SECURE?: string;
}

const publicRoutes = ["GET /health", "GET /v1/catalog", "GET /v1/pages", "GET /v1/pages/{slug}"];
const adminPaths = new Set([
  "/v1/admin/pages", "/v1/admin/subscribers", "/v1/admin/users", "/v1/admin/images", "/v1/admin/statistics",
  "/v1/admin/disambiguations", "/v1/admin/comments", "/v1/admin/files", "/v1/admin/non-existent-images",
  "/v1/admin/non-existent-pages",
]);

const jsonHeaders = {
  "Content-Type": "application/json; charset=utf-8",
  "Cache-Control": "no-store",
  "X-Content-Type-Options": "nosniff",
};

function json(data: unknown, status = 200, headers?: HeadersInit) {
  const result = new Headers(jsonHeaders);
  new Headers(headers).forEach((value, name) => result.set(name, value));
  return Response.json(data, { status, headers: result });
}

function error(status: number, code: string, message: string, headers?: HeadersInit) {
  return json({ error: { code, message } }, status, headers);
}

function allowsOrigin(env: Env, origin: string) {
  if (env.ALLOWED_ORIGINS?.split(",").map(value => value.trim()).includes(origin)) return true;
  if (env.APP_ENV !== "local") return false;
  const local = /^https?:\/\/(localhost|\[::1\]|[0-9.]+)(?::[0-9]{1,5})?$/i.exec(origin);
  if (!local) return false;
  const host = local[1].toLowerCase();
  return host === "localhost" || host === "[::1]" || (isIP(host) === 4 &&
    /^(?:127\.|10\.|192\.168\.|172\.(?:1[6-9]|2[0-9]|3[01])\.)/.test(host));
}

function unavailable(headers?: HeadersInit) {
  return error(503, "service_unavailable", "Falha ao processar a solicitação.", headers);
}

function databaseFailure(failure: unknown, stage: string, headers: HeadersInit) {
  const requestId = crypto.randomUUID().replaceAll("-", "").slice(0, 16);
  const driver = (failure && typeof failure === "object" ? failure : {}) as { code?: string; errno?: number; sqlState?: string };
  const state = driver.sqlState;
  const reason = driver.errno === 1049 ? "database_not_found"
    : driver.errno === 1045 || state === "28000" ? "database_access_denied"
    : state === "42S02" ? "database_table_not_found"
    : state === "42S22" ? "database_column_not_found"
    : state?.startsWith("08") || ["ECONNRESET", "ECONNREFUSED", "ETIMEDOUT", "PROTOCOL_CONNECTION_LOST"].includes(driver.code ?? "")
      ? "database_connection_failed" : state ? "database_query_failed" : "unexpected_error";
  const layer = reason === "unexpected_error" ? "application" : "database";
  console.error("MDAWiki: falha na API", { requestId, stage, layer, reason });
  return json({ error: { code: "service_unavailable",
    message: stage === "feature_request" ? "Falha ao processar a solicitação."
      : layer === "database" ? "Falha no acesso ao banco de dados." : "Falha ao processar a consulta.",
    request_id: requestId, details: { stage, layer, reason,
      ...(state ? { sqlstate: state, driver_code: driver.errno ?? 0 } : {}) } } }, 503, headers);
}

function integer(value: string | null, fallback: number, min: number, max: number) {
  if (value === null) return fallback;
  const trimmed = phpTrim(value);
  if (!/^[+-]?(?:0|[1-9][0-9]*)$/.test(trimmed)) return NaN;
  const number = Number(trimmed);
  return number >= min && number <= max ? number : NaN;
}

async function requestJson(request: Request): Promise<Record<string, unknown>> {
  const stream = request.body?.getReader();
  const decoder = new TextDecoder("utf-8", { fatal: true });
  let jsonBody = "";
  let bytes = 0;
  try {
    while (stream) {
      const chunk = await stream.read();
      if (chunk.done) break;
      bytes += chunk.value.byteLength;
      if (bytes > 7_000_000) {
        await stream.cancel();
        throw new AccountError(413, "payload_too_large", "Arquivo muito grande.");
      }
      jsonBody += decoder.decode(chunk.value, { stream: true });
    }
    const parsed = JSON.parse(jsonBody + decoder.decode());
    if (parsed === null || typeof parsed !== "object") throw new Error();
    const stack: [unknown, number][] = [[parsed, 1]];
    while (stack.length) {
      const [value, depth] = stack.pop()!;
      if (value && typeof value === "object") {
        if (depth >= 32) throw new Error();
        for (const child of Object.values(value)) stack.push([child, depth + 1]);
      }
    }
    return parsed as Record<string, unknown>;
  } catch (failure) {
    if (failure instanceof AccountError) throw failure;
    throw new AccountError(400, "invalid_json", "JSON inválido.");
  } finally {
    stream?.releaseLock();
  }
}

export async function handle(request: Request, env: Env, backend?: SearchBackend) {
  const url = new URL(request.url);
  const bucket = env.MEDIA;
  const database = env.HYPERDRIVE;
  if (url.pathname.startsWith("/media/")) {
    if (!bucket) return new Response(null, { status: 503 });
    return serveMedia(url.pathname, bucket, key => {
      if (!database) throw new Error("Missing MySQL binding");
      return articleMediaIsPublic(database, key, Number(env.PUBLIC_MAX_LEVEL || 1));
    }, request.method === "HEAD");
  }
  const path = url.pathname.replace(/\/+$/, "") || "/";
  const method = request.method;
  let body: Record<string, unknown> = {};
  if (method === "POST" || method === "PUT") {
    try { body = await requestJson(request); } catch (failure) {
      if (failure instanceof AccountError) return error(failure.status, failure.code, failure.message);
      throw failure;
    }
  }

  if (path === "/v1/webhooks/mercado-pago") {
    if (method !== "POST") return error(405, "method_not_allowed", "Método não permitido.");
    try {
      if (body.type === "order") {
        const data = body.data;
        const id = url.searchParams.get("data_id");
        if (!id || !data || typeof data !== "object" || !("id" in data) || String(data.id ?? "") !== id) {
          return error(401, "invalid_signature", "Notificação inválida.");
        }
        if (!database) return error(503, "checkout_unavailable", "Falha temporária.");
        await withDatabase(database, connection => plusCheckout(connection, env).webhook(id,
          request.headers.get("X-Request-Id") || "", request.headers.get("X-Signature") || ""));
      }
      return json({ received: true });
    } catch (failure) {
      if (failure instanceof AccountError) return error(failure.status, failure.code, failure.message);
      return error(503, "checkout_unavailable", "Falha temporária.");
    }
  }

  const headers = new Headers();
  const origin = request.headers.get("Origin");
  if (origin) {
    headers.set("Vary", "Origin");
    if (!allowsOrigin(env, origin)) return error(403, "origin_not_allowed", "Origem não autorizada.", headers);
    headers.set("Access-Control-Allow-Origin", origin);
    headers.set("Access-Control-Allow-Credentials", "true");
  }
  if (method === "OPTIONS") {
    headers.set("Access-Control-Allow-Methods", "GET, POST, PUT, OPTIONS");
    headers.set("Access-Control-Allow-Headers", "Accept, Content-Type, X-CSRF-Token");
    return new Response(null, { status: 204, headers: { ...jsonHeaders, ...Object.fromEntries(headers) } });
  }
  if (path === "/v1/statistics") return error(404, "route_not_found", "Rota não encontrada.", headers);
  if (method === "GET" && (path === "/health" || path === "/")) {
    const base = { service: "mdawiki-api", version: "1", database: "not_checked" };
    return json(path === "/health" ? { status: "ok", ...base } : { ...base, routes: publicRoutes }, 200, headers);
  }

  const listing = method === "GET" &&
    (path === "/v1/home" || (path === "/v1/catalog" && url.searchParams.get("type") !== "atualizar"));
  const search = method === "GET" && path === "/v1/search";
  const pageAction = method === "GET" ? /^\/v1\/pages\/([^/]+)\/(editor|history)$/.exec(path) : null;
  const pageWrite = method === "PUT" ? /^\/v1\/pages\/([^/]+)$/.exec(path)
    : method === "POST" ? /^\/v1\/pages\/([^/]+)\/(preview|restore|rebuild)$/.exec(path) : null;
  const publicSlug = method === "GET" ? /^\/v1\/pages\/([^/]+)$/.exec(path) : null;
  const nativePublic = method === "GET" && (path === "/v1/pages" || publicSlug !== null);
  const view = method === "GET" ? /^\/v1\/view\/([^/]+)$/.exec(path) : null;
  const comments = /^\/v1\/pages\/([^/]+)\/comments$/.exec(path);
  const adminDirectory = adminPaths.has(path);
  const recovery = method === "POST" && ["/v1/auth/activate", "/v1/auth/resend", "/v1/auth/forgot", "/v1/auth/reset"].includes(path);
  const accountWrite = (method === "PUT" && path === "/v1/profile") ||
    (method === "POST" && ["/v1/profile/password", "/v1/profile/email", "/v1/auth/register"].includes(path));
  const auth = (method === "GET" && ["/v1/auth/session", "/v1/profile"].includes(path)) ||
    (method === "POST" && ["/v1/auth/login", "/v1/auth/logout"].includes(path));
  const checkout = path === "/v1/plus" && (method === "GET" || method === "POST");
  const imageRoute = method === "GET" || method === "PUT" ? /^\/v1\/images\/([^/]+)$/.exec(path) : null;
  const avatar = method === "POST" && path === "/v1/profile/photo";
  const disambiguation = method === "GET" ? /^\/v1\/disambiguations\/([^/]+)$/.exec(path) : null;
  const publicUser = method === "GET" ? /^\/v1\/public-users\/([a-f0-9]{32})$/.exec(path) : null;
  const suggestions = method === "GET" && path === "/v1/image-suggestions";
  const updateCatalog = method === "GET" && path === "/v1/catalog" && url.searchParams.get("type") === "atualizar";
  const exportRoute = method === "GET" ? /^\/v1\/developer-materials\/(especialidades(?:-aventureiros)?)$/.exec(path) : null;
  const visit = method === "POST" && path === "/v1/visits";
  const ai = method === "POST" && path === "/v1/ai/page-suggestion";
  const feature = pageAction || pageWrite || view || comments || recovery || accountWrite || checkout || imageRoute ||
    avatar || adminDirectory || disambiguation || publicUser || suggestions || updateCatalog || exportRoute || visit || auth || ai;
  if (!feature && !nativePublic && !listing && !search) {
    return error(501, "read_only_preview", "A base migrada está em prévia de leitura pública.", headers);
  }
  if (feature && method !== "GET" && !origin) {
    return error(403, "origin_required", "Origem da solicitação ausente.", headers);
  }
  if (feature && (!env.AUTH_STATE || !database)) return unavailable(headers);
  if (!database) return unavailable(headers);

  const articleConfig = { frontend: env.FRONTEND_URL || "https://mda.wiki.br",
    media: env.MEDIA_PUBLIC_URL || "https://api.mda.wiki.br/media", level: Number(env.PUBLIC_MAX_LEVEL || 1) };
  const mediaWrites = env.AUTH_STATE;
  const serializeRebuild = mediaWrites
    ? (write: () => Promise<unknown>) => withMediaWriteLock(mediaWrites, write)
    : undefined;
  if (nativePublic) {
    try {
      if (publicSlug) {
        let slug: string;
        try {
          slug = decodeURIComponent(publicSlug[1]);
        } catch {
          return error(400, "invalid_slug", "Endereço inválido.", headers);
        }
        if (!slug || [...slug].length > 250 || /[\/\\\x00-\x1f\x7f]/.test(slug)) {
          return error(400, "invalid_slug", "Endereço inválido.", headers);
        }
        const result = await withDatabase(database, async connection => {
          const data = await publicPageBySlug(connection, slug, articleConfig, true, serializeRebuild);
          if (data) return { data };
          return { error: { code: "not_found", message: "Artigo não encontrado ou não disponível para consulta pública.",
            details: { layer: "article", stage: "page_lookup_query", database: "query_succeeded",
              lookup_field: "identifier", reason: "not_found_or_not_public" },
            page: await missingPage(connection, slug) } };
        });
        return json(result, "error" in result ? 404 : 200, headers);
      }
      const limit = integer(url.searchParams.get("limit"), 100, 1, 500);
      const after = url.searchParams.get("after") ?? "";
      if (Number.isNaN(limit)) return error(400, "invalid_pagination", "Paginação inválida.", headers);
      if ([...after].length > 250) return error(400, "invalid_pagination", "Cursor inválido.", headers);
      if (after && !/^[1-9][0-9]{0,19}$/.test(after)) {
        return json({ error: { code: "service_unavailable", message: "Falha ao processar a consulta.",
          request_id: crypto.randomUUID().replaceAll("-", "").slice(0, 16),
          details: { stage: "page_export_query", layer: "application", reason: "unexpected_error" } } }, 503, headers);
      }
      return json(await withDatabase(database, connection => publicPages(connection, limit, after, articleConfig)), 200, headers);
    } catch (failure) {
      if (failure instanceof DatabaseContractError) {
        return error(503, "database_schema_mismatch", "Configure a API para usar o banco de dados normalizado.", headers);
      }
      return error(503, "service_unavailable", "Falha ao processar a consulta.", headers);
    }
  }
  if (feature && env.AUTH_STATE) {
    const config = { ...env, AUTH_STATE: env.AUTH_STATE };
    if (path.startsWith("/v1/auth/") || comments || checkout || adminDirectory || path === "/v1/profile/email") headers.set("Cache-Control", "private, no-store");
    const protectedWrite = method !== "GET" && (pageWrite || avatar || imageRoute ||
      ["/v1/admin/files", "/v1/admin/users", "/v1/admin/pages", "/v1/admin/non-existent-images",
        "/v1/admin/non-existent-pages", "/v1/admin/disambiguations"].includes(path));
    try {
      const dispatch = () => withDatabase(database, async connection => {
        const session = await openSession(connection, config, request);
        if (!["GET", "POST", "PUT"].includes(method)) throw new AccountError(405, "method_not_allowed", "Método não permitido.");
        if (adminDirectory && method === "PUT") throw new AccountError(405, "method_not_allowed", "Método não permitido.");
        if (comments && method === "PUT") throw new AccountError(405, "method_not_allowed", "Método não permitido.");
        if (ai) {
          await session.enforceWrite(body, false);
          const user = await session.profile();
          if (!aiAllowed(env, user)) throw new AccountError(403, "permission_denied", "Acesso à IA restrito à conta autorizada.");
          if (!aiConfigured(env)) throw new AccountError(503, "ai_unavailable", "As sugestões de IA estão desativadas ou indisponíveis.");
          const slug = validatePageSlug(typeof body.slug === "string" ? body.slug : "");
          const page = await editor(connection, user, slug);
          if (!aiAvailable(env, page, user)) throw new AccountError(422, "ai_page_unsupported", "As sugestões estão disponíveis para artigos em Markdown.");
          await session.enforceAi(Number(user.ID));
          return suggestPage(env, page, body);
        }
        if (visit) {
          await session.enforceWrite(body, false);
          return recordVisit(connection, validatePageSlug(typeof body.slug === "string" ? body.slug : ""), session);
        }
        if (adminDirectory) {
          if (request.method === "POST") await session.enforceWrite(body, false);
          const actor = await session.profile();
          adminGuard(actor);
          const write = request.method === "POST";
          const query = url.searchParams;
          if (path === "/v1/admin/pages") return write ? removePage(connection, body) : adminPages(connection, query);
          if (path === "/v1/admin/subscribers") return write ? updateSubscriber(connection, body) : adminSubscribers(connection, query);
          if (path === "/v1/admin/users") return write
            ? changeUser(connection, actor, body, bucket) : adminUsers(connection, query, articleConfig.media);
          if (path === "/v1/admin/disambiguations") {
            if (!write) return disambiguations(connection);
            return body.action === "delete" ? removeDisambiguation(connection, body) : saveDisambiguation(connection, body);
          }
          if (path === "/v1/admin/comments") {
            if (write) throw new AccountError(405, "method_not_allowed", "Método não permitido.");
            return adminComments(connection, query, actor);
          }
          if (path === "/v1/admin/non-existent-pages") {
            return write ? unlinkMissing(connection, body.href, actor, articleConfig) : missingLinksAdmin(connection, query);
          }
          if (path === "/v1/admin/files") {
            if (!bucket) throw new AccountError(503, "service_unavailable", "Falha ao processar a solicitação.");
            if (write) return removeFile(connection, bucket, body, articleConfig);
            const key = query.get("media_key");
            return key === null ? auditFiles(connection, bucket, articleConfig.level) : previewFile(bucket, key, query.get("location"));
          }
          if (path === "/v1/admin/non-existent-images") {
            return write ? removeMissingImage(connection, body) : missingImages(connection, query);
          }
          if (write) throw new AccountError(405, "method_not_allowed", "Método não permitido.");
          if (path === "/v1/admin/statistics") return statistics(connection, articleConfig.level);
          const original = query.get("original");
          if (original !== null) {
            if (!bucket) throw new AccountError(503, "service_unavailable", "Falha ao processar a solicitação.");
            const image = await originalImage(connection, bucket, original);
            const responseHeaders = new Headers(headers);
            responseHeaders.set("Content-Type", image.type);
            responseHeaders.set("X-Content-Type-Options", "nosniff");
            responseHeaders.set("Content-Security-Policy", "sandbox; default-src 'none'; style-src 'unsafe-inline'");
            return new Response(image.body, { headers: responseHeaders });
          }
          return adminImages(connection, query, articleConfig.level);
        }
        if (disambiguation) return disambiguations(connection, decodeURIComponent(disambiguation[1]));
        if (publicUser) {
          const offset = integer(url.searchParams.get("edits_offset"), 0, 0, Number.MAX_SAFE_INTEGER);
          return publicProfile(connection, publicUser[1], Number.isNaN(offset) ? 0 : offset, articleConfig.level, articleConfig.media);
        }
        if (suggestions) {
          await session.profile();
          return imageSuggestions(connection, url.searchParams.get("q") ?? "", articleConfig.level);
        }
        if (updateCatalog) {
          const limit = integer(url.searchParams.get("limit"), 50, 1, 100);
          const offset = integer(url.searchParams.get("offset"), 0, 0, 1_000_000);
          if (Number.isNaN(limit) || Number.isNaN(offset)) throw new AccountError(422, "invalid_pagination", "Paginação inválida.");
          adminGuard(await session.profile());
          return rebuildCatalog(connection, limit, offset);
        }
        if (exportRoute) {
          const artifact = await developerExport(connection, exportRoute[1].endsWith("-aventureiros"),
            await session.viewer(), url.searchParams.get("format"), articleConfig.frontend);
          const responseHeaders = new Headers(headers);
          responseHeaders.set("Content-Type", artifact.type + "; charset=utf-8");
          responseHeaders.set("Content-Disposition", 'attachment; filename="' + artifact.filename + '"');
          responseHeaders.set("Cache-Control", "private, no-store");
          responseHeaders.set("X-Content-Type-Options", "nosniff");
          return new Response(artifact.body, { headers: responseHeaders });
        }
        if (imageRoute) {
          const name = decodePageSlug(imageRoute[1]);
          if (request.method === "GET") return showImage(connection, name, articleConfig);
          if (!bucket) throw new AccountError(503, "service_unavailable", "Falha ao processar a solicitação.");
          await session.enforceWrite(body, false);
          const user = await session.profile();
          if (Number(user.NIVEL) < 1) throw new AccountError(403, "permission_denied", "Você não pode enviar imagens.");
          await session.enforceMedia(Number(user.ID));
          return editImage(connection, bucket, name, body, user, articleConfig, wikiMail(env, articleConfig.frontend));
        }
        if (avatar) {
          if (!bucket) throw new AccountError(503, "service_unavailable", "Falha ao processar a solicitação.");
          await session.enforceWrite(body, false);
          return updateAvatar(connection, bucket, body, await session.requireUser(), articleConfig,
            wikiMail(env, articleConfig.frontend));
        }
        if (checkout) {
          const plus = plusCheckout(connection, env);
          if (request.method === "POST") {
            await session.enforceWrite(body, false);
            const user = await session.profile();
            return plus.start(Number(user.ID), String(user.EMAIL), body.plan);
          }
          return plus.dashboard(Number((await session.profile()).ID));
        }
        if (accountWrite) {
          await session.enforceWrite(body, path.startsWith("/v1/auth/"));
          const mail = wikiMail(env, articleConfig.frontend);
          if (path === "/v1/auth/register") return registerAccount(connection, body, {
            frontend: articleConfig.frontend, key: env.APP_KEY || "", mail,
          });
          if (path === "/v1/profile") return updateProfile(connection, session, body, mail);
          if (path === "/v1/profile/email") return changeEmail(connection, session, body, mail);
          const result = await changePassword(connection, session, body, env.APP_KEY || "");
          if (session.cookie) headers.append("Set-Cookie", session.cookie);
          return result;
        }
        if (recovery) {
          await session.enforceWrite(body);
          const config = { frontend: articleConfig.frontend, key: env.APP_KEY || "", mail: wikiMail(env, articleConfig.frontend) };
          if (path === "/v1/auth/activate") return activateAccount(connection, body, config);
          if (path === "/v1/auth/resend") return resendActivation(connection, body, config);
          if (path === "/v1/auth/forgot") return forgotPassword(connection, body, config);
          return resetPassword(connection, body, config);
        }
        if (comments && request.method === "POST") {
          await session.enforceWrite(body, false);
          const actor = await session.profile();
          const { id, event } = await writeComment(connection, decodePageSlug(comments[1]), body, actor);
          if (event) {
            const mail = wikiMail(env, articleConfig.frontend);
            const path = "/" + encodePathSegment(event.page.slug) + "/?comment=" + id + "#comentario-" + id;
            await mail.event("comment", event.action, event.page.title, actor, {
              Comentário: event.body, ...(event.action === "update" ? { "Texto anterior": event.previous } : {}),
            }, event.action === "delete" ? "/a/comments" : path);
            if (event.replyRecipient) {
              await mail.commentReply(event.replyRecipient, event.page.title, String(actor.APELIDO || actor.NOME), event.body, path);
            }
          }
          return { id };
        }
        if (comments) {
          await session.snapshot(null);
          if (session.cookie) headers.append("Set-Cookie", session.cookie);
          return listComments(connection, decodePageSlug(comments[1]), url.searchParams,
            await session.viewer(), articleConfig.media);
        }
        if (pageWrite) {
          await session.enforceWrite(body, false);
          const user = await session.profile();
          const slug = decodePageSlug(pageWrite[1]);
          const action = pageWrite[2];
          if (action === "preview") return previewPage(connection, slug, body, user, articleConfig);
          const mail = wikiMail(env, articleConfig.frontend);
          return writePage(connection, slug, body, user, {
            ...articleConfig,
            notify: (kind, article, actor) => mail.event("page", kind, article.title, actor, {
              Endereço: article.slug, Conteúdo: article.source,
            }, "/" + encodePathSegment(article.slug)),
          }, action === "restore" || action === "rebuild" ? action : "save");
        }
        if (view) {
          const slug = decodePageSlug(view[1]);
          await session.profile();
          const article = await publicPageBySlug(connection, slug, articleConfig, true, serializeRebuild);
          if (!article) throw new AccountError(404, "not_found", "Página não encontrada.",
            { page: await missingPage(connection, slug) });
          return { ...article, is_public: true };
        }
        if (pageAction) {
          const slug = decodePageSlug(pageAction[1]);
          const user = await session.profile();
          if (pageAction[2] === "editor") {
            const title = url.searchParams.get("title") ?? undefined;
            const data = await editor(connection, user, slug, title);
            return title === undefined ? { ...data, ai_available: aiAvailable(env, data, user) } : data;
          }
          const value = phpTrim(url.searchParams.get("before") ?? "9223372036854775807");
          if (!/^\+?[1-9][0-9]{0,18}$/.test(value) || BigInt(value) > 9223372036854775807n) {
            throw new AccountError(422, "invalid_pagination", "Paginação inválida.");
          }
          const revision = url.searchParams.get("revision");
          if (revision !== null) {
            const id = phpTrim(revision);
            if (!/^\+?[1-9][0-9]{0,18}$/.test(id) || BigInt(id) > 9223372036854775807n) {
              throw new AccountError(422, "invalid_pagination", "Paginação inválida.");
            }
            return historyRevision(connection, user, slug, BigInt(id), env.FRONTEND_URL || "https://mda.wiki.br",
              Number(env.PUBLIC_MAX_LEVEL || 1));
          }
          return history(connection, user, slug, BigInt(value), file => {
            const filename = file?.split("/").at(-1);
            return filename && env.MEDIA_PUBLIC_URL
              ? env.MEDIA_PUBLIC_URL.replace(/\/+$/, "") + "/users/" + encodeURIComponent(filename)
              : null;
          });
        }
        const result = path === "/v1/auth/login" ? await session.login(body)
          : path === "/v1/auth/logout" ? await session.logout(body)
          : path === "/v1/profile" ? await session.profile()
          : await session.snapshot();
        if (session.cookie) headers.append("Set-Cookie", session.cookie);
        return result;
      });
      const data = protectedWrite ? await withMediaWriteLock(env.AUTH_STATE, dispatch) : await dispatch();
      return data instanceof Response ? data : json({ data }, 200, headers);
    } catch (failure) {
      if (failure instanceof AccountError) return json({
        error: { ...failure.context, code: failure.code, message: failure.message },
      }, failure.status, headers);
      if (failure instanceof DatabaseContractError) {
        return error(503, "database_schema_mismatch", "Configure a API para usar o banco de dados normalizado.", headers);
      }
      return databaseFailure(failure, "feature_request", headers);
    }
  }

  const mediaBase = articleConfig.media;

  if (listing) {
    const media = mediaBase;
    const level = Number(env.PUBLIC_MAX_LEVEL || 1);
    try {
      const data = await withDatabase(database, async connection => {
        if (path === "/v1/home") return home(connection, level, media);
        const limit = integer(url.searchParams.get("limit"), 50, 1, 100);
        const offset = integer(url.searchParams.get("offset"), 0, 0, 1_000_000);
        const type = url.searchParams.get("type") ?? "paginas";
        if (Number.isNaN(limit) || Number.isNaN(offset)) return error(422, "invalid_pagination", "Paginação inválida.", headers);
        if (!isCatalogType(type)) return error(404, "catalog_not_found", "Lista não encontrada.", headers);
        return catalog(connection, type, limit, offset, level, media);
      });
      return data instanceof Response ? data : json({ data }, 200, headers);
    } catch (failure) {
      if (failure instanceof DatabaseContractError) {
        return error(503, "database_schema_mismatch", "Configure a API para usar o banco de dados normalizado.", headers);
      }
      return databaseFailure(failure, "routing", headers);
    }
  }

  const term = url.searchParams.get("q") ?? "";
  const limit = integer(url.searchParams.get("limit"), 50, 1, 100);
  const offset = integer(url.searchParams.get("offset"), 0, 0, 1_000_000);
  if ([...term].length > 100 || Number.isNaN(limit) || Number.isNaN(offset)) {
    return error(422, "invalid_search", "Busca ou paginação inválida.", headers);
  }

  try {
    // PHP checks the normalized schema before returning an empty search.
    const needle = phpTrim(term);
    const like = "%" + needle.replace(/[!%_]/g, character => "!" + character) + "%";
    const rows = await (backend ?? mysqlSearch(database, Number(env.PUBLIC_MAX_LEVEL || 1)))
      .query(like, needle ? limit + 1 : 0, offset);
    const media = mediaBase.replace(/\/+$/, "");
    const items = rows.slice(0, limit).map(row => ({
      ...row, id: String(row.id), description: row.description ?? "",
      image: row.image ? media + "/" + row.image : null,
    }));
    return json({ data: { items, next_offset: rows.length > limit ? offset + limit : null } }, 200, headers);
  } catch (failure) {
    if (failure instanceof DatabaseContractError) {
      return error(503, "database_schema_mismatch", "Configure a API para usar o banco de dados normalizado.", headers);
    }
    return databaseFailure(failure, "routing", headers);
  }
}

export default { fetch: (request: Request, env: Env) => handle(request, env) } satisfies ExportedHandler<Env>;

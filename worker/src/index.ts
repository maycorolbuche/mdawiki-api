import { mysqlSearch, type SearchBackend } from "./search";
import { DatabaseContractError, withDatabase } from "./database";
import { catalog, home, isCatalogType } from "./public-catalog";
import { articleMediaIsPublic, serveMedia } from "./media";
import { AccountError, openSession } from "./account-session";
import type { AuthState } from "./auth-state";

interface Env {
  PHP_ORIGIN: string;
  AUTH_STATE?: DurableObjectNamespace<AuthState>;
  APP_KEY?: string;
  NATIVE_SEARCH?: string;
  NATIVE_PUBLIC_CATALOG?: string;
  HYPERDRIVE?: Hyperdrive;
  MEDIA?: R2Bucket;
  ALLOWED_ORIGINS?: string;
  MEDIA_PUBLIC_URL?: string;
  PUBLIC_MAX_LEVEL?: string;
}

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

function php(request: Request, env: Env, send: typeof fetch) {
  const incoming = new URL(request.url);
  const upstream = new URL(env.PHP_ORIGIN);
  if (upstream.protocol !== "https:" || upstream.origin === incoming.origin ||
      upstream.username || upstream.password) {
    return error(503, "service_unavailable", "Falha ao processar a solicitação.");
  }
  upstream.pathname = incoming.pathname;
  upstream.search = incoming.search;
  const forwarded = new Request(upstream, request);
  forwarded.headers.delete("host");
  return send(forwarded, { redirect: "manual" });
}

function phpTrim(value: string) {
  return value.replace(/^[ \t\n\r\0\v]+|[ \t\n\r\0\v]+$/g, "");
}

function validEncoding(query: string) {
  try {
    decodeURIComponent(query);
    return true;
  } catch {
    return false;
  }
}

function integer(value: string | null, fallback: number, min: number, max: number) {
  if (value === null) return fallback;
  const trimmed = phpTrim(value);
  if (!/^[+-]?(?:0|[1-9][0-9]*)$/.test(trimmed)) return NaN;
  const number = Number(trimmed);
  return number >= min && number <= max ? number : NaN;
}

export async function handle(request: Request, env: Env, send: typeof fetch = (input, init) => fetch(input, init), backend?: SearchBackend) {
  const url = new URL(request.url);
  const bucket = env.MEDIA;
  const database = env.HYPERDRIVE;
  if (bucket && database && url.pathname.startsWith("/media/") &&
      (request.method === "GET" || request.method === "HEAD")) {
    return serveMedia(url.pathname, bucket, key => articleMediaIsPublic(database, key,
      Number(env.PUBLIC_MAX_LEVEL || 1)), request.method === "HEAD");
  }
  const path = url.pathname.replace(/\/+$/, "") || "/";
  if (request.method === "GET" && path === "/health" && !request.headers.has("Origin")) {
    return json({ status: "ok", service: "mdawiki-api", version: "1", database: "not_checked" });
  }

  const listing = env.NATIVE_PUBLIC_CATALOG === "true" &&
    (path === "/v1/home" || (path === "/v1/catalog" && !url.searchParams.getAll("type").includes("atualizar")));
  const nativeSearch = path === "/v1/search" && env.NATIVE_SEARCH === "true";
  const nativeAccount = env.AUTH_STATE &&
    ((request.method === "GET" && ["/v1/auth/session", "/v1/profile"].includes(path)) ||
     (request.method === "POST" && ["/v1/auth/login", "/v1/auth/logout"].includes(path)));
  const expectedKeys = listing ? ["type", "limit", "offset"] : ["q", "limit", "offset"];
  const keys = [...url.searchParams.keys()];
  const simpleQuery = keys.every(key => expectedKeys.includes(key)) &&
    new Set(keys).size === keys.length && !url.search.includes(";") && validEncoding(url.search);
  if (!env.HYPERDRIVE || (!nativeAccount &&
      (request.method !== "GET" || (!nativeSearch && !listing) || !env.MEDIA_PUBLIC_URL || !simpleQuery))) {
    return php(request, env, send);
  }

  const headers = new Headers();
  const origin = request.headers.get("Origin");
  if (origin) {
    headers.set("Vary", "Origin");
    if (!env.ALLOWED_ORIGINS?.split(",").map(value => value.trim()).includes(origin)) {
      return error(403, "origin_not_allowed", "Origem não autorizada.", headers);
    }
    headers.set("Access-Control-Allow-Origin", origin);
    headers.set("Access-Control-Allow-Credentials", "true");
  }

  if (nativeAccount && env.AUTH_STATE) {
    const config = { ...env, AUTH_STATE: env.AUTH_STATE };
    let body: Record<string, unknown> = {};
    if (request.method === "POST") {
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
            return error(413, "payload_too_large", "Arquivo muito grande.", headers);
          }
          jsonBody += decoder.decode(chunk.value, { stream: true });
        }
        const parsed = JSON.parse(jsonBody + decoder.decode());
        if (parsed === null || typeof parsed !== "object") throw new Error();
        body = parsed;
      } catch {
        return error(400, "invalid_json", "JSON inválido.", headers);
      } finally {
        stream?.releaseLock();
      }
      if (!origin) return error(403, "origin_required", "Origem da solicitação ausente.", headers);
    }
    if (path.startsWith("/v1/auth/")) headers.set("Cache-Control", "private, no-store");
    try {
      const data = await withDatabase(env.HYPERDRIVE, async connection => {
        const session = await openSession(connection, config, request);
        const result = path === "/v1/auth/login" ? await session.login(body)
          : path === "/v1/auth/logout" ? await session.logout(body)
          : path === "/v1/profile" ? await session.profile()
          : await session.snapshot();
        if (session.cookie) headers.append("Set-Cookie", session.cookie);
        return result;
      });
      return json({ data }, 200, headers);
    } catch (failure) {
      if (failure instanceof AccountError) return error(failure.status, failure.code, failure.message, headers);
      if (failure instanceof DatabaseContractError) {
        return error(503, "database_schema_mismatch", "Configure a API para usar o banco de dados normalizado.", headers);
      }
      return error(503, "service_unavailable", "Falha ao processar a solicitação.", headers);
    }
  }

  const mediaBase = env.MEDIA_PUBLIC_URL;
  if (!mediaBase) return php(request, env, send);

  if (listing) {
    const media = mediaBase;
    const level = Number(env.PUBLIC_MAX_LEVEL || 1);
    try {
      const data = await withDatabase(env.HYPERDRIVE, async connection => {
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
      return php(request, env, send);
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
    const rows = await (backend ?? mysqlSearch(env.HYPERDRIVE, Number(env.PUBLIC_MAX_LEVEL || 1)))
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
    // The existing origin owns the error envelope and can still reach MySQL independently.
    return php(request, env, send);
  }
}

export default { fetch: (request: Request, env: Env) => handle(request, env) } satisfies ExportedHandler<Env>;

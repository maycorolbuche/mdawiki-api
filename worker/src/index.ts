import { DatabaseContractError, mysqlSearch, type SearchBackend } from "./search";

interface Env {
  PHP_ORIGIN: string;
  NATIVE_SEARCH?: string;
  HYPERDRIVE?: Hyperdrive;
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
  const path = url.pathname.replace(/\/+$/, "") || "/";
  if (request.method === "GET" && path === "/health" && !request.headers.has("Origin")) {
    return json({ status: "ok", service: "mdawiki-api", version: "1", database: "not_checked" });
  }

  const keys = [...url.searchParams.keys()];
  const simpleQuery = keys.every(key => ["q", "limit", "offset"].includes(key)) &&
    new Set(keys).size === keys.length && !url.search.includes(";") && validEncoding(url.search);
  if (request.method !== "GET" || path !== "/v1/search" || env.NATIVE_SEARCH !== "true" ||
      !env.HYPERDRIVE || !env.MEDIA_PUBLIC_URL || !simpleQuery) {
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
    const media = env.MEDIA_PUBLIC_URL.replace(/\/+$/, "");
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

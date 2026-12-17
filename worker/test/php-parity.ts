// Invoked only by the existing isolated PHP/MySQL integration suite.
import assert from "node:assert/strict";
import { handle } from "../src/index";
import { mysqlSearch, type SearchBackend } from "../src/search";

const base = "http://127.0.0.1:8089";
const origin = "https://site.mda.wiki.br";
const env = {
  PHP_ORIGIN: "https://php.invalid",
  NATIVE_SEARCH: "true",
  ALLOWED_ORIGINS: origin,
  MEDIA_PUBLIC_URL: base + "/media",
  HYPERDRIVE: {
    host: "127.0.0.1", port: 3306, database: "mdawiki_test", user: "root", password: "test",
  } as Hyperdrive,
};

const search = mysqlSearch(env.HYPERDRIVE, 1);
const backend: SearchBackend = {
  async query(...args) {
    try {
      return await search.query(...args);
    } catch (failure) {
      const { code, errno, sqlState } = failure as { code?: string; errno?: number; sqlState?: string };
      console.error("Isolated MySQL search failed", { code, errno, sqlState });
      throw failure;
    }
  },
};

for (const query of ["q=Resposta", "q=Resposta&limit=1&offset=1", "q=a%C3%A7%C3%A3o", "q=%25_%21%27",
  "q=", "q=Resposta&limit=0", "q=Resposta&limit=01", "q=Resposta&offset=-1"]) {
  const request = new Request(base + "/v1/search?" + query, { headers: { Origin: origin } });
  const [legacy, worker] = await Promise.all([
    fetch(request),
    handle(request, env, () => { throw new Error("Unexpected PHP fallback: " + query); }, backend),
  ]);
  assert.equal(worker.status, legacy.status, query);
  for (const name of ["content-type", "cache-control", "vary", "access-control-allow-origin",
    "access-control-allow-credentials", "x-content-type-options"]) {
    assert.equal(worker.headers.get(name), legacy.headers.get(name), name + " " + query);
  }
  assert.deepEqual(await worker.json(), await legacy.json(), query);
}
console.log("PHP ↔ Worker search parity passed");

for (const path of [
  "/v1/catalog", "/v1/catalog?type=categorias", "/v1/catalog?type=paginas_sem_categoria",
  "/v1/catalog?type=redirecionamentos", "/v1/catalog?type=imagens",
  "/v1/catalog?type=imagens_inexistentes", "/v1/catalog?type=videos",
  "/v1/catalog?type=links_inexistentes", "/v1/catalog?type=desconhecido", "/v1/catalog?limit=0",
  "/v1/home",
]) {
  const request = new Request(base + path, { headers: { Origin: origin } });
  const [php, worker] = await Promise.all([
    fetch(request),
    handle(request, { ...env, NATIVE_PUBLIC_CATALOG: "true" }, () => {
      throw new Error("Unexpected PHP fallback: " + path);
    }),
  ]);
  assert.equal(worker.status, php.status, path);
  const original = await php.json() as { data?: Record<string, unknown> };
  const port = await worker.json() as typeof original;
  if (path === "/v1/home") {
    // Independently sampled rows have no common ordering or guaranteed membership.
    for (const field of ["random", "missing"]) {
      assert.ok(Array.isArray(original.data?.[field]));
      assert.ok(Array.isArray(port.data?.[field]));
      delete original.data?.[field];
      delete port.data?.[field];
    }
  }
  assert.deepEqual(port, original, path);
}
console.log("PHP ↔ Worker home and catalog parity passed");

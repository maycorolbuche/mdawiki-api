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

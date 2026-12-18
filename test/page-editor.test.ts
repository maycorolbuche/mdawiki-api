import assert from "node:assert/strict";
import { test } from "node:test";
import type { Connection, RowDataPacket } from "mysql2/promise";
import { decodePageSlug, editor, history, pageVersion } from "../src/page-editor";
import { normalizeTemplates } from "../src/page-templates";
import { renderTemplates } from "../src/template-html";

import { pageAddress } from "../src/page-address";

const page = { id: 9, slug: "Árvore", title: "Árvore", source: "Olá",
  updated_at: "2026-12-17 15:01:05", updated_by: 4, kind: "article" } as RowDataPacket;

test("normalizes accented URLs with Unicode case folding and rejects nested slugs", () => {
  assert.deepEqual(pageAddress("Árvore & Straße"), { slug: "Árvore-Straße", identifier: "arvore-strasse" });
  assert.equal(decodePageSlug("%C3%81rvore"), "Árvore");
  assert.throws(() => decodePageSlug("x%2Fy"), { code: "invalid_slug" });
});

test("builds optimistic locking token from PHP byte-counted serialization", () => {
  assert.equal(pageVersion(page, [17], [], null), "5bdf3d74c6bf803ac2d003d3791cc2fd9c00b39422fe247ac86ab60035e1fa19");
  assert.notEqual(pageVersion(page, [18], [], null), pageVersion(page, [17], [], null));
});

test("keeps template field order, defaults and normalized dates for stored data", () => {
  const templates = normalizeTemplates([
    { template: "person", meta: { display_name: "Legacy", positions: [
      { title: "Anterior", start_date: "1999" }, { title: "Atual", start_date: "2025-02" },
    ] } },
    { template: "adventurer_honor", meta: { code: "007", origin_institution: "DSA" } },
  ], true);
  assert.deepEqual(templates.map(item => item.template), ["adventurer_honor", "person"]);
  assert.deepEqual(templates[0].meta, {
    area_code: "", code: "7", icon: "", origin_institution: "DSA", is_obsolete: false,
  });
  assert.match(JSON.stringify(templates[1].meta), /Atual.*Anterior/);
});

test("renders the Community Activities honor using the Health and Science colors", async () => {
  const templates = normalizeTemplates([
    { template: "adventurer_honor", meta: { area_code: "AC", code: "1" } },
  ]);
  const html = await renderTemplates(templates, "Teste", async () => "", async () => "");
  assert.match(html, /<td>AC - Atividades Comunitárias<\/td><td>001<\/td>/);
  assert.match(html, /background:#391868;color:#FFF;/);
  assert.match(html, /background:#6C3F92;color:#FFF;/);
});

test("editor preserves permission checks and history keeps deleted categories", async () => {
  const db = {
    async query(sql: string) {
      if (sql.includes("FROM pages WHERE identifier")) return [[page]];
      if (sql.includes("FROM page_revisions")) {
        return [[{ id: 3, source: "Olá", category_ids: "[17]", templates: null,
          author_id: 4, FOTO: "avatar.png", title: "Árvore" }]];
      }
      if (sql.includes("FROM users u")) return [[{ id: 4 }]];
      return [[]];
    },
  } as unknown as Connection;
  await assert.rejects(editor(db, { role: "reader" }, "Árvore"), { code: "permission_denied" });
  assert.deepEqual(await editor(db, { role: "user" }, "Árvore", "Novo nome"), { slug: "Novo-nome" });
  const result = await history(db, { role: "reader", NIVEL: 0 }, "Árvore", 12n, file => file);
  assert.deepEqual(result.revisions[0], {
    id: 3, source: "Olá", title: "Árvore", templates: [],
    categories: [{ key: "deleted:17", title: "Categoria excluída (#17)" }],
    author_plus_active: true, author_photo: "avatar.png",
  });
});

test("revises only internal image links in saved historical HTML", async () => {
  const { revisionImageLinks } = await import("../src/article-html");
  const db = {
    async query(_sql: string, values: [Buffer, number]) {
      assert.equal(values[0].toString(), "arvore");
      assert.equal(values[1], 1);
      return [[{ slug: "A Árvore" }]];
    },
  } as unknown as Connection;
  const html = '<a class="old" href="/site/Imagem@%C3%81rvore"><img src="/old.png"></a>' +
    '<a href="https://other.example/i/Árvore">externo</a>';
  assert.equal(await revisionImageLinks(db, html, "https://mda.wiki.br", 1),
    '<a class="old" href="https://mda.wiki.br/i/A%20%C3%81rvore"><img src="/old.png"></a>' +
    '<a href="https://other.example/i/Árvore">externo</a>');
});

test("resolves disambiguation aliases by the entire normalized term", async () => {
  const { disambiguations } = await import("../src/wiki-read");
  const db = {
    async query(sql: string) {
      if (sql.includes("WHERE identifier")) return [[]];
      if (sql.includes("FROM disambiguations")) {
        return [[{ id: 7, name: "Líder", slug: "Líder", terms: '["LD1"]' }]];
      }
      return [[{ slug: "Cartão-de-Líder", title: "Cartão de Líder" }]];
    },
  } as unknown as Connection;
  assert.deepEqual(await disambiguations(db, "ld1"), {
    id: 7, name: "Líder", slug: "Líder",
    pages: [{ slug: "Cartão-de-Líder", title: "Cartão de Líder" }],
  });
  await assert.rejects(disambiguations(db, "LD1-Outro"), { code: "not_found" });
});

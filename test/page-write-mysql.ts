// Run against a fresh, disposable MySQL instance only.
import assert from "node:assert/strict";
import { createHmac } from "node:crypto";
import { readFile } from "node:fs/promises";
import { createConnection, type RowDataPacket } from "mysql2/promise";
import { previewPage, writePage } from "../src/page-write";
import { editor, history } from "../src/page-editor";
import { publicPageBySlug, publicPages } from "../src/public-pages";
import { adminComments, listComments, writeComment } from "../src/page-comments";
import { activateAccount, forgotPassword, registerAccount, resendActivation, resetPassword } from "../src/account-recovery";
import { verifyPassword } from "../src/password";
import { plusCheckout } from "../src/plus-checkout";
import { editImage, updateAvatar } from "../src/image-service";

const isolated = process.env.WORKER_MYSQL_FIXTURE;
if (!isolated) throw new Error("Set WORKER_MYSQL_FIXTURE to the disposable MySQL connection URL");
const url = new URL(isolated);
assert.equal(url.hostname, "127.0.0.1");
assert.equal(url.pathname, "/mdawiki_worker_fixture");
const db = await createConnection({
  host: url.hostname, port: Number(url.port || 3306), database: url.pathname.slice(1),
  user: decodeURIComponent(url.username), password: decodeURIComponent(url.password),
  // The fixture is disposable and its address is restricted to loopback above.
  allowPublicKeyRetrieval: true,
  multipleStatements: true, dateStrings: true, supportBigNumbers: true,
});
const config = { frontend: "https://mda.wiki.br", media: "https://api.mda.wiki.br/media", level: 1 };

try {
  const [tables] = await db.query<RowDataPacket[]>("SHOW TABLES");
  assert.equal(tables.length, 0, "fixture schema must start empty");
  for (const name of ["001_database.sql", "002_drop_pages_legacy_identifier.sql",
    "005_rename_page_media_to_page_images.sql", "017_plus.sql", "018_user_club_type.sql", "019_plus_checkout.sql", "020_page_comments.sql"]) {
    await db.query(await readFile(new URL("./fixtures/mysql/" + name, import.meta.url), "utf8"));
  }
  await db.query("SET SESSION sql_mode = CONCAT(@@sql_mode, ',NO_BACKSLASH_ESCAPES')");
  await db.query(`INSERT INTO users (id, email, name, display_name, password_hash, is_active, role, public_id)
    VALUES (7, 'example@test.invalid', 'Autor', 'Autor', 'test', 1, 'admin', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa')`);
  const user = { ID: 7, NIVEL: 5, role: "admin" };
  const initial = { base_version: "", title: "Artigo de Teste", format: "markdown",
    source: "# Cabeçalho\n\n**Uma edição** e [[Página ausente]].\n\n![Foto](/i/Foto){width=120}",
    categories: ["Categoria de Teste"] };
  const preview = await previewPage(db, "Artigo-de-Teste", initial, user, config);
  assert.match(preview.html, /<h1 id="cabecalho">Cabeçalho<\/h1>/);
  assert.match(preview.html, /<strong>Uma edição<\/strong>/);
  assert.match(preview.html, /https:\/\/mda\.wiki\.br\/i\/Foto/);
  const saved = await writePage(db, "Artigo-de-Teste", initial, user, config);
  assert.equal(saved.revision, 1);
  const opened = await editor(db, user, "Artigo-de-Teste");
  assert.equal("base_version" in opened ? opened.base_version : null, saved.base_version);
  const [missing] = await db.query<RowDataPacket[]>("SELECT href FROM page_missing_links");
  const [images] = await db.query<RowDataPacket[]>("SELECT slug FROM images");
  assert.deepEqual(missing.map(row => row.href), ["/pagina-ausente"]);
  assert.deepEqual(images.map(row => row.slug), ["Foto"]);
  const article = await publicPageBySlug(db, "Artigo-de-Teste", config, true);
  assert.equal(article?.canonical_url, "https://mda.wiki.br/Artigo-de-Teste/");
  assert.match(article?.html ?? "", /class="text-danger">Página ausente<\/a>/);
  assert.equal(article?.missing_links[0].slug, "Página-ausente");
  const listingStart = await publicPages(db, 1, "", config);
  assert.equal(listingStart.next_cursor, article?.id);
  const unchanged = await writePage(db, "Artigo-de-Teste", { ...initial, base_version: saved.base_version }, user, config);
  assert.equal(unchanged.revision, 1);
  await assert.rejects(writePage(db, "Artigo-de-Teste", { ...initial, base_version: "bad" }, user, config), { code: "edit_conflict" });
  await assert.rejects(writePage(db, "Artigo-de-Teste", {
    ...initial, title: "Outro nome", base_version: saved.base_version, source: ":::galeria\n\nSem fechamento",
  }, user, config), { code: "invalid_block" });
  const [afterFailure] = await db.query<RowDataPacket[]>("SELECT slug FROM pages WHERE identifier = 'artigo-de-teste'");
  assert.equal(afterFailure[0].slug, "Artigo-de-Teste");
  const changed = await writePage(db, "Artigo-de-Teste", {
    ...initial, title: "Título novo", base_version: saved.base_version, source: "Texto novo.",
  }, user, config);
  assert.equal(changed.slug, "Título-novo");
  assert.equal(changed.revision, 2);
  const restored = await writePage(db, changed.slug, { base_version: changed.base_version, revision: 1 }, user, config, "restore");
  assert.equal(restored.slug, "Título-novo");
  assert.equal(restored.revision, 3);
  const listing = await history(db, user, restored.slug, 99n, () => null);
  assert.deepEqual(listing.revisions.map(item => Number((item as Record<string, unknown>).id)), [3, 2, 1]);
  assert.equal(listing.base_version, restored.base_version);
  const content = "data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aK2sAAAAASUVORK5CYII=";
  const objects = new Map<string, Buffer>();
  const bucket = {
    async put(key: string, data: Buffer) { objects.set(key, data); },
    async get(key: string) {
      const data = objects.get(key);
      if (!data) return null;
      return { arrayBuffer: async () => data, size: data.length, body: new Blob([new Uint8Array(data)]).stream() };
    },
  } as unknown as R2Bucket;
  const notifications = { async event() {} };
  const image = await editImage(db, bucket, "Foto", { base_version: "", data: content }, user, config, notifications);
  assert.match(image.url ?? "", /articles\/[0-9a-f]{64}\.png$/);
  assert.equal(image.history.length, 1);
  assert.equal(image.pages[0].slug, "Título-novo");
  const updatedArticle = await publicPageBySlug(db, changed.slug, config, false);
  assert.ok(updatedArticle?.html.includes(image.url ?? "not present"));
  const cleared = await editImage(db, bucket, "Foto", { base_version: image.version, clear: true }, user, config, notifications);
  assert.equal(cleared.url, null);
  const restoredImage = await editImage(db, bucket, "Foto", { base_version: "", revision_id: image.history[0].id }, user, config, notifications);
  assert.equal(restoredImage.url, image.url);
  const avatar = await updateAvatar(db, bucket, { data: content }, { ...user, FOTO: null } as RowDataPacket, config, notifications);
  assert.match(avatar.url ?? "", /users\/[0-9a-f]{32}\.png$/);
  const rebuilt = await writePage(db, changed.slug, {}, user, config, "rebuild");
  assert.equal(rebuilt.revision, 3);
  const actor = { ...user, APELIDO: "Autor" };
  const comment = await writeComment(db, changed.slug, { body: "Um comentário" }, actor);
  assert.equal(comment.event?.page.slug, changed.slug);
  const reply = await writeComment(db, changed.slug, { parent_id: comment.id, body: "Resposta" }, actor);
  await writeComment(db, changed.slug, { action: "update", id: comment.id, body: "Comentário revisado" }, actor);
  let comments = await listComments(db, changed.slug, new URLSearchParams(), actor, config.media);
  assert.equal(comments.items[0].can_edit, true);
  assert.equal(comments.items[0].edited, true);
  assert.equal(comments.items[0].replies[0].id, reply.id);
  await writeComment(db, changed.slug, { action: "delete", id: comment.id }, actor);
  comments = await listComments(db, changed.slug, new URLSearchParams(), null, config.media);
  assert.equal(comments.items[0].deleted, true);
  assert.equal(comments.items[0].replies[0].reply_to, "Comentário excluído");
  const admin = await adminComments(db, new URLSearchParams(), user);
  assert.equal(admin.items[1].history[0].comment, "Um comentário");
  const deliveries: { to: string; code?: string; url?: string }[] = [];
  const account = { frontend: config.frontend, key: "test-secret-test-secret-test-secret-1", mail: {
    async security(to: string, _subject: string, _message: string, code?: string, url?: string) {
      deliveries.push({ to, code, url });
    },
    async event() {},
  } };
  const newUser = { email: "new@fixture.invalid", name: "Testador", password: "Senha!123", password_confirmation: "Senha!123" };
  await registerAccount(db, newUser, account);
  await assert.rejects(registerAccount(db, newUser, account), { code: "email_exists" });
  const firstCode = deliveries.at(-1)?.code;
  assert.match(firstCode ?? "", /^\d{6}$/);
  await resendActivation(db, newUser, account);
  const secondCode = deliveries.at(-1)?.code;
  assert.notEqual(secondCode, firstCode);
  await assert.rejects(activateAccount(db, { email: newUser.email, code: firstCode }, account), { code: "invalid_code" });
  await activateAccount(db, { email: newUser.email, code: secondCode }, account);
  await forgotPassword(db, newUser, account);
  const link = deliveries.at(-1)?.url;
  assert.ok(link);
  const token = new URL(link).searchParams.get("token");
  await resetPassword(db, { ...newUser, password: "Alterada!12", password_confirmation: "Alterada!12", token }, account);
  await assert.rejects(resetPassword(db, { ...newUser, token }, account), { code: "invalid_token" });
  const [users] = await db.query<RowDataPacket[]>("SELECT id, password_hash FROM users WHERE email = 'new@fixture.invalid'");
  assert.ok(await verifyPassword("Alterada!12", users[0].id, account.key, users[0].password_hash));
  await db.query("UPDATE plus_plans SET is_available = 1, price_cents = 1500 WHERE code = 'plus-3m'");
  const remoteId = "ORDTSTABCDEFGHIJK123";
  const configPlus = { APP_ENV: "test", PLUS_CHECKOUT_ENABLED: "true", PLUS_MP_MODE: "test",
    PLUS_MP_TEST_TOKEN: "TEST-fixture", PLUS_MP_WEBHOOK_SECRET: "fixture-webhook-secret",
    PLUS_MP_COLLECTOR_ID: "123456", PLUS_MP_WEBHOOK_URL: "https://api.mda.wiki.br/v1/webhooks/mercado-pago",
    FRONTEND_URL: "https://mda.wiki.br" };
  let order: Record<string, unknown>;
  const plus = plusCheckout(db, configPlus, async (path, body, key) => {
    if (path === "/v1/orders") {
      assert.match(key ?? "", /^[0-9a-f-]{36}$/);
      assert.equal(body?.total_amount, "15.00");
      order = { id: remoteId, user_id: 123456, external_reference: body?.external_reference, currency: "BRL",
        type: "online", checkout_url: "https://sandbox.mercadopago.com.br/test" };
      return order;
    }
    assert.equal(path, "/v1/orders/" + remoteId);
    return order;
  });
  await plus.start(7, "example@test.invalid", "plus-3m");
  const requestId = "worker-test";
  const ts = "1800000000";
  const signature = "ts=" + ts + ",v1=" + createHmac("sha256", configPlus.PLUS_MP_WEBHOOK_SECRET)
    .update(`id:${remoteId};request-id:${requestId};ts:${ts};`).digest("hex");
  await assert.rejects(plus.webhook(remoteId, requestId, "ts=1800000000,v1=wrong"), { code: "invalid_signature" });
  Object.assign(order!, { status: "processed", status_detail: "accredited", total_amount: "15.00", total_paid_amount: "15.00" });
  await plus.webhook(remoteId, requestId, signature);
  await plus.webhook(remoteId, requestId, signature);
  let dashboard = await plus.dashboard(7);
  assert.equal(dashboard.orders.length, 1);
  assert.equal(dashboard.orders[0].status, "approved");
  assert.ok(dashboard.orders[0].ends_at);
  Object.assign(order!, { status: "refunded", status_detail: "refunded" });
  await plus.webhook(remoteId, requestId, signature);
  dashboard = await plus.dashboard(7);
  assert.equal(dashboard.orders[0].status, "refunded");
  assert.ok(dashboard.orders[0].revoked_at);
  console.log("MySQL Worker article, image, comment, account and mocked checkout workflows passed");
} finally {
  await db.end();
}

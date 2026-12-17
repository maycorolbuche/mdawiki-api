import { withDatabase } from "./database";
import type { RowDataPacket } from "mysql2/promise";
import { Buffer } from "node:buffer";

const types: Readonly<Record<string, string>> = {
  svg: "image/svg+xml", png: "image/png", jpg: "image/jpeg", jpeg: "image/jpeg",
  gif: "image/gif", webp: "image/webp", avif: "image/avif", bmp: "image/bmp",
};
const placeholder = '<svg xmlns="http://www.w3.org/2000/svg" width="120" height="90" viewBox="0 0 120 90"><title>Sem imagem</title><rect width="120" height="90" rx="6" fill="#edf0f4"/><g stroke="#64748b" stroke-width="3" fill="none"><rect x="36" y="14" width="48" height="36" rx="3"/><path d="m37 44 13-12 9 8 8-11 16 15"/><circle cx="72" cy="23" r="3"/></g><text x="60" y="72" fill="#334155" font-size="13" font-family="sans-serif" text-anchor="middle">Sem imagem</text></svg>';

export function validMediaKey(key: string) {
  return !/[\x00-\x1f\x7f\\]/.test(key) && !key.split("/").some(part => part === "" || part === "." || part === "..");
}

export function mediaContentType(key: string) {
  const file = key.split("/").at(-1) ?? "";
  const extension = file.includes(".") ? (file.split(".").at(-1) ?? "").toLowerCase() : "";
  return Object.hasOwn(types, extension) ? types[extension] : null;
}

export function managedMediaKey(key: string) {
  return validMediaKey(key) && /^(?:articles|users|wiki|wiki_mini|wiki_cp)\/[^/]+$/.test(key) && mediaContentType(key) !== null;
}

export async function serveMedia(path: string, bucket: Pick<R2Bucket, "get">,
  canServeArticle: (key: string) => Promise<boolean>, head: boolean) {
  const headers = new Headers({ "X-Content-Type-Options": "nosniff" });
  if (path === "/media/assets/img_nao_encontrada.svg") {
    headers.set("Content-Type", "image/svg+xml");
    return new Response(head ? null : placeholder, { headers });
  }

  let key: string;
  try {
    key = decodeURIComponent(path.slice("/media/".length));
  } catch {
    return new Response(null, { status: 404 });
  }
  const type = mediaContentType(key);
  if (!type || !validMediaKey(key)) {
    return new Response(null, { status: 404 });
  }
  try {
    if (key.toLowerCase().startsWith("articles/") && !await canServeArticle(key)) {
      return new Response(null, { status: 404 });
    }
    const object = await bucket.get(key);
    if (!object) return new Response(null, { status: 404 });
    if (head) await object.body.cancel();
    headers.set("Content-Type", type);
    headers.set("Content-Security-Policy", "sandbox; default-src 'none'; style-src 'unsafe-inline'");
    headers.set("Cache-Control", "public, max-age=0, must-revalidate");
    return new Response(head ? null : object.body, { headers });
  } catch {
    return new Response(null, { status: 503 });
  }
}

export async function articleMediaIsPublic(binding: Hyperdrive, key: string, maxLevel: number) {
  return withDatabase(binding, async connection => {
    const [rows] = await connection.query<RowDataPacket[]>(`
      SELECT f.id FROM files f JOIN images i ON i.access_level_id <= ?
      WHERE f.storage_key = ? AND (i.file_id = f.id OR EXISTS (
        SELECT 1 FROM image_revisions r WHERE r.image_id = i.id AND r.file_id = f.id
          AND r.access_level_id <= ?
      )) LIMIT 1`, [maxLevel, Buffer.from(key, "utf8"), maxLevel]);
    return rows.length > 0;
  });
}

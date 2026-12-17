import type { Connection } from "mysql2/promise";
import { AccountError, type openSession } from "./account-session";
import { adminTransaction } from "./admin-directory";
import { pageAddress } from "./page-address";
import { publicPage } from "./public-catalog";
import { pageQuery } from "./page-relations";

export async function recordVisit(db: Connection, slug: string, session: Awaited<ReturnType<typeof openSession>>) {
  const [pages] = await pageQuery(db, "SELECT p.id FROM pages p WHERE p.identifier = ? AND " + publicPage, [
    pageAddress(slug).identifier,
  ]);
  if (!pages[0]) throw new AccountError(404, "not_found", "Página não encontrada.");
  const id = String(pages[0].id);
  const counted = await session.trackVisit(id, async time => adminTransaction(db, async () => {
    await pageQuery(db, "INSERT INTO page_visits (page_id, visited_at) VALUES (?, ?)", [id, time]);
    await pageQuery(db, "UPDATE pages SET view_count = COALESCE(view_count, 0) + 1 WHERE id = ?", [id]);
  }));
  return { counted };
}

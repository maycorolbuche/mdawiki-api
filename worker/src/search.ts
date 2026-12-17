import { Buffer } from "node:buffer";
import { createConnection, type ConnectionOptions, type RowDataPacket } from "mysql2/promise";

export interface SearchBackend {
  query(like: string, limit: number, offset: number): Promise<RowDataPacket[]>;
}

export class DatabaseContractError extends Error {}

export function mysqlSearch(binding: Hyperdrive, maxLevel: number): SearchBackend {
  const options: ConnectionOptions = {
    host: binding.host, port: binding.port, user: binding.user,
    password: binding.password, database: binding.database,
    charset: "utf8mb4", dateStrings: true, supportBigNumbers: true, bigNumberStrings: true,
    disableEval: true, multipleStatements: false,
  };
  return {
    async query(like, limit, offset) {
      const connection = await createConnection(options);
      try {
        const [columns] = await connection.query<RowDataPacket[]>(`
          SELECT COLUMN_NAME FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pages' AND COLUMN_NAME = 'identifier'`);
        if (columns.length === 0) throw new DatabaseContractError();
        if (limit === 0) return [];
        // mysql2 formats Buffer values as hex literals independent of SQL escape modes.
        const pattern = Buffer.from(like, "utf8");
        const [rows] = await connection.query<RowDataPacket[]>(`
          SELECT p.id, p.slug, COALESCE(p.title, p.slug) AS title,
            COALESCE(p.updated_at, p.created_at) AS updated_at,
            LEFT(CASE WHEN target.id IS NULL THEN p.plain_text ELSE target.plain_text END, 240) AS description,
            target.slug AS redirect_slug, COALESCE(target.title, target.slug) AS redirect_title,
            (SELECT f.storage_key FROM page_images m
              JOIN images i ON i.id = m.image_id JOIN files f ON f.id = i.file_id
              WHERE m.page_id = COALESCE(target.id, p.id) AND COALESCE(m.is_template, 0) = 0
                AND i.access_level_id <= ?
              ORDER BY m.position, m.id LIMIT 1) AS image
          FROM pages p
          LEFT JOIN pages target ON target.id = (
            SELECT r.target_page_id FROM page_redirects r WHERE r.page_id = p.id ORDER BY r.position, r.id LIMIT 1
          ) AND target.is_searchable = 1 AND CHAR_LENGTH(target.identifier) > 1 AND target.kind <> 'system'
          WHERE p.is_searchable = 1 AND CHAR_LENGTH(p.identifier) > 1 AND p.kind <> 'system'
            AND (p.title LIKE (CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci) ESCAPE '!' OR p.plain_text LIKE (CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci) ESCAPE '!')
          ORDER BY CASE WHEN p.title LIKE (CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci) ESCAPE '!' THEN 0 ELSE 1 END, p.title, p.id
          LIMIT ? OFFSET ?`, [maxLevel, pattern, pattern, pattern, limit, offset]);
        return rows;
      } finally {
        connection.destroy();
      }
    },
  };
}

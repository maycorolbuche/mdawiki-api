import type { Connection, RowDataPacket } from "mysql2/promise";

export const publicPage = "p.is_searchable = 1 AND CHAR_LENGTH(p.identifier) > 1 AND p.kind <> 'system'";
const content = " AND p.source REGEXP '[^[:space:]]'";
const publicArticle = publicPage + " AND p.kind <> 'image' AND p.slug NOT LIKE '@%'";
const publicArticles = `SELECT p.id, p.slug, COALESCE(p.title, p.slug) AS title FROM pages p WHERE ${publicArticle}`;
const withoutCategory = content + `
  AND NOT EXISTS (SELECT 1 FROM page_categories c WHERE c.page_id = p.id)
  AND NOT EXISTS (SELECT 1 FROM page_categories c WHERE c.category_id = p.id)
  AND NOT EXISTS (SELECT 1 FROM page_redirects r WHERE r.page_id = p.id)`;

const missingFrom = `FROM page_missing_links m JOIN pages p ON p.id = m.page_id
  WHERE NOT EXISTS (SELECT 1 FROM pages target WHERE target.identifier = SUBSTRING(m.href, 2))`;
const missingColumns = `m.href AS id, SUBSTRING(m.href, 2) AS slug,
  COALESCE(MIN(NULLIF(m.link_text, '')), REPLACE(SUBSTRING(m.href, 2), '-', ' ')) AS title`;
const catalogQueries = {
  paginas: publicArticles,
  categorias: publicArticles + ' AND EXISTS (SELECT 1 FROM page_categories c WHERE c.category_id = p.id)',
  paginas_sem_categoria: publicArticles + withoutCategory,
  redirecionamentos: `SELECT r.id, p.slug, COALESCE(p.title, p.slug) AS title,
    target.slug AS destination, COALESCE(target.title, target.slug) AS destination_title
    FROM page_redirects r JOIN pages p ON p.id = r.page_id
    JOIN pages target ON target.id = r.target_page_id WHERE ${publicArticle}
    AND target.is_searchable = 1 AND CHAR_LENGTH(target.identifier) > 1
    AND target.kind NOT IN ('image', 'system') AND target.slug NOT LIKE '@%'`,
  imagens: `SELECT i.id, i.slug, COALESCE(i.title, i.slug) AS title, i.meta, f.size_bytes, f.storage_key
    FROM images i LEFT JOIN files f ON f.id = i.file_id WHERE i.access_level_id <= ?`,
  imagens_inexistentes: `SELECT i.id, i.slug, COALESCE(i.title, i.slug) AS title
    FROM images i WHERE i.access_level_id <= ? AND i.file_id IS NULL`,
  videos: `SELECT v.id, p.slug, COALESCE(p.title, p.slug) AS title, v.url
    FROM page_videos v JOIN pages p ON p.id = v.page_id
    WHERE ${publicArticle} AND v.url IS NOT NULL AND v.url <> '' AND v.error_message IS NULL`,
  links_inexistentes: `SELECT ${missingColumns},
    MIN(CASE WHEN REPLACE(REPLACE(TRIM(m.link_text), ' ', '-'), '_', '-') =
      SUBSTRING(m.href, 2) COLLATE utf8mb4_unicode_ci THEN m.link_text END) AS slug_title
    ${missingFrom} AND ${publicArticle} GROUP BY m.href`,
};

export function isCatalogType(type: string): type is keyof typeof catalogQueries {
  return Object.hasOwn(catalogQueries, type);
}

export function mediaUrl(base: string, key: string | null) {
  return key ? base.replace(/\/+$/, "") + "/" + key : null;
}

export async function catalog(connection: Connection, type: keyof typeof catalogQueries, limit: number,
  offset: number, maxLevel: number, media: string) {
  const parameters = type === "imagens" || type === "imagens_inexistentes" ? [maxLevel] : [];
  const [rows] = await connection.query<RowDataPacket[]>(
    catalogQueries[type] + " ORDER BY title, id LIMIT ? OFFSET ?", [...parameters, limit + 1, offset]);
  const items = rows.slice(0, limit).map(row => {
    if (type === "links_inexistentes") {
      const { slug_title, ...item } = row;
      if (typeof slug_title === "string") {
        const canonical = slug_title.normalize("NFC").replace(/[^\p{L}\p{M}\p{N}]+/gu, "-").replace(/^-|-$/g, "");
        const identifier = canonical.toLowerCase().replaceAll("ß", "ss").replaceAll("ς", "σ")
          .normalize("NFD").replace(/\p{M}+/gu, "").normalize("NFC");
        if ("/" + identifier === item.id) item.slug = canonical;
      }
      return item;
    }
    if (type !== "imagens") return row;
    const { meta, storage_key, ...item } = row;
    const metadata = ((typeof meta === "string" ? JSON.parse(meta) : meta) ?? {}) as Record<string, unknown>;
    const filename = storage_key?.split("/").at(-1) ?? "";
    const extension = filename.includes(".") ? filename.split(".").at(-1) : "";
    return { ...item, image: mediaUrl(media, storage_key), width: metadata.width ?? null,
      height: metadata.height ?? null, extension: metadata.extension ?? (storage_key ? extension : null) };
  });
  return { type, items, next_offset: rows.length > limit ? offset + limit : null };
}

function shorten(text: string | null): string {
  const normalized = (text ?? "").replace(/\s+/gu, " ").trim();
  const characters = [...normalized];
  if (characters.length <= 240) return normalized;
  let prefix = characters.slice(0, 240).join("");
  if (!prefix.endsWith(" ")) {
    prefix += characters.slice(240).join("").match(/^\S+/u)?.[0] ?? "";
    if (prefix === normalized) return normalized;
  }
  return prefix.trimEnd() + "...";
}

export async function home(connection: Connection, maxLevel: number, media: string) {
  const columns = `p.id, p.slug, COALESCE(p.title, p.slug) AS title,
    COALESCE(p.updated_at, p.created_at) AS updated_at, p.plain_text AS description,
    (SELECT f.storage_key FROM page_images m
      JOIN images i ON i.id = m.image_id JOIN files f ON f.id = i.file_id
      WHERE m.page_id = p.id AND COALESCE(m.is_template, 0) = 0 AND i.access_level_id <= ?
      ORDER BY m.position, m.id LIMIT 1) AS image`;
  const select = `SELECT ${columns} FROM pages p WHERE ${publicPage}${content}`;
  const cards = async (sql: string, parameters: number[] = [maxLevel]) => {
    const [rows] = await connection.query<RowDataPacket[]>(sql, parameters);
    return rows.map(row => ({
      ...row, id: String(row.id), description: shorten(row.description), image: mediaUrl(media, row.image),
    }));
  };
  const random = await cards(select +
    " AND NOT EXISTS (SELECT 1 FROM page_redirects r WHERE r.page_id = p.id) ORDER BY RAND() LIMIT 3");
  const recent = await cards(select + " ORDER BY updated_at DESC, p.id LIMIT 10");
  const popular = await cards(select + " ORDER BY p.view_count DESC, p.id LIMIT 10");
  const [missing] = await connection.query<RowDataPacket[]>(`SELECT ${missingColumns} ${missingFrom}
    AND ${publicPage} GROUP BY m.href ORDER BY RAND() LIMIT 10`);
  const now = Math.floor(Date.now() / 1000);
  const top = (days: number) => cards(`SELECT ${columns}, v.views FROM pages p JOIN
    (SELECT page_id, COUNT(*) AS views FROM page_visits
      WHERE visited_at >= ? AND visited_at <= ? GROUP BY page_id) v ON v.page_id = p.id
    WHERE ${publicPage}${content} ORDER BY v.views DESC, p.id LIMIT 10`, [maxLevel, now - days * 86400, now]);
  const top24h = await top(1);
  return { random, recent, popular, missing, top_24h: top24h,
    top_week: await top(7), top_month: await top(30), top_today: top24h };
}

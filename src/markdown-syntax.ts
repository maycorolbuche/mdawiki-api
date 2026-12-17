export function outsideFences(source: string, transform: (line: string) => string) {
  let fence = "";
  return source.replace(/\r\n?/g, "\n").split("\n").map(line => {
    const marker = /^[ \t]*(`{3,}|~{3,})(.*)$/.exec(line);
    if (marker) {
      if (!fence) fence = marker[1];
      else if (marker[1][0] === fence[0] && marker[1].length >= fence.length && !marker[2].trim()) fence = "";
      return line;
    }
    return fence ? line : transform(line);
  }).join("\n");
}

const accentFrom = "áàâãäéèêëíìîïóòôõöúùûüçñÁÀÂÃÄÉÈÊËÍÌÎÏÓÒÔÕÖÚÙÛÜÇÑ";
const accentTo = "aaaaaeeeeiiiiooooouuuucnAAAAAEEEEIIIIOOOOOUUUUCN";
export function headingId(title: string) {
  return title.replace(/[áàâãäéèêëíìîïóòôõöúùûüçñÁÀÂÃÄÉÈÊËÍÌÎÏÓÒÔÕÖÚÙÛÜÇÑ]/g,
    ch => accentTo[accentFrom.indexOf(ch)]).replace(/[']/g, "").replace(/ /g, "_").toLowerCase();
}

export function wikiSection(source: string, section: string, includeSubsections: boolean) {
  if (!section) return source;
  const headingLines = new Map<number, { level: number; title: string }>();
  let current = 0;
  // Fenced lines remain untouched. Use a unique marker to identify headings outside fences.
  const marker = "mdawikisection" + crypto.randomUUID();
  const lines = outsideFences(source, line => /^ {0,3}#{1,6}[ \t]+/.test(line) ? marker + line : line).split("\n");
  for (const line of lines) {
    if (line.startsWith(marker)) {
      const heading = /^ {0,3}(#{1,6})[ \t]+(.+?)\s*#*\s*$/.exec(line.slice(marker.length));
      if (heading) headingLines.set(current, { level: heading[1].length, title: heading[2].trim() });
    }
    current++;
  }
  const result: string[] = [];
  let level: number | undefined;
  let inside = section === "!";
  for (const [index, raw] of lines.entries()) {
    const heading = headingLines.get(index);
    if (heading) {
      if (inside && (level === undefined || !includeSubsections || heading.level <= level)) break;
      if (!inside && headingId(decodeWikiUri(section)) === headingId(heading.title)) {
        inside = true;
        level = heading.level;
        continue;
      }
    }
    if (inside) result.push(raw.startsWith(marker) ? raw.slice(marker.length) : raw);
  }
  return result.join("\n");
}

export function decodeWikiUri(value: string) {
  try { return decodeURIComponent(value); } catch { return value; }
}

export function youtubeId(value: string) {
  try {
    const url = new URL(value);
    if (!["https:", "http:"].includes(url.protocol) || url.username || url.password || url.port ||
        /^https?:\/\/[^/]+:\d+(?:[/?#]|$)/i.test(value)) return null;
    let id: string | null = null;
    if (url.hostname === "youtu.be") id = url.pathname.replace(/^\/+/, "");
    else if (["youtube.com", "www.youtube.com", "m.youtube.com", "www.youtube-nocookie.com"].includes(url.hostname)) {
      id = url.pathname === "/watch" ? url.searchParams.get("v") : /^\/(?:embed|shorts)\/([^/]+)$/.exec(url.pathname)?.[1] ?? null;
    }
    return id && /^[A-Za-z0-9_-]{11}$/.test(id) ? id : null;
  } catch {
    return null;
  }
}

export function orderedListStart(marker: string) {
  if (/^[a-z]+$/.test(marker)) {
    let result = 0n;
    for (const character of marker) {
      result = result * 26n + BigInt(character.charCodeAt(0) - 96);
      if (result > 9223372036854775807n) return "";
    }
    return result.toString();
  }
  if (!/^M{0,3}(?:CM|CD|D?C{0,3})(?:XC|XL|L?X{0,3})(?:IX|IV|V?I{0,3})$/.test(marker)) return "";
  const digits: Record<string, number> = { I: 1, V: 5, X: 10, L: 50, C: 100, D: 500, M: 1000 };
  let sum = 0;
  let previous = 0;
  for (const letter of [...marker].reverse()) {
    const value = digits[letter];
    sum += value < previous ? -value : value;
    previous = value;
  }
  return sum ? String(sum) : "";
}

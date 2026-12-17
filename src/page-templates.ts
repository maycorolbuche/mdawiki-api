import { AccountError } from "./account-session";

const fields = {
  pathfinder_honor: ["area_code", "code", "icon", "level", "year", "origin_institution", "is_obsolete", "master"],
  adventurer_honor: ["area_code", "code", "icon", "origin_institution", "is_obsolete"],
  person: ["photo", "birth_date", "death_date", "positions"],
} as const;
const positionFields = ["title", "start_date", "end_date", "predecessor", "successor"];
const pathfinderAreas = ["HM", "CS", "EN", "AR", "AP", "HD", "AM", "AM-EB", "AA", "AD"];
const adventurerAreas = ["AM", "AC", "AE", "AR", "EN", "HD"];
type TemplateName = keyof typeof fields;

export function phpTrim(value: string) {
  return value.replace(/^[ \t\n\r\0\v]+|[ \t\n\r\0\v]+$/g, "");
}

function invalid(): never {
  throw new AccountError(422, "invalid_page_templates",
    "Confira os campos dos templates. Use apenas um template de cada tipo e datas no formato AAAA, AAAA-MM ou AAAA-MM-DD.");
}

function record(input: unknown): Record<string, unknown> {
  if (Array.isArray(input) && input.length === 0) return {};
  if (!input || typeof input !== "object" || Array.isArray(input)) invalid();
  return input as Record<string, unknown>;
}

function field(value: unknown, key: string) {
  value ??= "";
  if (typeof value !== "string" || [...value].length > 1000) invalid();
  const normalized = phpTrim(value);
  if (["icon", "photo"].includes(key) && /[<>"='{}|\[\]\x00-\x1f]/u.test(normalized)) invalid();
  if (normalized && key.endsWith("_date")) {
    const parts = /^(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?$/.exec(normalized);
    if (!parts) invalid();
    const [, year, month = "01", day = "01"] = parts;
    const date = new Date(`${year}-${month}-${day}T00:00:00Z`);
    if (year === "0000" || Number.isNaN(date.getTime()) || date.toISOString().slice(0, 10) !== `${year}-${month}-${day}`) invalid();
  }
  if (["year", "level"].includes(key) && normalized && !/^\d+$/.test(normalized)) invalid();
  return normalized;
}

function positions(value: unknown) {
  value ??= [];
  if (!Array.isArray(value) || value.length > 100) invalid();
  return value.map(entry => {
    const data = record(entry);
    if (Object.keys(data).some(key => !positionFields.includes(key))) invalid();
    const position = Object.fromEntries(positionFields.map(key => [key, field(data[key], key)]));
    if (!position.title) invalid();
    return position;
  }).sort((a, b) => {
    const left = a.start_date || a.end_date;
    const right = b.start_date || b.end_date;
    return left < right ? 1 : left > right ? -1 : 0;
  });
}

export function normalizeTemplates(value: unknown, stored = false) {
  if (!Array.isArray(value)) invalid();
  const templates = new Map<TemplateName, Record<string, unknown>>();
  for (const entry of value) {
    const item = record(entry);
    if (typeof item.template !== "string" || !Object.hasOwn(fields, item.template)) invalid();
    const type = item.template as TemplateName;
    if (templates.has(type)) invalid();
    const meta = { ...record(item.meta) };
    if (type === "person") {
      delete meta.display_name;
      delete meta.achievements;
    } else {
      delete meta.color_scheme;
    }
    const keys: readonly string[] = fields[type];
    if (Object.keys(meta).some(key => !keys.includes(key))) invalid();
    const normalized: Record<string, unknown> = {};
    for (const key of keys) {
      const value = meta[key];
      if (key === "positions") normalized[key] = positions(value);
      else if (key === "master" || key === "is_obsolete") {
        if (value != null && typeof value !== "boolean") invalid();
        normalized[key] = value ?? false;
      } else {
        normalized[key] = field((key === "code" || (type === "pathfinder_honor" && key === "year")) &&
          Number.isInteger(value) ? String(value) : value, key);
      }
    }
    if (!stored && type !== "person") {
      const area = normalized.area_code as string;
      const code = normalized.code as string;
      const areaInvalid = area && !(type === "adventurer_honor" ? adventurerAreas : pathfinderAreas).includes(area);
      const codeInvalid = code && !/^0*[1-9]\d{0,2}$/.test(code);
      if (type === "adventurer_honor" && (areaInvalid || codeInvalid)) {
        throw new AccountError(422, "invalid_adventurer_honor",
          "Se preenchida, informe uma área válida. Se preenchido, o código deve ser de 1 a 999.");
      }
      if (type === "pathfinder_honor" && (areaInvalid || codeInvalid ||
        (!normalized.master && !["", "1", "2", "3"].includes(normalized.level as string)) ||
        (normalized.year && !/^[1-9]\d{3}$/.test(normalized.year as string)))) {
        throw new AccountError(422, "invalid_pathfinder_honor",
          "Se preenchida, informe uma área válida. Se preenchidos, use código de 1 a 999, nível de 1 a 3 e ano de quatro dígitos.");
      }
    }
    if (typeof normalized.code === "string" && /^\d+$/.test(normalized.code)) {
      normalized.code = normalized.code.replace(/^0+/, "") || "0";
    }
    templates.set(type, normalized);
  }
  return (Object.keys(fields) as TemplateName[]).flatMap(template => {
    const meta = templates.get(template);
    return meta ? [{ template, meta }] : [];
  });
}

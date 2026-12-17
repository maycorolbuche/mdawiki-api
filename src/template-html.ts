import type { normalizeTemplates } from "./page-templates";

type Templates = ReturnType<typeof normalizeTemplates>;
type Image = (name: string, width: string, template?: boolean) => Promise<string>;
type Link = (name: string, label: string) => Promise<string>;

const healthScienceColors = ["#391868", "#FFF", "#6C3F92"];

const pathfinder: Record<string, string[]> = {
  HM: ["#1E90FF", "#FFF", "#00BFFF"], CS: healthScienceColors,
  EN: ["#DCDCDC", "#000", "#F8F8FF"], AR: ["#003300", "#FFF", "#006600"],
  AP: ["#B80000", "#FFF", "#FF0000"], HD: ["#D4652E", "#FFF", "#F17F1F"],
  AM: ["#101F5B", "#FFF", "#25408F"], "AM-EB": ["#468572", "#FFF", "#6EAF9C"],
  AA: ["#3C2415", "#FFF", "#754C29"], AD: ["#0e0e36", "#FFF", "#565885"],
};
const adventurer: Record<string, string[]> = {
  AM: ["#0050b2", "#FFF", "#2889FF", "Artes Manuais"],
  AC: [...healthScienceColors, "Atividades Comunitárias"],
  AE: ["#EDEDED", "#000", "#F8F8FF", "Atividades Espirituais"],
  AR: ["#B80000", "#FFF", "#FF0000", "Atividades Recreativas"],
  EN: ["#003300", "#FFF", "#006600", "Estudos da Natureza"],
  HD: ["#FEA500", "#FFF", "#FFB324", "Habilidades Domésticas"],
};
const months = ["janeiro", "fevereiro", "março", "abril", "maio", "junho",
  "julho", "agosto", "setembro", "outubro", "novembro", "dezembro"];

export function escapeHtml(value: string) {
  const entities: Record<string, string> = { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" };
  return value.replace(/[&<>"']/g, char => entities[char]);
}

function escapePerson(value: string) {
  return escapeHtml(value).replace(/[{}\[\]|=]/g, char => "&#" + char.charCodeAt(0) + ";");
}

function localDate(value: string) {
  const [year, month, day] = value.split("-");
  if (!month) return year;
  const name = months[Number(month) - 1];
  return day ? `${Number(day)} de ${name} de ${year}` : `${name[0].toUpperCase()}${name.slice(1)} de ${year}`;
}

async function person(meta: Record<string, unknown>, slug: string, image: Image, link: Link) {
  const values = meta as { birth_date: string; death_date: string; positions: Record<string, string>[] };
  let html = '<div class="biography border rounded p-2"><figure>' + await image(slug, "100%") + "</figure>";
  for (const [key, label, icon] of [
    ["birth_date", "Nascimento", '<i class="bi bi-star-fill"></i>'], ["death_date", "Morte", "†"],
  ] as const) {
    if (values[key]) {
      html += `<p class="text-center mb-2"><span aria-hidden="true">${icon}</span> <span class="visually-hidden">${label}: </span>${localDate(values[key])}</p>`;
    }
  }
  for (const position of values.positions) {
    const tokens: string[] = [];
    let offset = 0;
    for (const match of position.title.matchAll(/\[\[([^\[\]|]+)(?:\|([^\[\]]+))?\]\]/g)) {
      tokens.push(escapePerson(position.title.slice(offset, match.index)),
        await link(match[1].trim(), match[2] ?? match[1]));
      offset = match.index + match[0].length;
    }
    tokens.push(escapePerson(position.title.slice(offset)));
    html += '<dl class="row g-1 border-top pt-2 mb-2"><dt class="col-5">Cargo:</dt><dd class="col-7">' +
      tokens.join("") + "</dd>";
    const dates = [position.start_date, position.end_date].filter(Boolean).map(localDate);
    if (dates.length > 0) html += '<dt class="col-5">Mandato:</dt><dd class="col-7">' +
      dates.join(" a ") + (position.start_date && !position.end_date ? " – atual" : "") + "</dd>";
    for (const [key, label] of [["predecessor", "Antecessor"], ["successor", "Sucessor"]]) {
      if (position[key]) html += `<dt class="col-5">${label}:</dt><dd class="col-7">${await link(position[key], position[key])}</dd>`;
    }
    html += "</dl>";
  }
  return html + "</div>";
}

async function honor(type: string, meta: Record<string, unknown>, image: Image, link: Link) {
  const junior = type === "adventurer_honor";
  const values = meta as {
    is_obsolete: boolean; area_code: string; code: string; level: string; year: string;
    origin_institution: string; icon: string; master: boolean;
  };
  let html = "";
  if (values.is_obsolete) {
    const division = await link("Divisão-Sul-Americana", "Divisão Sul-Americana");
    html = '<table border="0" cellpadding="1" cellspacing="1" style="width: 100%;border:0">' +
      '<tr><td style="padding:5px;text-align:center;background:#A90101;color:#FFF;font-weight:bold;">Especialidade Descontinuada</td></tr>' +
      '<tr class="backg2"><td><i><b>Nota:</b> Esta especialidade não faz mais parte do manual de especialidades da ' +
      division + ', pois foi revisada como obsoleta, ou foi substituída, ou não está dentro da realidade dos ' +
      (junior ? "aventureiros" : "desbravadores") + ' de nossa divisão.</i></td></tr></table>';
  }
  if (!values.area_code) return html;
  const master = !junior && values.master;
  const area = master ? "ME" : values.area_code;
  const [header, foreground, background, description = ""] =
    (junior ? adventurer : pathfinder)[values.area_code] ?? ["", "", ""];
  const code = /^\d+$/.test(values.code) ? values.code.padStart(3, "0") : values.code;
  const labels = ["Área", "Código"];
  const data = [junior ? area + " - " + description : area, code];
  if (!junior && !master) { labels.push("Nível"); data.push(values.level); }
  if (!junior) { labels.push("Ano"); data.push(values.year); }
  labels.push("Instituição de Origem"); data.push(values.origin_institution);
  const cells = (items: string[]) => items.map(value => "<td>" + escapeHtml(value || "-") + "</td>").join("");
  const klass = junior ? "templ_especialidade_avt" : "templ_especialidade_dbv";
  const side = "padding-left:5px;padding-right:5px;";
  html += `<no_text><div style="overflow:auto"><table width="100%" class="${klass}"><tr style="background:${header};color:${foreground};font-weight:bold;">` +
    `<td rowspan="2" width="50" style="background:${background};${side}">${await image(junior ? "Emblema A1" : "Emblema D1", "95", true)}</td>` + cells(labels);
  if (values.icon) html += `<td rowspan="2" width="50" style="${side}">${await image(values.icon, master ? "115" : "100")}</td>`;
  return html + `</tr><tr style="background:${background};color:${foreground};">` + cells(data) +
    '</tr></table></div><template class="mda-code">' + escapeHtml(area + "-" + (code || "-")) + "</template></no_text>";
}

export async function renderTemplates(templates: Templates, slug: string, image: Image, link: Link) {
  let html = "";
  for (const item of templates) {
    html += item.template === "person" ? await person(item.meta, slug, image, link)
      : await honor(item.template, item.meta, image, link);
  }
  return html;
}

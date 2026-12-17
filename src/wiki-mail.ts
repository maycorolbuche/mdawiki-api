import { decodeHTML } from "entities";
import { AccountError } from "./account-session";
import type { MailOutbox } from "./mail-runtime";
import { emailAddresses, type Mail } from "./smtp";
import { escapeHtml } from "./template-html";

export interface MailEnv {
  MAIL_OUTBOX?: DurableObjectNamespace<MailOutbox>;
  MAIL_ADMIN_TO?: string;
  MAIL_USER_COPY_TO?: string;
}
type Actor = Record<string, unknown>;

export function wikiMail(env: MailEnv, frontend: string) {
  const base = frontend.replace(/\/+$/, "");
  const transport = env.MAIL_OUTBOX?.getByName("mdawiki-mail");
  const button = (url: string, label: string) =>
    '<p><a style="display:inline-block;background:#164a77;color:#fff;padding:10px 18px;border-radius:6px" href="' +
    escapeHtml(url) + '">' + escapeHtml(label) + "</a></p>";
  const layout = (subject: string, content: string) =>
    '<!doctype html><html lang="pt-BR"><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">' +
    '<body style="margin:0;background:#eff3f7;color:#23354b;font:16px Arial,sans-serif">' +
    '<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr><td align="center" style="padding:20px 10px">' +
    '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:620px;background:white;border-radius:12px">' +
    '<tr><td style="padding:24px;border-bottom:3px solid #164a77"><a href="' + escapeHtml(base) + '">' +
    '<img src="cid:mdawiki-logo" alt="MDAWiki" width="160" style="max-width:100%;height:auto;border:0"></a></td></tr>' +
    '<tr><td style="padding:24px;line-height:1.55;overflow-wrap:anywhere"><h1 style="font-size:24px;margin:0 0 16px">' +
    escapeHtml(subject) + "</h1>" + content + "</td></tr>" +
    '<tr><td style="padding:16px 24px;background:#f4f7fa;font-size:13px;color:#496078">Mensagem automática · MDAWiki</td></tr>' +
    "</table></td></tr></table></body></html>";
  function message(to: string[], subject: string, content: string, plain?: string): Mail {
    return { to, subject, html: layout(subject, content), plain: plain ??
      decodeHTML(content.replace(/<\/(?:p|td)>|<br\s*\/?>/gi, "\n").replace(/<[^>]*>/g, "")) };
  }
  async function optional(mail: Mail) {
    if (!transport) return;
    try { await transport.send(mail); } catch {
      try { await transport.enqueue(mail); } catch { console.error("MDAWiki: falha ao enfileirar e-mail opcional."); }
    }
  }

  return {
    async security(recipient: string, subject: string, text: string, code?: string, url?: string) {
      const content = "<p>" + escapeHtml(text) + "</p>" +
        (code ? '<p style="font-size:22px;font-weight:bold">' + escapeHtml(code) + "</p>" : "") +
        (url ? button(url, "Continuar no MDAWiki") : "");
      if (!transport) throw new AccountError(503, "mail_not_configured", "O envio de e-mail ainda não foi configurado na API.");
      try {
        await transport.send(message([recipient], subject, content, [text, code, url].filter(Boolean).join("\n\n")));
      } catch {
        throw new AccountError(503, "mail_delivery_failed", "Não foi possível enviar o e-mail. Tente novamente.");
      }
      const copies = emailAddresses(env.MAIL_USER_COPY_TO ?? "").filter(value => value.toLowerCase() !== recipient.toLowerCase());
      if (copies.length) await optional({
        ...message([], subject, "<p>" + escapeHtml(text) + "</p>" +
          (code ? "<p>[Código ocultado]</p>" : "") + (url ? "<p>[Link de acesso ocultado]</p>" : "")),
        bcc: copies, originalTo: recipient,
      });
    },
    async event(type: string, action: string, title: string, actor: Actor,
      details: Record<string, unknown>, path?: string) {
      const recipients = emailAddresses(env.MAIL_ADMIN_TO ?? "");
      if (!recipients.length) return;
      const subject = "[" + type + "][" + action + "] " + title.replace(/[\x00-\x1f\x7f]+/g, " ").trim();
      const context = { Responsável: actor.NOME ?? actor.EMAIL ?? "", "Data e hora":
        new Intl.DateTimeFormat("pt-BR", { timeZone: "America/Sao_Paulo", dateStyle: "short", timeStyle: "medium" }).format(new Date()), ...details };
      const text = Object.entries(context).filter(([, value]) => value !== null && value !== "")
        .map(([label, value]) => "<p><strong>" + escapeHtml(label) + "</strong><br>" +
          escapeHtml(String(value)).replace(/\r?\n/g, "<br>\n") + "</p>").join("");
      await optional(message(recipients, subject, text + (path ? button(base + path, "Abrir página") : "")));
    },
    async commentReply(recipient: string, article: string, author: string, body: string, path: string) {
      const characters = [...body];
      const excerpt = characters.length <= 300 ? body : characters.slice(0, 299).join("") + "…";
      const content = "<p>" + escapeHtml(author + " respondeu ao seu comentário em " + article + ".") +
        "</p><blockquote>" + escapeHtml(excerpt).replace(/\r?\n/g, "<br>\n") + "</blockquote>" +
        button(base + path, "Ver resposta na MDAWiki");
      await optional(message([recipient], "Você recebeu uma resposta na MDAWiki", content));
    },
  };
}

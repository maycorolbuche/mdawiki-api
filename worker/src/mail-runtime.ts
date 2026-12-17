import { DurableObject } from "cloudflare:workers";
import { connect } from "cloudflare:sockets";
import { Buffer } from "node:buffer";
import { sendSmtp, type Mail, type SmtpConfig } from "./smtp";
import logo from "../../resources/mail-logo.png";

interface QueuedMail { mail: Mail; attempts: number; next: number }

export class MailOutbox extends DurableObject<SmtpConfig> {
  async send(mail: Mail) {
    return sendSmtp(this.env, mail, (hostname, port, secureTransport) =>
      connect({ hostname, port }, { secureTransport, allowHalfOpen: false }), Buffer.from(logo).toString("base64"));
  }

  async enqueue(mail: Mail) {
    await this.ctx.storage.transaction(async storage => {
      const next = Date.now() + 300_000;
      await storage.put("mail:" + crypto.randomUUID(), { mail, attempts: 1, next });
      const existing = await storage.getAlarm();
      if (existing === null || next < existing) await storage.setAlarm(next);
    });
  }

  async alarm() {
    const pending = await this.ctx.storage.list<QueuedMail>({ prefix: "mail:" });
    for (const [id, entry] of pending) {
      if (entry.next > Date.now()) continue;
      try {
        await this.send(entry.mail);
        await this.ctx.storage.delete(id);
      } catch {
        if (entry.attempts >= 9) await this.ctx.storage.delete(id);
        else await this.ctx.storage.put(id, { ...entry, attempts: entry.attempts + 1, next: Date.now() + 300_000 });
      }
    }
    await this.ctx.storage.transaction(async storage => {
      const remaining = await storage.list<QueuedMail>({ prefix: "mail:" });
      let next = Infinity;
      for (const entry of remaining.values()) next = Math.min(entry.next, next);
      if (Number.isFinite(next)) await storage.setAlarm(Math.max(Date.now() + 1, next));
    });
  }
}

import { DurableObject } from "cloudflare:workers";

export interface SessionState {
  csrf: string;
  userId?: number;
  fingerprint?: string;
  expires?: number;
  emailChange?: EmailChange;
  visitTimes?: Record<string, { marker: string; sentAt: number }>;
}
export interface EmailChange {
  userId: number;
  oldEmail: string;
  newEmail: string;
  fingerprint: string;
  codeHash: string;
  sentAt: number;
}
const lifetime = 30 * 86400;

// One object owns an opaque session ID or one rate-limit key.
export class AuthState extends DurableObject {
  async open(): Promise<SessionState | null> {
    return await this.ctx.storage.get<SessionState>("session") ?? null;
  }

  async create(session: SessionState) {
    await this.ctx.storage.transaction(async storage => {
      if (await storage.get("session")) throw new Error("Session already exists");
      await storage.put("session", session);
      await storage.setAlarm(Date.now() + lifetime * 1000);
    });
  }

  async consume(): Promise<boolean> {
    return this.ctx.storage.delete("session");
  }

  async beginEmailChange(change: EmailChange): Promise<boolean> {
    return this.ctx.storage.transaction(async storage => {
      const session = await storage.get<SessionState>("session");
      if (!session || session.userId !== change.userId || session.fingerprint !== change.fingerprint ||
          (session.emailChange && session.emailChange.sentAt > change.sentAt - 60)) return false;
      await storage.put("session", { ...session, emailChange: change });
      return true;
    });
  }

  async forgetEmailChange(codeHash: string) {
    await this.ctx.storage.transaction(async storage => {
      const session = await storage.get<SessionState>("session");
      if (session?.emailChange?.codeHash !== codeHash) return;
      delete session.emailChange;
      await storage.put("session", session);
    });
  }

  async reserveVisit(page: string, marker: string, sentAt: number) {
    return this.ctx.storage.transaction(async storage => {
      const session = await storage.get<SessionState>("session");
      if (!session) return false;
      const visits = Object.fromEntries(Object.entries(session.visitTimes ?? {})
        .filter(([, entry]) => entry.sentAt > sentAt - 30));
      if (Object.hasOwn(visits, page)) return false;
      visits[page] = { marker, sentAt };
      await storage.put("session", { ...session, visitTimes: visits });
      return true;
    });
  }

  async releaseVisit(page: string, marker: string) {
    await this.ctx.storage.transaction(async storage => {
      const session = await storage.get<SessionState>("session");
      if (session?.visitTimes?.[page]?.marker !== marker) return;
      delete session.visitTimes[page];
      await storage.put("session", session);
    });
  }

  async acquireMediaLease(owner: string) {
    return this.ctx.storage.transaction(async storage => {
      const current = await storage.get<{ owner: string; until: number }>("mediaLease");
      if (current && current.until > Date.now()) return false;
      const until = Date.now() + 900_000;
      await storage.put("mediaLease", { owner, until });
      await storage.setAlarm(until);
      return true;
    });
  }

  async releaseMediaLease(owner: string) {
    await this.ctx.storage.transaction(async storage => {
      const current = await storage.get<{ owner: string; until: number }>("mediaLease");
      if (current?.owner === owner) {
        await storage.delete("mediaLease");
        await storage.deleteAlarm();
      }
    });
  }

  async attempt(maximum: number, window = 900): Promise<boolean> {
    return this.ctx.storage.transaction(async storage => {
      const now = Math.floor(Date.now() / 1000);
      const attempts = (await storage.get<number[]>("attempts") ?? []).filter(time => time > now - window);
      if (attempts.length >= maximum) return false;
      attempts.push(now);
      await storage.put("attempts", attempts);
      await storage.setAlarm((now + window) * 1000);
      return true;
    });
  }

  async alarm() {
    await this.ctx.storage.transaction(async storage => {
      const lease = await storage.get<{ until: number }>("mediaLease");
      if (lease && lease.until > Date.now()) {
        await storage.setAlarm(lease.until);
      } else await storage.delete(["mediaLease", "session", "attempts"]);
    });
  }
}

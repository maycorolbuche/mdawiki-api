import { DurableObject } from "cloudflare:workers";

export interface SessionState {
  csrf: string;
  userId?: number;
  fingerprint?: string;
  expires?: number;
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

  async attempt(maximum: number): Promise<boolean> {
    return this.ctx.storage.transaction(async storage => {
      const now = Math.floor(Date.now() / 1000);
      const attempts = (await storage.get<number[]>("attempts") ?? []).filter(time => time > now - 900);
      if (attempts.length >= maximum) return false;
      attempts.push(now);
      await storage.put("attempts", attempts);
      await storage.setAlarm((now + 900) * 1000);
      return true;
    });
  }

  async alarm() {
    await this.ctx.storage.deleteAll();
  }
}

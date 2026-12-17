import { createHash, createHmac, pbkdf2, timingSafeEqual } from "node:crypto";
import { promisify } from "node:util";
import { Buffer } from "node:buffer";

const derive = promisify(pbkdf2);

export function equal(left: string, right: string) {
  const a = Buffer.from(left);
  const b = Buffer.from(right);
  return a.length === b.length && timingSafeEqual(a, b);
}

export function passwordFingerprint(hash: string) {
  return createHash("sha256").update(hash).digest("hex");
}

export async function passwordHash(password: string, userId: number, key: string, salt?: string) {
  const seed = createHmac("sha256", key).update(salt === undefined ? String(userId) : userId + ":" + salt).digest("hex");
  const hash = (await derive(password, seed, 600_000, salt === undefined ? 16 : 32, "sha256")).toString("hex");
  return salt === undefined ? "p2$" + hash.slice(0, 29) : "p3$" + salt + "$" + hash;
}

export async function verifyPassword(password: string, userId: number, key: string, stored: string) {
  if (stored.startsWith("p3$")) {
    const match = /^p3\$([a-f0-9]{32})\$[a-f0-9]{64}$/.exec(stored);
    return !!match && equal(stored, await passwordHash(password, userId, key, match[1]));
  }
  if (stored.startsWith("p2$")) return equal(stored, await passwordHash(password, userId, key));
  return equal(stored, createHash("md5").update(password).digest("hex"));
}

import { AccountError } from "./account-session";
import type { AuthState } from "./auth-state";

export async function withMediaWriteLock<T>(namespace: DurableObjectNamespace<AuthState>, work: () => Promise<T>) {
  const lock = namespace.getByName("mdawiki-media-writes");
  const token = crypto.randomUUID();
  let acquired = false;
  for (let attempt = 0; attempt < 25; attempt++) {
    if (await lock.acquireMediaLease(token)) {
      acquired = true;
      break;
    }
    await new Promise(resolve => setTimeout(resolve, 200));
  }
  if (!acquired) throw new AccountError(503, "media_busy", "Tente salvar novamente em alguns instantes.");
  try { return await work(); }
  finally {
    try { await lock.releaseMediaLease(token); }
    catch { console.error("MDAWiki: falha ao liberar bloqueio de mídia."); }
  }
}

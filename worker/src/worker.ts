import { handle, type Env } from "./index";
import { withDatabase } from "./database";

export { AuthState } from "./auth-state";
export { MailOutbox } from "./mail-runtime";

export default {
  fetch(request, env) { return handle(request, env); },

  async scheduled(controller, env) {
    if (!env.HYPERDRIVE) throw new Error("HYPERDRIVE is required for visit maintenance");
    const cutoff = Math.floor(controller.scheduledTime / 1000) - 31 * 86400;
    await withDatabase(env.HYPERDRIVE, db => db.query("DELETE FROM page_visits WHERE visited_at < ? LIMIT 10000", [cutoff]));
  },
} satisfies ExportedHandler<Env>;

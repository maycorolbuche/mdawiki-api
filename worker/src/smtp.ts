import { Buffer } from "node:buffer";
import { randomBytes } from "node:crypto";

export interface Mail {
  to: string[];
  subject: string;
  plain: string;
  html?: string;
  bcc?: string[];
  originalTo?: string;
}
export interface SmtpConfig {
  SMTP_HOST?: string;
  SMTP_PORT?: string;
  SMTP_SECURE?: string;
  SMTP_FROM?: string;
  SMTP_USERNAME?: string;
  SMTP_PASSWORD?: string;
}

interface SmtpSocket {
  readable: ReadableStream<Uint8Array>;
  writable: WritableStream<Uint8Array>;
  startTls(): SmtpSocket;
  close(): Promise<void>;
}
type Dial = (hostname: string, port: number, security: "on" | "starttls" | "off") => SmtpSocket;

export class SmtpError extends Error {
  constructor(readonly code: string, readonly smtpCode?: number) { super(code); }
}

export function emailAddresses(value: string) {
  const addresses = new Map<string, string>();
  for (const address of value.split(/[;,]/).map(part => part.trim())) {
    if (/^[A-Za-z0-9.!#$%&'*+\/=?^_`{|}~-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+$/.test(address) &&
      address.length <= 254 && !address.includes("..")) addresses.set(address.toLowerCase(), address);
  }
  return [...addresses.values()];
}

const base64 = (text: string) => Buffer.from(text).toString("base64");
function encodedHeader(text: string) {
  const words: string[] = [];
  let word = "";
  for (const character of text.replace(/[\x00-\x1f\x7f]/g, " ")) {
    if (Buffer.byteLength(word + character) > 42) {
      words.push("=?UTF-8?B?" + base64(word) + "?=");
      word = "";
    }
    word += character;
  }
  if (word) words.push("=?UTF-8?B?" + base64(word) + "?=");
  return words.join("\r\n ");
}
const wrapBase64 = (encoded: string) => encoded.match(/.{1,76}/g)?.join("\r\n") ?? "";
const mimeBody = (mime: string, body: string) =>
  "Content-Type: " + mime + "; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" + wrapBase64(base64(body));

export function mailData(from: string, mail: Mail, logo?: string) {
  const boundary = "mda-alt-" + randomBytes(12).toString("hex");
  const related = "mda-related-" + randomBytes(12).toString("hex");
  const headers = [
    "From: MDAWiki <" + from + ">",
    "To: " + (mail.to.map(value => "<" + value + ">").join(",\r\n ") || "undisclosed-recipients:;"),
    "Date: " + new Date().toUTCString(),
    "Message-ID: <" + randomBytes(16).toString("hex") + "@" + from.split("@")[1] + ">",
    "Subject: " + encodedHeader(mail.subject),
    "MIME-Version: 1.0",
  ];
  const originalTo = emailAddresses(mail.originalTo ?? "");
  if (originalTo.length === 1) headers.push("X-Original-To: " + originalTo[0]);
  const plain = mimeBody("text/plain", mail.plain);
  if (!mail.html) return headers.join("\r\n") + "\r\n" + plain;
  const html = mimeBody("text/html", mail.html);
  const attachment = logo ? [
    `Content-Type: multipart/related; boundary="${related}"`, "",
    "--" + related, html, "--" + related,
    "Content-Type: image/png", "Content-Transfer-Encoding: base64",
    "Content-ID: <mdawiki-logo>", "Content-Disposition: inline; filename=\"logo.png\"", "",
    wrapBase64(logo), "--" + related + "--",
  ].join("\r\n") : html;
  return [...headers, `Content-Type: multipart/alternative; boundary="${boundary}"`, "",
    "--" + boundary, plain, "--" + boundary, attachment, "--" + boundary + "--"].join("\r\n");
}

function channel(socket: SmtpSocket) {
  const reader = socket.readable.getReader();
  const writer = socket.writable.getWriter();
  const decoder = new TextDecoder();
  let pending = "";
  async function line() {
    while (!pending.includes("\r\n")) {
      const chunk = await reader.read();
      if (chunk.done) throw new SmtpError("smtp_connection_failed");
      pending += decoder.decode(chunk.value, { stream: true });
      if (pending.length > 65536) throw new SmtpError("smtp_invalid_reply");
    }
    const end = pending.indexOf("\r\n");
    const value = pending.slice(0, end);
    pending = pending.slice(end + 2);
    return value;
  }
  async function receive(expected: number[], failure: string) {
    let code: number | undefined;
    for (let count = 0; count < 100; count++) {
      const match = /^(\d{3})([ -])/.exec(await line());
      if (!match || (code !== undefined && code !== Number(match[1]))) throw new SmtpError("smtp_invalid_reply");
      code = Number(match[1]);
      if (match[2] === " ") {
        if (!expected.includes(code)) throw new SmtpError(failure, code);
        return;
      }
    }
    throw new SmtpError("smtp_invalid_reply");
  }
  return {
    receive,
    async send(value: string) { await writer.write(new TextEncoder().encode(value + "\r\n")); },
    async command(value: string, expected: number[], failure = "smtp_delivery_failed") {
      await writer.write(new TextEncoder().encode(value + "\r\n"));
      await receive(expected, failure);
    },
    release() { reader.releaseLock(); writer.releaseLock(); },
  };
}

export async function sendSmtp(env: SmtpConfig, mail: Mail, dial: Dial, logo?: string) {
  const host = env.SMTP_HOST?.trim() ?? "";
  const from = emailAddresses(env.SMTP_FROM ?? "");
  const to = emailAddresses(mail.to.join(","));
  const bcc = emailAddresses((mail.bcc ?? []).join(","));
  const recipients = emailAddresses([...to, ...bcc].join(","));
  const secure = env.SMTP_SECURE ?? "tls";
  const port = Number(env.SMTP_PORT ?? (secure === "ssl" ? 465 : 587));
  if (!host || from.length !== 1 || !recipients.length || !Number.isInteger(port) ||
      port < 1 || port > 65535 || !["ssl", "tls", "none"].includes(secure)) {
    throw new SmtpError("mail_not_configured");
  }
  if (secure === "none" && env.SMTP_USERNAME) throw new SmtpError("mail_configuration_failed");

  let socket = dial(host, port, secure === "ssl" ? "on" : secure === "tls" ? "starttls" : "off");
  let wire = channel(socket);
  const timeout = setTimeout(() => { void socket.close().catch(() => {}); }, 15_000);
  try {
    await wire.receive([220], "smtp_connection_failed");
    await wire.command("EHLO " + from[0].split("@")[1], [250], "smtp_connection_failed");
    if (secure === "tls") {
      await wire.command("STARTTLS", [220], "smtp_connection_failed");
      wire.release();
      socket = socket.startTls();
      wire = channel(socket);
      await wire.command("EHLO " + from[0].split("@")[1], [250], "smtp_connection_failed");
    }
    if (env.SMTP_USERNAME) {
      await wire.command("AUTH LOGIN", [334], "smtp_authentication_failed");
      await wire.command(base64(env.SMTP_USERNAME), [334], "smtp_authentication_failed");
      await wire.command(base64(env.SMTP_PASSWORD ?? ""), [235], "smtp_authentication_failed");
    }
    await wire.command("MAIL FROM:<" + from[0] + ">", [250], "smtp_message_rejected");
    for (const address of recipients) {
      await wire.command("RCPT TO:<" + address + ">", [250, 251], "smtp_recipient_rejected");
    }
    await wire.command("DATA", [354], "smtp_message_rejected");
    const data = mailData(from[0], { ...mail, to }, logo).replace(/^\./gm, "..");
    await wire.send(data + "\r\n.");
    await wire.receive([250], "smtp_message_rejected");
    await wire.send("QUIT").catch(() => {});
  } finally {
    clearTimeout(timeout);
    // Cleanup also runs when startTls throws after the previous reader was released.
    try { wire.release(); } catch { /* Already released. */ }
    await socket.close().catch(() => {});
  }
}

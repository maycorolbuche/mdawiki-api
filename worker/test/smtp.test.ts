import assert from "node:assert/strict";
import { test } from "node:test";
import { mailData, sendSmtp } from "../src/smtp";

test("mail constructs UTF-8 multipart content and keeps BCC out of headers", () => {
  const raw = mailData("site@example.test", { to: [], bcc: ["admin@example.test"],
    originalTo: "recipient@example.test", subject: "Prévia", plain: "Corpo", html: "<b>Corpo</b>" }, "aGVsbG8=");
  assert.match(raw, /To: undisclosed-recipients:;/);
  assert.match(raw, /Subject: =\?UTF-8\?B\?/);
  assert.match(raw, /X-Original-To: recipient@example.test/);
  assert.match(raw, /Content-ID: <mdawiki-logo>/);
  assert.doesNotMatch(raw, /admin@example\.test/);
});

test("SMTP upgrades transport before issuing credentials and delivers a multipart message", async () => {
  const commands: string[] = [];
  const connection = (encrypted: boolean): ReturnType<Parameters<typeof sendSmtp>[2]> => {
    const encoder = new TextEncoder();
    let server: ReadableStreamDefaultController<Uint8Array>;
    const send = (value: string) => server.enqueue(encoder.encode(value + "\r\n"));
    return {
      readable: new ReadableStream({ start(controller) { server = controller; if (!encrypted) send("220 ready"); } }),
      writable: new WritableStream({ write(chunk) {
        const command = new TextDecoder().decode(chunk).trimEnd();
        commands.push(command);
        if (command.startsWith("EHLO")) send("250-server\r\n250 STARTTLS");
        else if (command === "STARTTLS") send("220 upgrade");
        else if (command === "AUTH LOGIN" || command === "dXNlcg==") { assert.ok(encrypted); send("334 encoded"); }
        else if (command === "cGFzcw==") { assert.ok(encrypted); send("235 authenticated"); }
        else if (command === "DATA") send("354 go");
        else if (command !== "QUIT") send("250 accepted");
      } }),
      startTls() { commands.push("upgraded"); return connection(true); },
      async close() {},
    };
  };
  await sendSmtp({ SMTP_HOST: "mail.example.test", SMTP_FROM: "sender@example.test",
    SMTP_USERNAME: "user", SMTP_PASSWORD: "pass" },
  { to: ["recipient@example.test"], bcc: ["copy@example.test"], subject: "Teste", plain: "Corpo" },
  () => connection(false));
  assert.deepEqual(commands.slice(0, 7), ["EHLO example.test", "STARTTLS", "upgraded", "EHLO example.test",
    "AUTH LOGIN", "dXNlcg==", "cGFzcw=="]);
  assert.ok(commands.includes("RCPT TO:<copy@example.test>"));
  assert.equal(commands.at(-1), "QUIT");
});

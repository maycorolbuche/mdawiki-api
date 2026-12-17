"""Real PHP HTTP/session/SMTP integration against the isolated CI MySQL database."""
import base64
import email
from email import policy
import http.cookiejar
import json
import os
import re
from pathlib import Path
import socketserver
import subprocess
import tempfile
import threading
import time
import urllib.error
import urllib.request

messages = []

class SMTP(socketserver.StreamRequestHandler):
    def handle(self):
        self.wfile.write(b"220 local.test ESMTP\r\n")
        while line := self.rfile.readline():
            command = line.split(b" ", 1)[0].strip().upper()
            if command in (b"EHLO", b"HELO"):
                self.wfile.write(b"250-local.test\r\n250 8BITMIME\r\n")
            elif command == b"DATA":
                self.wfile.write(b"354 End with dot\r\n")
                body = []
                while (part := self.rfile.readline()) not in (b".\r\n", b""):
                    body.append(part)
                messages.append(b"".join(body).decode("utf-8", "replace"))
                self.wfile.write(b"250 Queued\r\n")
            elif command == b"QUIT":
                self.wfile.write(b"221 Bye\r\n")
                return
            else:
                self.wfile.write(b"250 OK\r\n")

smtp = socketserver.ThreadingTCPServer(("127.0.0.1", 0), SMTP)
threading.Thread(target=smtp.serve_forever, daemon=True).start()
cookies = http.cookiejar.CookieJar()
client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cookies))
origin = "https://site.mda.wiki.br"
base = "http://127.0.0.1:8089"

def request(path, method="GET", data=None, token="", request_origin=origin):
    headers = {"Origin": request_origin, "Accept": "application/json"}
    if data is not None:
        headers.update({"Content-Type": "application/json", "X-CSRF-Token": token})
    req = urllib.request.Request(base + path, data=None if data is None else json.dumps(data).encode(), headers=headers, method=method)
    try:
        response = client.open(req, timeout=15)
    except urllib.error.HTTPError as error:
        response = error
    body = response.read()
    return response.status, response.headers, json.loads(body) if body and "application/json" in response.headers.get("Content-Type", "") else body

with tempfile.TemporaryDirectory(prefix="mdawiki-http-") as storage:
    env = dict(os.environ, APP_KEY="test-key-" * 8, ALLOWED_ORIGINS=origin, FRONTEND_URL=origin,
               DB_HOST="127.0.0.1", DB_PORT="3306", DB_DATABASE="mdawiki_test", DB_USERNAME="root", DB_PASSWORD="test",
               SESSION_SECURE="false", STORAGE_DIR=storage, MEDIA_ROOT=storage + "/media", MEDIA_PUBLIC_URL=base + "/media",
               SMTP_HOST="127.0.0.1", SMTP_PORT=str(smtp.server_address[1]), SMTP_SECURE="none", SMTP_USERNAME="", SMTP_PASSWORD="", SMTP_FROM="ci@example.test")
    with open(storage + "/server.log", "wb") as log:
        server = subprocess.Popen(["php", "-d", "display_errors=1", "-S", "127.0.0.1:8089", "-t", "public", "public/router.php"], env=env, stdout=log, stderr=log)
        try:
            for _ in range(50):
                try:
                    if request("/health")[0] == 200:
                        break
                except OSError:
                    time.sleep(.1)
            assert request("/health")[2]["database"] == "not_checked"
            assert request("/v1/pages", "OPTIONS")[0] == 204
            for path in ("/v1/auth/session", "/v1/pages", "/v1/search?q=teste"):
                status, headers, error = request(path)
                assert status == 503 and error["error"]["code"] == "database_schema_mismatch", error
                assert headers["Access-Control-Allow-Origin"] == origin

            subprocess.run(["php", "-r", """
                $db = new PDO('mysql:host=127.0.0.1;dbname=mdawiki_test;charset=utf8mb4', 'root', 'test');
                foreach (['001_database.sql', '002_drop_pages_legacy_identifier.sql', '005_rename_page_media_to_page_images.sql', '018_user_club_type.sql'] as $file) {
                    $db->exec(file_get_contents('migrations/' . $file));
                }
                $plus = file_get_contents('migrations/017_plus.sql');
                $db->exec($plus);
                $db->exec($plus);
                foreach (['plus_periods', 'plus_orders', 'plus_plans'] as $table) {
                    $db->exec('DROP TABLE ' . $table);
                }
                $db->exec($plus);
                $db->exec('DROP TABLE user_password_resets');
                $migration = file_get_contents('migrations/016_user_password_resets.sql');
                $db->exec($migration);
                $db->exec($migration);
                $db->prepare("INSERT INTO users (email, name, password_hash, is_active, role, public_id)
                    VALUES (?, ?, ?, 1, 'admin', ?)")->execute(['admin@example.test', 'Admin', md5('old-password'), str_repeat('a', 32)]);
                $db->exec("INSERT INTO pages (identifier, slug, title, kind, source, is_searchable)
                    VALUES ('privada', 'Privada', 'Privada', 'article', 'Artigo privado', 0)");
            """], check=True, env=env)
            status, headers, data = request("/v1/auth/session")
            assert status == 200 and data["data"]["user"] is None
            assert "httponly" in headers["Set-Cookie"].lower()
            assert headers["Access-Control-Allow-Origin"] == origin
            assert headers["Access-Control-Allow-Credentials"] == "true"
            old_cookie = list(cookies)[0].value
            csrf = data["data"]["csrf_token"]
            status, headers, data = request("/v1/auth/login", "POST", {"email": "admin@example.test", "password": "old-password"}, csrf)
            assert status == 200, data
            assert data["data"]["plus"] == {"active": True, "expires_at": None, "refresh_after_seconds": None}
            assert headers["Cache-Control"] == "private, no-store"
            assert list(cookies)[0].value != old_cookie, "Session fixation prevention"
            csrf = data["data"]["csrf_token"]
            assert request("/v1/profile")[2]["data"]["EMAIL"] == "admin@example.test"
            for forbidden_name in ("<b>Admin</b>", "Admin ✅", "Admin 🇧🇷", "Admin 1️⃣", "Admin \ue900", "Admin\u202e"):
                status, _, error = request("/v1/profile", "PUT", {"APELIDO": forbidden_name}, csrf)
                assert status == 422 and error["error"]["code"] == "invalid_display_name", error
            for display_name in ("   ", ""):
                status, _, error = request("/v1/profile", "PUT", {"APELIDO": display_name}, csrf)
                assert status == 422 and error["error"]["code"] == "invalid_display_name", error
            status, _, profile = request("/v1/profile", "PUT", {"APELIDO": "  João R.  "}, csrf)
            assert status == 200 and profile["data"]["APELIDO"] == "João R.", profile
            for club_type in ("pathfinders", "adventurers"):
                status, _, profile = request("/v1/profile", "PUT", {"TIPO_CLUBE": club_type}, csrf)
                assert status == 200 and profile["data"]["TIPO_CLUBE"] == club_type, profile
                public = request("/v1/public-users/" + "a" * 32)[2]["data"]
                assert public["club_type"] == club_type and public["plus_active"] is True, public
            assert request("/v1/profile", "PUT", {"TIPO_CLUBE": "invalid"}, csrf)[0] == 422
            assert request("/v1/profile", "PUT", {"TIPO_CLUBE": ""}, csrf)[2]["data"]["TIPO_CLUBE"] is None
            subprocess.run(["php", "-r", """
                $db = new PDO('mysql:host=127.0.0.1;dbname=mdawiki_test;charset=utf8mb4', 'root', 'test');
                $docs = file_get_contents('docs/plus.md');
                preg_match('/' . str_repeat(chr(96), 3) . 'sql\\R(.*?)' . str_repeat(chr(96), 3) . '/s', $docs, $blocks);
                $sql = str_replace('SET @plus_user_id = 123;', 'SET @plus_user_id = 1;', $blocks[1]);
                $grant = static function (string $sql) use ($db): void {
                    $query = $db->query($sql);
                    while ($query->nextRowset()) {}
                };
                $grant($sql);
                $grant(str_replace('plus-3m', 'plus-12m', $sql));
                $periods = $db->query('SELECT starts_at, ends_at FROM plus_periods ORDER BY starts_at')->fetchAll(PDO::FETCH_ASSOC);
                if (count($periods) !== 2 || $periods[0]['ends_at'] !== $periods[1]['starts_at']) exit(1);
            """], check=True, env=env)
            assert request("/v1/auth/session")[2]["data"]["plus"]["active"] is True
            assert request("/v1/public-users/" + "a" * 32)[2]["data"]["plus_active"] is True
            assert request("/v1/profile", "PUT", {"NOME": "Denied"}, "bad")[0] == 403
            assert request("/v1/profile", request_origin="https://evil.test")[0] == 403
            assert request("/v1/view/Privada")[0] == 404
            assert request("/v1/pages/Privada")[0] == 404
            editor_path = "/v1/pages/Teste-Resposta-Json"
            assert request(editor_path)[0] == 404
            status, _, editor = request(editor_path + "/editor")
            assert status == 200, editor
            assert editor["data"]["format"] == "markdown"
            draft = {
                "title": "Teste Resposta Json",
                "source": "**Conteúdo de teste**",
                "base_version": editor["data"]["base_version"],
            }
            write_lock = Path(storage) / "media-write.lock"
            write_lock.mkdir()
            status, _, result = request(editor_path, "PUT", draft, csrf)
            assert status == 503 and result["error"]["code"] == "service_unavailable", result
            write_lock.rmdir()
            status, _, result = request(editor_path, "PUT", draft, csrf)
            assert status == 200, result
            assert "<strong>Conteúdo de teste</strong>" in request(editor_path)[2]["data"]["html"]
            revision = request(editor_path + "/history")[2]["data"]["revisions"][0]
            assert revision["source"] == "**Conteúdo de teste**"
            assert revision["author_plus_active"] is True and "author_id" not in revision
            assert request("/v1/search?q=Resposta")[2]["data"]["items"][0]["slug"] == "Teste-Resposta-Json"
            if os.environ.get("TEST_WORKER_PARITY") == "1":
                subprocess.run(["node", "--import", "tsx", "test/php-parity.ts"], cwd="worker", check=True)
            assert request("/v1/admin/pages")[0] == 200
            assert request("/v1/images/Imagem-Inexistente")[0] == 404
            image = "R0lGODlhAQABAIAAAP///////yH5BAEKAAEALAAAAAABAAEAAAICTAEAOw=="
            status, _, uploaded = request("/v1/images/Teste-Imagem", "PUT", {
                "data": "data:image/gif;base64," + image,
                "base_version": "",
            }, csrf)
            assert status == 200, uploaded
            assert request(uploaded["data"]["url"].removeprefix(base))[2] == base64.b64decode(image)
            status, _, avatar = request("/v1/profile/photo", "POST", {"data": "data:image/gif;base64," + image}, csrf)
            assert status == 200 and avatar["data"]["url"], avatar
            assert request("/v1/profile")[2]["data"]["photo"] == avatar["data"]["url"]
            assert request("/v1/profile/photo", "POST", {"clear": True}, "invalid")[0] == 403
            status, _, removed_avatar = request("/v1/profile/photo", "POST", {"clear": True}, csrf)
            assert status == 200 and removed_avatar["data"]["url"] is None, removed_avatar
            assert request("/v1/profile")[2]["data"]["photo"] is None
            messages.clear()
            known = {"email": "admin@example.test"}
            unknown = {"email": "unknown@example.test"}
            assert request("/v1/auth/forgot", "POST", known, "bad")[0] == 403
            status, _, unknown_result = request("/v1/auth/forgot", "POST", unknown, csrf)
            assert status == 200 and not messages

            reset_tokens = []
            for _ in range(2):
                status, _, result = request("/v1/auth/forgot", "POST", known, csrf)
                assert status == 200 and result == unknown_result, result
                message = email.message_from_string(messages[-1], policy=policy.default)
                plain = message.get_body(preferencelist=("plain",)).get_content()
                assert "/p/redefinir-senha?email=admin%40example.test" in plain
                reset_tokens.append(re.search(r"token=([a-f0-9]{64})", plain)[1])
            assert len(messages) == 2 and reset_tokens[0] != reset_tokens[1]
            reset = known | {"password": "New!12", "password_confirmation": "New!12"}
            for invalid in ("Ab!12", "abc1!2", "Abc123", "Abc!de"):
                fields = {"password": invalid, "password_confirmation": invalid}
                status, _, error = request("/v1/auth/reset", "POST", reset | fields | {"token": reset_tokens[1]}, csrf)
                assert status == 422 and error["error"]["code"] == "invalid_password", error
            assert request("/v1/auth/reset", "POST", reset | {"token": reset_tokens[0]}, csrf)[0] == 422
            assert request("/v1/auth/reset", "POST", reset | unknown | {"token": reset_tokens[1]}, csrf)[0] == 422
            status, _, result = request("/v1/auth/reset", "POST", reset | {"token": reset_tokens[1]}, csrf)
            assert status == 200, result
            assert request("/v1/profile")[0] == 401
            assert request("/v1/auth/reset", "POST", reset | {"token": reset_tokens[1]}, csrf)[0] == 422
            assert request("/v1/auth/login", "POST", known | {"password": "old-password"}, csrf)[0] == 401
            status, _, result = request("/v1/auth/login", "POST", known | {"password": reset["password"]}, csrf)
            assert status == 200, result
            csrf = result["data"]["csrf_token"]
            pending = request("/v1/auth/forgot", "POST", known, csrf)
            assert pending[0] == 200
            message = email.message_from_string(messages[-1], policy=policy.default)
            plain = message.get_body(preferencelist=("plain",)).get_content()
            pending_token = re.search(r"token=([a-f0-9]{64})", plain)[1]
            change = {"current_password": reset["password"], "password": "Ábc1!2", "password_confirmation": "Ábc1!2"}
            status, _, error = request("/v1/profile/password", "POST", change | {"current_password": "wrong"}, csrf)
            assert status == 422 and error["error"]["code"] == "invalid_current_password", error
            status, _, error = request("/v1/profile/password", "POST", change | {
                "password": "Abc123", "password_confirmation": "Abc123",
            }, csrf)
            assert status == 422 and error["error"]["code"] == "invalid_password", error
            status, _, result = request("/v1/profile/password", "POST", change, csrf)
            assert status == 200 and result["data"]["csrf_token"] != csrf, result
            csrf = result["data"]["csrf_token"]
            assert request("/v1/profile")[0] == 200
            assert request("/v1/auth/reset", "POST", reset | {"token": pending_token}, csrf)[0] == 422
            email_path = "/v1/profile/email"
            destination = {"email": "novo@example.test"}
            assert request(email_path, "POST", destination, "bad")[0] == 403
            assert request(email_path, "POST", known, csrf)[2]["error"]["code"] == "email_unchanged"
            status, _, result = request(email_path, "POST", destination, csrf)
            assert status == 200 and result["data"]["message"].startswith("Enviamos um código"), result
            mail = email.message_from_string(messages[-1], policy=policy.default)
            assert destination["email"] in str(mail["To"])
            plain = mail.get_body(preferencelist=("plain",)).get_content()
            code = re.search(r"\b[a-f0-9]{32}\b", plain)[0]
            assert code not in json.dumps(result)
            assert request("/v1/profile")[2]["data"]["EMAIL"] == known["email"]
            assert request(email_path, "POST", destination | {"code": "z" * 32}, csrf)[0] == 422
            assert request(email_path, "POST", {"email": "outro@example.test", "code": code}, csrf)[0] == 422
            confirm = destination | {"code": code}
            status, _, result = request(email_path, "POST", confirm, csrf)
            assert status == 200 and result["data"]["user"]["EMAIL"] == destination["email"], result
            assert request("/v1/profile")[2]["data"]["EMAIL"] == destination["email"]
            assert request(email_path, "POST", confirm, csrf)[0] == 422
            messages.clear()
            assert request("/v1/auth/logout", "POST", {}, csrf)[0] == 200
            assert request("/v1/profile")[0] == 401
            csrf = request("/v1/auth/session")[2]["data"]["csrf_token"]
            status, _, error = request("/v1/auth/register", "POST", {
                "name": "HTTP Test", "email": "http@example.test", "password": "Abc123", "password_confirmation": "Abc123",
            }, csrf)
            assert status == 422 and error["error"]["code"] == "invalid_password", error
            status, _, result = request("/v1/auth/register", "POST", {"name": "HTTP Test", "email": "http@example.test", "password": "Http!1", "password_confirmation": "Http!1"}, csrf)
            assert status == 200, result
            assert len(messages) == 1
            message = email.message_from_string(messages[0], policy=policy.default)
            assert "site.mda.wiki.br/p/ativar-conta" in message.get_body(preferencelist=("plain",)).get_content()
            assert b"<?php" not in request("/media/wiki/..%2F..%2F..%2Fconfig%2Fbootstrap.php")[2]
            subprocess.run(["php", "bin/rebuild-normalized-pages.php"], check=True, env=env)
            subprocess.run(["php", "bin/maintenance.php"], check=True, env=env)
            print("Native PHP HTTP, cookies, CSRF, CORS, private reads and SMTP integration passed.")
        finally:
            server.terminate()
            server.wait(timeout=10)
            smtp.shutdown()

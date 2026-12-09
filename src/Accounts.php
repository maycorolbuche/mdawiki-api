<?php
declare(strict_types=1);
namespace MDAWiki;
use Closure;
final class Accounts
{
    private WikiMail $notifications;
    public function __construct(private Database $db, private Session $session, private array $config, Closure $mail, ?WikiMail $notifications = null) { $this->notifications=$notifications ?? new WikiMail($config,$mail); }
    private function hash(string $password, int $id, ?string $salt = null): string {
        $key = $this->config['app_key'] ?? '';
        if (strlen($key) < 32) throw new HttpError(503, 'auth_not_configured', 'Configure APP_KEY na API para habilitar as contas.');
        if ($salt !== null) {
            $seed = hash_hmac('sha256', $id . ':' . $salt, $key);
            return 'p3$' . $salt . '$' . hash_pbkdf2('sha256', $password, $seed, 600000, 64);
        }
        // Preserve the password format already stored for existing accounts.
        return 'p2$' . substr(hash_pbkdf2('sha256', $password, hash_hmac('sha256', (string) $id, $key), 600000, 32), 0, 29);
    }
    private function verify(string $password, array $user): bool {
        $hash = $user['SENHA'] ?? '';
        if (str_starts_with($hash, 'p3$')) {
            return preg_match('/^p3\$([a-f0-9]{32})\$[a-f0-9]{64}$/D', $hash, $match) === 1
                && hash_equals($hash, $this->hash($password, (int) $user['ID'], $match[1]));
        }
        if (str_starts_with($hash, 'p2$')) {
            return hash_equals($hash, $this->hash($password, (int) $user['ID']));
        }
        return hash_equals($hash, md5($password));
    }
    private function password(array $body): string
    {
        $password = $body['password'] ?? '';
        if (!is_string($password) || strlen($password) > 1024 || !mb_check_encoding($password, 'UTF-8')
            || mb_strlen($password, 'UTF-8') < 6 || !preg_match('/\p{Lu}/u', $password)
            || !preg_match('/\p{Nd}/u', $password) || !preg_match('/[\p{P}\p{S}]/u', $password)) {
            throw new HttpError(422, 'invalid_password', 'Use pelo menos 6 caracteres, com uma letra maiúscula, um número e um símbolo.');
        }
        if ($password !== ($body['password_confirmation'] ?? null)) throw new HttpError(422, 'password_mismatch', 'A confirmação de senha está diferente.');
        return $password;
    }
    private function email(mixed $email): string {
        if (!is_string($email) || strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new HttpError(422, 'invalid_email', 'Informe um e-mail válido.');
        return mb_strtolower(trim($email));
    }
    private function readAccount(string $field, int|string $value): ?array
    {
        $column = $field === 'ID' ? 'id' : 'email';
        $rows = $this->db->rows("SELECT id AS ID, email AS EMAIL, password_hash AS SENHA, public_id AS PUBLIC_ID,
            name AS NOME, display_name AS APELIDO, role AS role, CASE role WHEN 'reader' THEN 0 WHEN 'admin' THEN 5 ELSE 1 END AS NIVEL, avatar_filename AS FOTO,
            birth_date AS DATA_NASC, city AS CIDADE, state_code AS ESTADO, club AS CLUBE,
            association AS ASSOCIACAO, club_type AS TIPO_CLUBE, biography AS BIOGRAFIA,
            created_at AS DT_CADASTRO, updated_at AS DT_ALTERACAO,
            CASE WHEN is_active = 1 THEN 'S' ELSE 'N' END AS ATIVO
            FROM users WHERE {$column} = ? LIMIT 2", [$value]);
        return count($rows) === 1 ? $rows[0] : null;
    }

    public function current(bool $required = false): ?array {
        $user = isset($this->session->data['id']) && ($this->session->data['normalized'] ?? false) === true
            ? $this->readAccount('ID', (int) $this->session->data['id']) : null;
        if ($user && ($user['ATIVO'] !== 'S' || ($user['SENHA'] ?? '') === '' || !hash_equals($this->session->data['fingerprint'] ?? '', hash('sha256', $user['SENHA'])) || ($this->session->data['expires'] ?? 0) < time())) $user = null;
        if (!$user) { unset($this->session->data['id'], $this->session->data['fingerprint']); if ($required) throw new HttpError(401, 'login_required', 'Entre na sua conta para continuar.'); }
        return $user;
    }
    public function profile(array $user): array {
        $fields = ['ID','PUBLIC_ID','NOME','APELIDO','EMAIL','DATA_NASC','CIDADE','ESTADO','CLUBE','ASSOCIACAO','TIPO_CLUBE','BIOGRAFIA','NIVEL','role','ATIVO','DT_CADASTRO','DT_ALTERACAO'];
        $data = array_intersect_key($user, array_flip($fields));
        $data['photo'] = self::photoUrl($user,$this->config);
        return $data;
    }
    public function notifyProfile(int $id, string $action = 'update'): void
    {
        $user = $this->readAccount('ID', $id);
        if (!$user) return;
        $profile = $this->profile($user);
        $fields = [
            'ID' => 'ID', 'NOME' => 'Nome', 'APELIDO' => 'Nome de exibição', 'EMAIL' => 'E-mail',
            'DATA_NASC' => 'Data de nascimento', 'CIDADE' => 'Cidade', 'ESTADO' => 'Estado',
            'CLUBE' => 'Clube', 'ASSOCIACAO' => 'Associação', 'TIPO_CLUBE' => 'Tipo de clube',
            'BIOGRAFIA' => 'Biografia', 'NIVEL' => 'Nível de acesso',
            'ATIVO' => 'Ativo', 'DT_CADASTRO' => 'Cadastro', 'DT_ALTERACAO' => 'Última alteração',
        ];
        $details = [];
        foreach ($fields as $key => $label) $details[$label] = $profile[$key] ?? null;
        $path = ($user['ATIVO'] ?? null) === 'S' && !empty($user['PUBLIC_ID'])
            ? '/u/' . rawurlencode($user['PUBLIC_ID']) : null;
        $this->notifications->event('user', $action, $user['NOME'] ?? $user['EMAIL'], $user, $details, $profile['photo'], $path);
    }

    public static function photoUrl(array $user, array $config): ?string {
        $file = $user['FOTO'] ?? '';
        return $file!=='' && $file!==null ? rtrim($config['media_public_url'],'/').'/users/'.rawurlencode(basename($file)) : null;
    }
    public function publicProfile(string $publicId, int $offset = 0): array
    {
        $user = $this->db->one('SELECT id, name, display_name, birth_date, city, state_code, club, association,
            club_type, biography, avatar_filename AS FOTO FROM users WHERE public_id = ? AND is_active = 1', [$publicId]);
        if (!$user) throw new HttpError(404, 'user_not_found', 'Perfil não encontrado.');
        $user['photo'] = self::photoUrl($user, $this->config);
        $limit = 20;
        $edits = $this->db->rows("SELECT p.slug, COALESCE(NULLIF(p.title, ''), p.slug) AS title,
                MAX(r.created_at) AS edited_at
            FROM page_revisions r JOIN pages p ON p.id = r.page_id
            WHERE r.created_by = ? AND COALESCE(r.access_level_id, 1) <= ?
              AND COALESCE(r.is_expired, 0) = 0 AND p.is_searchable = 1
              AND CHAR_LENGTH(p.identifier) > 1 AND p.kind <> 'image' AND p.kind <> 'system'
            GROUP BY p.id, p.slug, p.title
            ORDER BY edited_at DESC, p.id DESC LIMIT ? OFFSET ?",
            [(int) $user['id'], (int) $this->config['public_max_level'], $limit + 1, $offset]);
        $user['edited_pages'] = array_slice($edits, 0, $limit);
        $user['next_edits_offset'] = count($edits) > $limit ? $offset + $limit : null;
        $user['plus_active'] = isset((new Plus($this->db))->activeUsers([$user['id']])[(int) $user['id']]);
        unset($user['FOTO'], $user['id']);
        return $user;
    }

    public function session(): array
    {
        $user = $this->current();
        return [
            'user' => $user ? $this->profile($user) : null,
            'csrf_token' => $this->session->data['csrf'],
            'plus' => $user ? (new Plus($this->db))->status((int) $user['ID']) : null,
        ];
    }
    public function login(array $body): array {
        $email = $this->email($body['email'] ?? null);
        $password = $body['password'] ?? '';
        if (!is_string($password) || strlen($password) > 1024) throw new HttpError(422, 'invalid_password', 'Senha inválida.');
        $u = $this->readAccount('EMAIL', $email);
        if (!$u || !$this->verify($password, $u)) throw new HttpError(401, 'invalid_credentials', 'E-mail ou senha inválidos. Se você ainda precisa cadastrar uma senha, use a opção de redefinição.');
        if ($u['ATIVO'] !== 'S') throw new HttpError(403, 'inactive_account', 'Ative sua conta pelo código enviado por e-mail.');
        if (!str_starts_with($u['SENHA'], 'p2$') && !str_starts_with($u['SENHA'], 'p3$')) {
            $hash = $this->hash($password, (int) $u['ID']);
            $saved = $this->db->run('UPDATE users SET password_hash = ? WHERE id = ? AND password_hash = ?', [$hash, (int) $u['ID'], $u['SENHA']]);
            if ($saved->rowCount() !== 1) throw new HttpError(409, 'login_retry', 'Tente entrar novamente.');
            $u['SENHA'] = $hash;
        }
        $lifetime=($body['remember'] ?? false)===true?2592000:43200;
        $this->session->rotate(); $this->session->data['id'] = (int) $u['ID']; $this->session->data['fingerprint'] = hash('sha256', $u['SENHA']); $this->session->data['expires'] = time() + $lifetime;
        $this->session->data['normalized'] = true;
        unset($this->session->data['email_change']);
        if ($lifetime>43200) $this->session->remember($lifetime);
        $update = 'UPDATE users SET has_logged_in = 1, last_seen_at = ? WHERE id = ?';
        $neverLoggedIn = 'COALESCE(has_logged_in, 0) = 0';
        $values = [date('Y-m-d H:i:s'), (int) $u['ID']];
        $firstLogin = $this->db->run($update . ' AND ' . $neverLoggedIn, $values)->rowCount() === 1;
        if (!$firstLogin) $this->db->run($update, $values);
        return $this->session() + ['first_login' => $firstLogin];
    }
    public function logout(): array { $this->session->data = []; $this->session->rotate(); return $this->session(); }
    private const DISPLAY_NAME_FORBIDDEN = '/[<>\p{Extended_Pictographic}\p{Emoji_Presentation}\p{Co}\p{Cc}\p{Cf}\x{FE0F}\x{20E3}]/u';

    private static function defaultDisplayName(string $email): string
    {
        $local = explode('@', $email, 2)[0];
        $name = trim(mb_substr(preg_replace(self::DISPLAY_NAME_FORBIDDEN, '', $local) ?? '', 0, 50));
        return $name !== '' ? $name : 'Usuário';
    }

    private function emailLock(string $email): string
    {
        $database = $this->db->pdo->query('SELECT DATABASE()')->fetchColumn();
        return 'mdawiki-register-' . substr(hash('sha256', $database . ':' . $email), 0, 40);
    }

    public function register(array $body): array {
        $email = $this->email($body['email'] ?? null); $password = $this->password($body);
        $name = trim(is_string($body['name'] ?? null) ? $body['name'] : '');
        if (mb_strlen($name) < 2 || mb_strlen($name) > 150) throw new HttpError(422, 'invalid_name', 'Informe seu nome.');
        $this->hash($password, 0);
        $pdo = $this->db->pdo;
        // Imported e-mails can have duplicates, so serialize new registrations per address.
        $lock = $this->emailLock($email);
        if ((int) $this->db->one('SELECT GET_LOCK(?, 5) AS acquired', [$lock])['acquired'] !== 1) {
            throw new HttpError(503, 'registration_busy', 'Tente cadastrar novamente em alguns instantes.');
        }
        try {
            if ($this->db->one('SELECT id FROM users WHERE email = ? LIMIT 1', [$email])) {
                throw new HttpError(409, 'email_exists', 'Este e-mail já possui cadastro.');
            }
            $pdo->beginTransaction();
            $this->db->run('INSERT INTO users (email, name, password_hash, display_name, public_id,
                is_active, created_at)
                VALUES (?, ?, ?, ?, ?, 0, ?)',
                [$email, $name, '', self::defaultDisplayName($email),
                    bin2hex(random_bytes(16)), date('Y-m-d H:i:s')]);
            $id = (int) $pdo->lastInsertId();
            $this->db->run('UPDATE users SET password_hash = ? WHERE id = ?', [$this->hash($password, $id), $id]);
            $this->sendNormalizedActivation($id, $email, 'Ative sua conta MDAWiki');
            $pdo->commit();
        } finally {
            try {
                if ($pdo->inTransaction()) $pdo->rollBack();
            } finally {
                $this->db->run('SELECT RELEASE_LOCK(?)', [$lock]);
            }
        }
        $this->notifyProfile($id, 'new');
        return ['message' => 'Cadastro criado. Confira seu e-mail para ativar a conta.'];
    }

    private function activationCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function sendNormalizedActivation(int $id, string $email, string $subject): void
    {
        $expires = date('Y-m-d H:i:s', time() + 86400);
        $previous = $this->db->one('SELECT token_hash FROM user_activations WHERE user_id = ?', [$id]);
        $this->db->run('DELETE FROM user_activations WHERE user_id = ?', [$id]);
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = $this->activationCode();
            $hash = hash('sha256', $code);
            if ($hash === ($previous['token_hash'] ?? null)) continue;
            try {
                $this->db->run('INSERT INTO user_activations (user_id, token_hash, expires_at) VALUES (?, ?, ?)', [$id, $hash, $expires]);
                break;
            } catch (\PDOException $error) {
                if ((int) ($error->errorInfo[1] ?? 0) !== 1062) throw $error;
            }
        }
        if ($attempt === 10) throw new HttpError(503, 'activation_code_unavailable', 'Tente solicitar um código novamente.');
        $this->notifications->security($email, $subject, 'Use este código para ativar sua conta.', $code,
            $this->config['frontend_url'] . '/p/ativar-conta?code=' . $code . '&email=' . rawurlencode($email));
    }

    private function activateNormalized(string $code, ?string $email): array
    {
        $hash = hash('sha256', $code);
        $activation = $this->db->one('SELECT user_id FROM user_activations WHERE token_hash = ?', [$hash]);
        if (!$activation) throw new HttpError(422, 'invalid_code', 'Código inválido ou expirado. Solicite outro código.');
        $id = (int) $activation['user_id'];
        $pdo = $this->db->pdo;
        $pdo->beginTransaction();
        try {
            $user = $this->db->one('SELECT is_active, email FROM users WHERE id = ? FOR UPDATE', [$id]);
            if (!$user || ($email !== null && strcasecmp($user['email'], $email) !== 0) || (int) $user['is_active'] !== 0 || $this->db->run(
                'DELETE FROM user_activations WHERE user_id = ? AND token_hash = ? AND expires_at > ?',
                [$id, $hash, date('Y-m-d H:i:s')]
            )->rowCount() !== 1) {
                throw new HttpError(422, 'invalid_code', 'Código inválido ou expirado. Solicite outro código.');
            }
            $this->db->run('UPDATE users SET is_active = 1, updated_at = ? WHERE id = ?', [date('Y-m-d H:i:s'), $id]);
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
        $this->notifyProfile($id);
        return ['message' => 'Conta ativada. Você já pode entrar.'];
    }

    public function resend(array $body): array
    {
        $email = $this->email($body['email'] ?? null);
        $pdo = $this->db->pdo;
        $pdo->beginTransaction();
        try {
            $users = $this->db->rows('SELECT id, is_active FROM users WHERE email = ? LIMIT 2 FOR UPDATE', [$email]);
            if (count($users) === 1 && (int) $users[0]['is_active'] === 0) {
                $this->sendNormalizedActivation((int) $users[0]['id'], $email, 'Código de ativação MDAWiki');
            }
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
        return ['message' => 'Se houver uma conta correspondente, você receberá um e-mail com as instruções.'];
    }

    public function forgotPassword(array $body): array
    {
        $email = $this->email($body['email'] ?? null);
        $reply = ['message' => 'Se houver uma conta correspondente, você receberá um e-mail com as instruções.'];
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);

        $pdo = $this->db->pdo;
        $pdo->beginTransaction();
        try {
            $users = $this->db->rows('SELECT id, email, is_active FROM users WHERE email = ? LIMIT 2 FOR UPDATE', [$email]);
            if (count($users) !== 1 || (int) $users[0]['is_active'] !== 1) return $reply;

            $user = $users[0];
            $this->db->run('DELETE FROM user_password_resets WHERE user_id = ?', [(int) $user['id']]);
            $this->db->run('INSERT INTO user_password_resets (user_id, token_hash, expires_at)
                VALUES (?, ?, CURRENT_TIMESTAMP + INTERVAL 1 HOUR)', [(int) $user['id'], $tokenHash]);
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }

        $url = $this->config['frontend_url'] . '/p/redefinir-senha?' . http_build_query([
            'email' => $user['email'], 'token' => $token,
        ], encoding_type: PHP_QUERY_RFC3986);
        try {
            $this->notifications->security($user['email'], 'Redefinir senha MDAWiki',
                'Use o link para redefinir sua senha. Ele expira em uma hora.', url: $url);
        } catch (HttpError $error) {
            if ($error->errorCode !== 'mail_delivery_failed') throw $error;
            $this->db->run('DELETE FROM user_password_resets WHERE user_id = ? AND token_hash = ?',
                [(int) $user['id'], $tokenHash]);
        }
        return $reply;
    }

    public function resetPassword(array $body): array
    {
        $email = $this->email($body['email'] ?? null);
        $password = $this->password($body);
        $token = $body['token'] ?? null;
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw new HttpError(422, 'invalid_token', 'Link inválido ou expirado.');
        }

        $pdo = $this->db->pdo;
        $pdo->beginTransaction();
        try {
            $users = $this->db->rows('SELECT id, is_active FROM users WHERE email = ? LIMIT 2 FOR UPDATE', [$email]);
            if (count($users) !== 1 || (int) $users[0]['is_active'] !== 1) {
                throw new HttpError(422, 'invalid_token', 'Link inválido ou expirado.');
            }
            $id = (int) $users[0]['id'];
            $consumed = $this->db->run('DELETE FROM user_password_resets
                WHERE user_id = ? AND token_hash = ? AND expires_at > CURRENT_TIMESTAMP',
                [$id, hash('sha256', $token)]);
            if ($consumed->rowCount() !== 1) {
                throw new HttpError(422, 'invalid_token', 'Link inválido ou expirado.');
            }
            // A fresh salt changes the session fingerprint even if the same password is chosen again.
            $hash = $this->hash($password, $id, bin2hex(random_bytes(16)));
            $this->db->run('UPDATE users SET password_hash = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?', [$hash, $id]);
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
        return ['message' => 'Senha redefinida. Entre com a nova senha.'];
    }

    public function activation(array $body): array {
        $code = is_string($body['code'] ?? null) ? $body['code'] : '';
        $email = preg_match('/^[0-9]{6}$/D', $code) ? $this->email($body['email'] ?? null) : null;
        return $this->activateNormalized($code, $email);
    }

    public function changeEmail(array $body): array
    {
        $user = $this->current(true);
        $id = (int) $user['ID'];
        $email = $this->email($body['email'] ?? null);
        $code = $body['code'] ?? '';
        $pending = $this->session->data['email_change'] ?? [];
        if ($email === mb_strtolower((string) $user['EMAIL'])) {
            throw new HttpError(422, 'email_unchanged', 'Informe um e-mail diferente do atual.');
        }

        if ($code === '') {
            if (($pending['sent_at'] ?? 0) > time() - 60) {
                throw new HttpError(429, 'email_change_wait', 'Aguarde um minuto antes de solicitar outro código.');
            }
            if ($this->db->one('SELECT id FROM users WHERE email = ? LIMIT 1', [$email])) {
                throw new HttpError(409, 'email_exists', 'Este e-mail já possui cadastro.');
            }
            $code = bin2hex(random_bytes(16));
            $this->notifications->security($email, 'Confirmar alteração de e-mail no MDAWiki',
                'Use este código para confirmar seu novo e-mail. Ele expira em 15 minutos.', $code);
            $this->session->data['email_change'] = [
                'user_id' => $id,
                'old_email' => $user['EMAIL'],
                'new_email' => $email,
                'fingerprint' => $this->session->data['fingerprint'],
                'code_hash' => hash('sha256', $code),
                'sent_at' => time(),
            ];
            return ['message' => 'Enviamos um código para o novo e-mail. Informe-o para confirmar a alteração.'];
        }

        if (!is_string($code) || !preg_match('/^[a-f0-9]{32}$/D', trim($code))
            || ($pending['user_id'] ?? null) !== $id
            || $pending['old_email'] !== $user['EMAIL'] || $pending['new_email'] !== $email
            || $pending['fingerprint'] !== $this->session->data['fingerprint']
            || $pending['sent_at'] <= time() - 900
            || !hash_equals($pending['code_hash'], hash('sha256', trim($code)))) {
            throw new HttpError(422, 'invalid_email_change_code', 'Código inválido ou expirado. Solicite um novo código se necessário.');
        }

        $pdo = $this->db->pdo;
        $lock = $this->emailLock($email);
        if ((int) $this->db->one('SELECT GET_LOCK(?, 5) AS acquired', [$lock])['acquired'] !== 1) {
            throw new HttpError(503, 'email_change_busy', 'Tente confirmar novamente em alguns instantes.');
        }
        try {
            $pdo->beginTransaction();
            if ($this->db->one('SELECT id FROM users WHERE email = ? LIMIT 1', [$email])) {
                throw new HttpError(409, 'email_exists', 'Este e-mail já possui cadastro.');
            }
            $updated = $this->db->run('UPDATE users SET email = ?, updated_at = CURRENT_TIMESTAMP
                WHERE id = ? AND email = ? AND password_hash = ? AND is_active = 1',
                [$email, $id, $user['EMAIL'], $user['SENHA']]);
            if ($updated->rowCount() !== 1) {
                throw new HttpError(409, 'email_change_conflict', 'Os dados da conta mudaram. Solicite um novo código.');
            }
            $this->db->run('DELETE FROM user_password_resets WHERE user_id = ?', [$id]);
            $pdo->commit();
        } finally {
            try {
                if ($pdo->inTransaction()) $pdo->rollBack();
            } finally {
                $this->db->run('SELECT RELEASE_LOCK(?)', [$lock]);
            }
        }
        unset($this->session->data['email_change']);
        return $this->session() + ['message' => 'E-mail alterado.'];
    }

    public function changePassword(array $body): array
    {
        $user = $this->current(true);
        $password = $this->password($body);
        $current = $body['current_password'] ?? null;
        if (!is_string($current) || strlen($current) > 1024 || !$this->verify($current, $user)) {
            throw new HttpError(422, 'invalid_current_password', 'Senha atual incorreta.');
        }

        $id = (int) $user['ID'];
        $hash = $this->hash($password, $id, bin2hex(random_bytes(16)));
        $pdo = $this->db->pdo;
        $pdo->beginTransaction();
        try {
            $updated = $this->db->run('UPDATE users SET password_hash = ?, updated_at = CURRENT_TIMESTAMP
                WHERE id = ? AND is_active = 1 AND password_hash = ?', [$hash, $id, $user['SENHA']]);
            if ($updated->rowCount() !== 1) {
                throw new HttpError(409, 'password_changed', 'A senha foi alterada. Entre novamente.');
            }
            $this->db->run('DELETE FROM user_password_resets WHERE user_id = ?', [$id]);
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
        $this->session->rotate();
        $this->session->data['fingerprint'] = hash('sha256', $hash);
        $remaining = $this->session->data['expires'] - time();
        if ($remaining > 43200) $this->session->remember($remaining);
        return $this->session() + ['message' => 'Senha alterada.'];
    }

    public function update(array $body): array {
        $u=$this->current(true); $allowed=['NOME'=>150,'APELIDO'=>50,'CIDADE'=>150,'ESTADO'=>2,'CLUBE'=>50,'ASSOCIACAO'=>50,'TIPO_CLUBE'=>50,'BIOGRAFIA'=>10000,'DATA_NASC'=>10]; $sets=[]; $values=[];
        $columns = ['NOME'=>'name','APELIDO'=>'display_name','CIDADE'=>'city','ESTADO'=>'state_code','CLUBE'=>'club',
            'ASSOCIACAO'=>'association','TIPO_CLUBE'=>'club_type','BIOGRAFIA'=>'biography','DATA_NASC'=>'birth_date'];
        foreach ($allowed as $key=>$maximum) if (array_key_exists($key,$body)) {
            $raw=$body[$key] ?? '';
            if (!is_string($raw) || mb_strlen($raw)>$maximum) throw new HttpError(422,'invalid_profile','Campo inválido: '.$key);
            $value=trim($raw);
            if ($key === 'APELIDO') {
                $value = preg_replace('/^\s+|\s+$/u', '', $raw) ?? $raw;
                if (preg_match(self::DISPLAY_NAME_FORBIDDEN, $value) !== 0) {
                    throw new HttpError(422, 'invalid_display_name', 'O nome de exibição deve ser texto, sem emojis ou tags HTML.');
                }
                if ($value === '') {
                    throw new HttpError(422, 'invalid_display_name', 'Informe o nome de exibição.');
                }
            }
            if ($key === 'TIPO_CLUBE' && $value !== '' && !in_array($value, ['pathfinders', 'adventurers'], true)) {
                throw new HttpError(422, 'invalid_profile', 'Tipo de clube inválido.');
            }
            if ($key==='DATA_NASC' && $value!=='' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/',$value,$m) || !checkdate((int)$m[2],(int)$m[3],(int)$m[1]))) throw new HttpError(422,'invalid_date','Data de nascimento inválida.');
            if ($key==='NOME' && mb_strlen($value)<2) throw new HttpError(422,'invalid_name','Informe seu nome.');
            $column = $columns[$key];
            $sets[] = "$column = ?";
            $values[] = in_array($key, ['DATA_NASC', 'TIPO_CLUBE'], true) && $value === '' ? null : $value;
        }
        if ($sets) {
            $values[] = date('Y-m-d H:i:s');
            $values[] = (int) $u['ID'];
            $this->db->run("UPDATE users SET " . implode(',', $sets) . ", updated_at = ? WHERE id = ?", $values);
            $this->notifyProfile((int) $u['ID']);
        }
        return $this->profile($this->current(true));
    }
}

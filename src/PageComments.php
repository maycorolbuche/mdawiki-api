<?php
declare(strict_types=1);

namespace MDAWiki;

final class PageComments
{
    private const SELECT = "SELECT c.*, COALESCE(NULLIF(u.display_name, ''), u.name, c.author_name) AS author,
        u.avatar_filename AS FOTO, CASE WHEN u.is_active = 1 THEN u.public_id END AS profile_id,
        CASE WHEN parent.deleted_at IS NOT NULL THEN 'Comentário excluído'
            ELSE COALESCE(NULLIF(pu.display_name, ''), pu.name, parent.author_name) END AS reply_to
        FROM page_comments c LEFT JOIN users u ON u.id = c.user_id
        LEFT JOIN page_comments parent ON parent.id = c.parent_id LEFT JOIN users pu ON pu.id = parent.user_id";

    public function __construct(private Database $db, private array $config, private WikiMail $mail) {}

    private function page(string $slug, bool $lock = false): array
    {
        $page = NormalizedPageRepository::lookup($this->db, $slug, $lock);
        if (!$page || (int) $page['is_searchable'] !== 1 || in_array($page['kind'], ['image', 'system'], true)
            || mb_strlen($page['identifier']) < 2 || (new PageRedirects($this->db))->destination((int) $page['id'])) {
            throw new HttpError(404, 'page_not_found', 'Artigo não encontrado.');
        }
        return $page;
    }

    public function list(string $slug, array $query, ?array $viewer): array
    {
        $page = $this->page($slug);
        $pageId = (int) $page['id'];
        $before = $this->id($query['before'] ?? null);
        $focus = $this->id($query['comment'] ?? null);
        $target = $focus === null ? null : $this->db->one(
            'SELECT COALESCE(thread_id, id) AS root FROM page_comments WHERE page_id = ? AND id = ? AND deleted_at IS NULL',
            [$pageId, $focus]
        );
        $roots = $this->db->rows(self::SELECT . ' WHERE c.page_id = ? AND c.thread_id IS NULL
            AND (c.deleted_at IS NULL OR EXISTS (SELECT 1 FROM page_comments r WHERE r.thread_id = c.id AND r.deleted_at IS NULL))'
            . ($before === null ? '' : ' AND c.id < ?') . ' ORDER BY c.id DESC LIMIT 16',
            $before === null ? [$pageId] : [$pageId, $before]);
        $next = count($roots) > 15 ? (string) $roots[14]['id'] : null;
        $roots = array_slice($roots, 0, 15);
        if ($target && !in_array((string) $target['root'], array_map('strval', array_column($roots, 'id')), true)) {
            $root = $this->db->one(self::SELECT . ' WHERE c.page_id = ? AND c.id = ?', [$pageId, (string) $target['root']]);
            if ($root) array_unshift($roots, $root);
        }
        if (!$roots) return ['items' => [], 'next' => null];
        $ids = array_column($roots, 'id');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $replies = $this->db->rows(self::SELECT . " WHERE c.thread_id IN ($marks) AND (c.deleted_at IS NULL OR EXISTS (SELECT 1 FROM page_comments child WHERE child.parent_id = c.id AND child.deleted_at IS NULL)) ORDER BY c.id", $ids);
        $active = (new Plus($this->db))->activeUsers(array_unique(array_merge(array_column($roots, 'user_id'), array_column($replies, 'user_id'))));
        $grouped = [];
        foreach ($replies as $reply) $grouped[$reply['thread_id']][] = $this->present($reply, $viewer, $active);
        $items = array_map(fn ($root) => $this->present($root, $viewer, $active) + ['replies' => $grouped[$root['id']] ?? []], $roots);
        return ['items' => $items, 'next' => $next];
    }

    private function present(array $row, ?array $viewer, array $active): array
    {
        $deleted = $row['deleted_at'] !== null;
        $owner = $viewer !== null && (int) $viewer['ID'] === (int) $row['user_id'];
        return [
            'id' => (string) $row['id'],
            'author' => $deleted ? null : $row['author'],
            'photo' => $deleted ? null : Accounts::photoUrl($row, $this->config),
            'profile_id' => $deleted ? null : $row['profile_id'],
            'plus' => !$deleted && isset($active[(int) $row['user_id']]),
            'reply_to' => $deleted ? null : $row['reply_to'],
            'body' => $deleted ? null : $row['body'],
            'deleted' => $deleted,
            'edited' => !$deleted && $row['edited_at'] !== null,
            'created_at' => self::date($row['created_at']),
            'can_edit' => !$deleted && $owner,
            'can_delete' => !$deleted && ($owner || ($viewer['role'] ?? null) === 'admin'),
        ];
    }

    public function adminList(array $query): array
    {
        $before = $this->id($query['before'] ?? null);
        $rows = $this->db->rows("SELECT c.id, c.body, c.history, c.created_at, c.edited_at, c.deleted_at,
            COALESCE(NULLIF(u.display_name, ''), u.name, c.author_name) AS author,
            p.slug, COALESCE(p.title, c.page_title) AS title
            FROM page_comments c LEFT JOIN users u ON u.id = c.user_id LEFT JOIN pages p ON p.id = c.page_id"
            . ($before === null ? '' : ' WHERE c.id < ?') . ' ORDER BY c.id DESC LIMIT 26', $before === null ? [] : [$before]);
        $next = count($rows) > 25 ? (string) $rows[24]['id'] : null;
        foreach ($rows as &$row) {
            $row['id'] = (string) $row['id'];
            $row['history'] = json_decode($row['history'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            foreach (['created_at', 'edited_at', 'deleted_at'] as $field) $row[$field] = self::date($row[$field]);
        }
        return ['items' => array_slice($rows, 0, 25), 'next' => $next];
    }

    public function write(string $slug, array $input, array $actor): array
    {
        $action = $input['action'] ?? 'new';
        if (!in_array($action, ['new', 'update', 'delete'], true)) throw new HttpError(422, 'invalid_action', 'Ação inválida.');
        $body = $action === 'delete' ? '' : (is_string($input['body'] ?? null) ? trim($input['body']) : '');
        if ($action !== 'delete' && ($body === '' || mb_strlen($body) > 4000)) {
            throw new HttpError(422, 'invalid_comment', 'Escreva um comentário de até 4.000 caracteres.');
        }
        $actorId = (int) $actor['ID'];
        $recipient = null;
        $previous = null;
        $pdo = $this->db->pdo;
        $pdo->beginTransaction();
        try {
            $page = $this->page($slug, true);
            $pageId = (int) $page['id'];
            if ($action === 'new') {
                $this->db->one('SELECT id FROM users WHERE id = ? FOR UPDATE', [$actorId]);
                $recent = $this->db->one('SELECT COUNT(*) AS total FROM page_comments
                    WHERE user_id = ? AND created_at >= UTC_TIMESTAMP() - INTERVAL 1 MINUTE', [$actorId]);
                if ((int) $recent['total'] >= 5) throw new HttpError(429, 'comment_rate_limit', 'Aguarde um minuto para publicar outro comentário.');
                $parent = null;
                if (isset($input['parent_id'])) {
                    $parent = $this->comment($pageId, $input['parent_id']);
                    if ((int) $parent['user_id'] !== $actorId) {
                        $recipient = $this->db->one('SELECT email FROM users WHERE id = ? AND is_active = 1', [$parent['user_id']])['email'] ?? null;
                    }
                }
                $this->db->run('INSERT INTO page_comments (page_id, page_title, user_id, author_name, parent_id, thread_id, body, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())', [
                    $pageId, $page['title'] ?: $page['slug'], $actorId, $actor['APELIDO'] ?: $actor['NOME'],
                    $parent['id'] ?? null, $parent ? ($parent['thread_id'] ?? $parent['id']) : null, $body,
                ]);
                $id = $pdo->lastInsertId();
            } else {
                $row = $this->comment($pageId, $input['id'] ?? null);
                $id = (string) $row['id'];
                if ((int) $row['user_id'] !== $actorId && !($action === 'delete' && ($actor['role'] ?? null) === 'admin')) {
                    throw new HttpError(403, 'permission_denied', 'Você não pode alterar este comentário.');
                }
                $previous = $row['body'];
                if ($action === 'delete') {
                    $body = $previous;
                    $this->db->run('UPDATE page_comments SET deleted_at = UTC_TIMESTAMP() WHERE id = ?', [$id]);
                } elseif ($previous !== $body) {
                    $history = json_decode($row['history'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
                    $history[] = ['comment' => $previous, 'datetime' => self::date($row['edited_at'] ?? $row['created_at'])];
                    $this->db->run('UPDATE page_comments SET body = ?, history = ?, edited_at = UTC_TIMESTAMP() WHERE id = ?',
                        [$body, json_encode($history, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $id]);
                }
            }
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
        if ($action === 'update' && $previous === $body) return ['id' => $id];
        $title = $page['title'] ?: $page['slug'];
        $path = '/' . rawurlencode($page['slug']) . '/?comment=' . $id . '#comentario-' . $id;
        $details = ['Comentário' => $body];
        if ($action === 'update') $details['Texto anterior'] = $previous;
        $this->mail->event('comment', $action, $title, $actor, $details, null, $action === 'delete' ? '/a/comments' : $path);
        if ($recipient) $this->mail->commentReply($recipient, $title, $actor['APELIDO'] ?: $actor['NOME'], $body, $path);
        return ['id' => $id];
    }

    private function comment(int $page, mixed $id): array
    {
        $row = $this->db->one('SELECT * FROM page_comments WHERE page_id = ? AND id = ? AND deleted_at IS NULL FOR UPDATE', [$page, $this->id($id)]);
        if (!$row) throw new HttpError(404, 'comment_not_found', 'Comentário não encontrado.');
        return $row;
    }

    private function id(mixed $value): ?string
    {
        if ($value === null) return null;
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9][0-9]{0,18}$/D', (string) $value)) {
            throw new HttpError(422, 'invalid_comment_id', 'Identificador de comentário inválido.');
        }
        return (string) $value;
    }

    private static function date(?string $date): ?string
    {
        return $date === null ? null : str_replace(' ', 'T', $date) . 'Z';
    }
}

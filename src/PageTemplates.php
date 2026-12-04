<?php
declare(strict_types=1);

namespace MDAWiki;

final class PageTemplates
{
    private const FIELDS = [
        'pathfinder_honor' => ['area_code', 'code', 'icon', 'level', 'year', 'origin_institution', 'is_obsolete', 'master'],
        'adventurer_honor' => ['area_code', 'code', 'icon', 'is_obsolete'],
        'person' => ['photo', 'birth_date', 'death_date', 'positions'],
    ];
    private const ADVENTURER_AREAS = ['AM', 'AE', 'AR', 'EN', 'HD'];
    private const PATHFINDER_AREAS = ['HM', 'CS', 'EN', 'AR', 'AP', 'HD', 'AM', 'AM-EB', 'AA', 'AD'];
    private const POSITION_FIELDS = ['title', 'start_date', 'end_date', 'predecessor', 'successor'];

    public function __construct(private Database $db) {}

    public function load(int $pageId): array
    {
        $rows = $this->db->rows('SELECT template, meta FROM page_templates WHERE page_id = ?', [$pageId]);
        foreach ($rows as &$row) {
            $row['meta'] = json_decode($row['meta'], true, flags: JSON_THROW_ON_ERROR);
        }
        return self::validate($rows, stored: true);
    }

    public function save(int $pageId, array $before, array $after): void
    {
        $previous = array_column($before, 'meta', 'template');
        $next = array_column($after, 'meta', 'template');
        foreach (array_diff_key($previous, $next) as $type => $_) {
            $this->db->run('DELETE FROM page_templates WHERE page_id = ? AND template = ?', [$pageId, $type]);
        }
        foreach ($next as $type => $meta) {
            if (($previous[$type] ?? null) === $meta) continue;
            $this->db->run('INSERT INTO page_templates (page_id, template, meta) VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE meta = ?', [$pageId, $type, self::json((object) $meta), self::json((object) $meta)]);
        }
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public static function validate(mixed $items, bool $stored = false): array
    {
        if (!is_array($items) || !array_is_list($items)) self::invalid();
        $templates = [];
        foreach ($items as $item) {
            $type = $item['template'] ?? null;
            $meta = $item['meta'] ?? null;
            if (in_array($type, ['pathfinder_honor', 'adventurer_honor'], true) && is_array($meta)) unset($meta['color_scheme']);
            if ($type === 'person' && is_array($meta)) unset($meta['display_name'], $meta['achievements']);
            if (!is_array($item) || !is_string($type) || !isset(self::FIELDS[$type]) || isset($templates[$type])
                || !is_array($meta) || array_diff(array_keys($meta), self::FIELDS[$type])) self::invalid();
            $fields = [];
            foreach (self::FIELDS[$type] as $key) {
                $value = $meta[$key] ?? null;
                $fields[$key] = match ($key) {
                    'master', 'is_obsolete' => is_bool($value ?? false) ? ($value ?? false) : self::invalid(),
                    'positions' => self::items($value, self::position(...)),
                    default => self::field(($key === 'code' || ($type === 'pathfinder_honor' && $key === 'year'))
                        && is_int($value) ? (string) $value : $value, $key),
                };
            }
            if (!$stored && self::invalidHonorFields($type, $fields) !== []) {
                if ($type === 'adventurer_honor') {
                    throw new HttpError(422, 'invalid_adventurer_honor',
                        'Se preenchida, informe uma área válida. Se preenchido, o código deve ser de 1 a 999.');
                }
                throw new HttpError(422, 'invalid_pathfinder_honor',
                    'Se preenchida, informe uma área válida. Se preenchidos, use código de 1 a 999, nível de 1 a 3 e ano de quatro dígitos.');
            }
            if (isset($fields['code']) && ctype_digit($fields['code'])) {
                $fields['code'] = ltrim($fields['code'], '0') ?: '0';
            }
            if ($type === 'person') {
                usort($fields['positions'], static fn (array $a, array $b): int =>
                    ($b['start_date'] ?: $b['end_date']) <=> ($a['start_date'] ?: $a['end_date']));
            }
            $templates[$type] = ['template' => $type, 'meta' => $fields];
        }
        return array_values(array_replace(array_intersect_key(self::FIELDS, $templates), $templates));
    }

    public static function cleanLegacyRevisionMeta(string $type, array $meta): array
    {
        foreach ($meta as $key => $value) {
            if (is_string($value)) $meta[$key] = self::cleanLegacyField($value, $key);
        }
        if ($type === 'person') {
            $positions = [];
            foreach ($meta['positions'] as $position) {
                foreach ($position as $key => $value) $position[$key] = self::cleanLegacyField($value, $key);
                if ($position['title'] !== '') $positions[] = $position;
                if (count($positions) === 100) break;
            }
            $meta['positions'] = $positions;
        }
        foreach (self::invalidHonorFields($type, $meta) as $key) $meta[$key] = '';
        return $meta;
    }

    private static function cleanLegacyField(string $value, string $key): string
    {
        try {
            return self::field($value, $key);
        } catch (HttpError) {
            return '';
        }
    }

    private static function invalidHonorFields(string $type, array $fields): array
    {
        if ($type === 'person') return [];

        $areas = $type === 'adventurer_honor' ? self::ADVENTURER_AREAS : self::PATHFINDER_AREAS;
        $invalid = [
            'area_code' => ($fields['area_code'] ?? '') !== '' && !in_array($fields['area_code'], $areas, true),
            'code' => ($fields['code'] ?? '') !== '' && !preg_match('~^0*[1-9][0-9]{0,2}$~D', $fields['code']),
        ];
        if ($type === 'pathfinder_honor') {
            $invalid['level'] = !($fields['master'] ?? false) && !in_array($fields['level'] ?? '', ['', '1', '2', '3'], true);
            $invalid['year'] = ($fields['year'] ?? '') !== '' && !preg_match('~^[1-9][0-9]{3}$~D', $fields['year']);
        }
        return array_keys(array_filter($invalid));
    }

    private static function items(mixed $value, callable $parse): array
    {
        $value ??= [];
        if (!is_array($value) || !array_is_list($value) || count($value) > 100) self::invalid();
        return array_map($parse, $value);
    }

    private static function position(mixed $value): array
    {
        if (!is_array($value) || array_diff(array_keys($value), self::POSITION_FIELDS)) self::invalid();
        $fields = [];
        foreach (self::POSITION_FIELDS as $key) $fields[$key] = self::field($value[$key] ?? null, $key);
        if ($fields['title'] === '') self::invalid();
        return $fields;
    }

    private static function field(mixed $value, string $key): string
    {
        $value ??= '';
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > 1000) self::invalid();
        $value = trim($value);
        if (in_array($key, ['icon', 'photo'], true) && preg_match('~[<>"=\x27{}|\[\]\x00-\x1f]~u', $value)) self::invalid();
        if ($value !== '' && str_ends_with($key, '_date')
            && (!preg_match('~^(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?$~D', $value, $parts)
                || !checkdate((int) ($parts[2] ?? 1), (int) ($parts[3] ?? 1), (int) $parts[1]))) self::invalid();
        if (in_array($key, ['year', 'level'], true) && $value !== '' && !ctype_digit($value)) self::invalid();
        return $value;
    }

    private static function invalid(): never
    {
        throw new HttpError(422, 'invalid_page_templates', 'Confira os campos dos templates. Use apenas um template de cada tipo e datas no formato AAAA, AAAA-MM ou AAAA-MM-DD.');
    }

    // Use the existing honor and image renderers. Text fields are escaped before entering the wiki pipeline.
    public static function renderSource(array $templates, array &$biographies, string $slug): string
    {
        $blocks = [];
        foreach ($templates as ['template' => $type, 'meta' => $meta]) {
            if ($type === 'person') {
                $marker = 'MDABIO' . bin2hex(random_bytes(16));
                $biographies[$marker] = self::renderPerson($meta, $slug);
                $blocks[] = $marker;
            } else {
                $honor = self::honor($type, $meta);
                if ($honor !== '') $blocks[] = $honor;
            }
        }
        return $blocks === [] ? '' : implode("\n\n", $blocks) . "\n\n";
    }

    private static function honor(string $type, array $meta): string
    {
        $club = $type === 'adventurer_honor' ? 'AVT' : 'DBV';
        $notice = $meta['is_obsolete'] ? '{{Especialidade Obsoleta:Clube=' . $club . '}}' : '';
        if ($meta['area_code'] === '') return $notice;

        if (ctype_digit($meta['code'])) $meta['code'] = str_pad($meta['code'], 3, '0', STR_PAD_LEFT);
        if ($type === 'pathfinder_honor' && $meta['master']) {
            $meta['color_scheme'] = $meta['area_code'];
            $meta['area_code'] = 'ME';
        }
        $values = ['Clube=' . $club];
        foreach (['area_code' => 'Area', 'code' => 'Cod', 'icon' => 'Icone', 'level' => 'Nivel',
            'year' => 'Ano', 'origin_institution' => 'Origem', 'color_scheme' => 'Cores'] as $key => $label) {
            $value = $meta[$key] ?? '';
            if ($value === '' && isset($meta[$key]) && in_array($key, ['code', 'level', 'year', 'origin_institution'], true)) {
                $value = '-';
            }
            if ($value !== '' || $key === 'area_code') $values[] = $label . '=' . ($key === 'icon' ? $value : self::escape($value));
        }
        $honor = '{{Especialidade:' . implode('|', $values) . '}}';
        return $notice === '' ? $honor : $notice . "\n" . $honor;
    }

    public static function renderPerson(array $meta, string $slug, ?callable $image = null, ?callable $link = null): string
    {
        $html = '<div class="biography border rounded p-2">';
        [$photo] = PageSlugs::fromTitle($slug, '');
        $html .= $image === null ? '{{Imagem:' . $photo . '|largura=100%}}' : '<figure>' . $image($photo, '100%') . '</figure>';
        foreach (['birth_date' => ['Nascimento', '<i class="bi bi-star-fill"></i>'], 'death_date' => ['Morte', '†']] as $key => [$label, $icon]) {
            if ($meta[$key] !== '') {
                $html .= '<p class="text-center mb-2"><span aria-hidden="true">' . $icon
                    . '</span> <span class="visually-hidden">' . $label . ': </span>'
                    . self::localizedDate($meta[$key]) . '</p>';
            }
        }
        foreach ($meta['positions'] as $position) {
            $title = self::escape($position['title']);
            if ($link !== null) {
                $title = preg_replace_callback('~&#91;&#91;((?:(?!&#91;|&#93;|&#124;).)+)(?:&#124;((?:(?!&#91;|&#93;).)+))?&#93;&#93;~u',
                    static fn (array $match): string => $link(
                        html_entity_decode(trim($match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                        html_entity_decode($match[2] ?? $match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')
                    ), $title);
            }
            $class = $link === null ? 'col-7 biography-position-title' : 'col-7';
            $html .= '<dl class="row g-1 border-top pt-2 mb-2"><dt class="col-5">Cargo:</dt><dd class="' . $class . '">' . $title . '</dd>';
            $dates = array_filter([$position['start_date'], $position['end_date']]);
            if ($dates !== []) {
                $mandate = implode(' a ', array_map(self::localizedDate(...), $dates));
                if ($position['start_date'] !== '' && $position['end_date'] === '') {
                    $mandate .= ' – atual';
                }
                $html .= '<dt class="col-5">Mandato:</dt><dd class="col-7">' . $mandate . '</dd>';
            }
            foreach (['predecessor' => 'Antecessor', 'successor' => 'Sucessor'] as $key => $label) {
                if ($position[$key] !== '') {
                    $class = $link === null ? 'biography-person-link' : 'col-7';
                    $html .= '<dt class="col-5">' . $label . ':</dt><dd class="' . $class . '">'
                        . ($link === null ? self::escape($position[$key]) : $link($position[$key], $position[$key])) . '</dd>';
                }
            }
            $html .= '</dl>';
        }
        return $html . '</div>';
    }

    private static function localizedDate(string $date): string
    {
        [$year, $month, $day] = array_pad(explode('-', $date), 3, '');
        if ($month === '') return $year;
        $months = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho',
            'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
        $name = $months[(int) $month - 1];
        return $day === '' ? ucfirst($name) . ' de ' . $year : (int) $day . ' de ' . $name . ' de ' . $year;
    }

    private static function escape(string $value): string
    {
        return strtr(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            ['{' => '&#123;', '}' => '&#125;', '[' => '&#91;', ']' => '&#93;', '|' => '&#124;', '=' => '&#61;']);
    }
}

<?php
declare(strict_types=1);

namespace MDAWiki;

final class NormalizedTemplateMigration
{
    private const BLOCK = '~(?:<!--.*?-->|<nowiki\b[^>]*>.*?</nowiki\s*>|<pre\b[^>]*>.*?</pre\s*>|<code\b[^>]*>.*?</code\s*>)(*SKIP)(*F)|(?<!\{)\{\{\s*(Especialidade\s+Obsoleta|Especialidade|Biografia)\s*(?::([^{}]*))?\}\}(?!\})~isu';

    private const ORIGINS = [
        'divisao norte americana' => 'Divisão Norte-Americana',
        'divisao do norte do americana' => 'Divisão Norte-Americana',
        'divisao sul americana' => 'Divisão Sul-Americana',
        'divisao do sul do pacifico' => 'Divisão Sul do Pacífico',
        'divisao do sul do pacific' => 'Divisão Sul do Pacífico',
        'divisao sul do pacifico' => 'Divisão Sul do Pacífico',
        'divisao centro leste africana' => 'Divisão Centro-Leste Africana',
    ];

    public static function run(Database $db, array $config, bool $apply): int
    {
        $db->rows('SELECT template, meta FROM page_templates LIMIT 0');
        $db->rows('SELECT templates FROM page_revisions LIMIT 0');
        $config['normalized_editor'] = true;
        $config['normalized_read_only'] = true;
        $pages = new NormalizedPages($db, new Accounts($db, new Session(), $config, static fn () => null), new WikiRenderer($db, $config));
        $store = new PageTemplates($db);
        $cursor = $changed = $revisions = $failed = 0;
        $limit = (int) $db->one("SELECT COALESCE(MAX(id), 0) AS id FROM pages")['id'];
        while ($rows = $db->rows("SELECT id, slug FROM pages WHERE id > ? AND id <= ? AND kind NOT IN ('image', 'system')
            ORDER BY id LIMIT 100", [$cursor, $limit])) {
            foreach ($rows as $row) {
                $cursor = (int) $row['id'];
                try {
                    if ($apply) $db->pdo->beginTransaction();
                    $page = $db->one('SELECT source FROM pages WHERE id = ?' . ($apply ? ' FOR UPDATE' : ''), [$cursor]);
                    if ($page === null) {
                        if ($apply) $db->pdo->commit();
                        continue;
                    }
                    $source = $page['source'] ?? '';
                    $current = $store->load($cursor);
                    [$clean, $templates] = self::extract($source, $current, $row['slug']);
                    $update = $clean !== $source;
                    $history = self::migrateRevisions($db, $cursor, $row['slug'], $apply);
                    if ($apply && $update) {
                        $store->save($cursor, $current, $templates);
                        $db->run('UPDATE pages SET source = ? WHERE id = ?', [$clean, $cursor]);
                        $pages->rebuildMigrationCache($row['slug']);
                    }
                    if ($apply) $db->pdo->commit();
                    $changed += (int) $update;
                    $revisions += $history;
                } catch (\Throwable $error) {
                    if ($apply && $db->pdo->inTransaction()) $db->pdo->rollBack();
                    $failed++;
                    fwrite(STDERR, "Página {$row['slug']} (#$cursor): {$error->getMessage()}" . PHP_EOL);
                }
            }
        }
        $mode = $apply ? 'Aplicação' : 'Simulação';
        fwrite(STDOUT, "$mode: $changed páginas e $revisions revisões, $failed falhas." . PHP_EOL);
        return $failed;
    }

    private static function migrateRevisions(Database $db, int $pageId, string $slug, bool $apply): int
    {
        $cursor = $count = 0;
        $hasFormat = $db->one("SHOW COLUMNS FROM page_revisions LIKE 'source_format'") !== null;
        $formatColumn = $hasFormat ? ', source_format' : '';
        while ($rows = $db->rows("SELECT id, revision_number, source, templates$formatColumn FROM page_revisions
            WHERE page_id = ? AND id > ? ORDER BY id LIMIT 100", [$pageId, $cursor])) {
            foreach ($rows as $row) {
                $cursor = (int) $row['id'];
                $wiki = ($row['source_format'] ?? 'markdown') === 'wiki';
                $source = $wiki ? ($row['source'] ?? '') : MarkdownRevisionSource::legacySource($row['source'] ?? '');
                try {
                    $current = $row['templates'] === null ? [] : json_decode($row['templates'], true, flags: JSON_THROW_ON_ERROR);
                    if ($source === null) continue;
                    [$clean, $templates] = self::extract($source, $current, $slug, (int) $row['revision_number']);
                    if ($clean === $source) continue;
                    if ($apply) {
                        $db->run('UPDATE page_revisions SET source = ?, templates = ? WHERE id = ?',
                            [$wiki ? $clean : MarkdownRevisionSource::fromWiki($clean), PageTemplates::json($templates), $cursor]);
                    }
                    $count++;
                } catch (\Throwable $error) {
                    throw new \RuntimeException("Revisão {$row['revision_number']}: {$error->getMessage()}", 0, $error);
                }
            }
        }
        return $count;
    }

    public static function extract(string $source, array $current, string $slug = '', ?int $revision = null): array
    {
        $converted = [];
        $obsolete = false;
        $clean = preg_replace_callback(self::BLOCK, static function (array $match) use (&$converted, &$obsolete, $slug, $revision): string {
            $name = mb_strtolower(preg_replace('~\s+~u', ' ', $match[1]));
            if ($name === 'especialidade obsoleta') {
                // Standalone notices intentionally become an empty pathfinder template.
                $obsolete = true;
                return '';
            }

            if ($name === 'biografia' && $slug === 'Battle-Creek-College' && $revision === 19) return '';

            $parameters = $match[2] ?? '';
            if ($name === 'especialidade') {
                // Some legacy honor lines start directly with a field instead of a pipe.
                $parameters = preg_replace('~(?<!\|)\R\h*(?=(?:clube|[aá]rea|cod|[ií]cone|n[ií]vele?|ano|origem|cores)\h*=)~iu',
                    '|', $parameters);
            }
            $fields = self::fields($parameters, $name, $slug, $revision);
            $fields = self::repairReportedFields($fields, $name, $slug, $revision);
            if ($name === 'biografia') {
                $type = 'person';
                $meta = self::person($fields, $slug, $revision);
            } else {
                $club = strtoupper(self::scalar($fields, 'clube', $revision !== null));
                $type = match ($club) {
                    '', 'DBV' => 'pathfinder_honor',
                    'AVT' => 'adventurer_honor',
                    default => $revision !== null ? null : throw new \RuntimeException("Clube de especialidade desconhecido: $club."),
                };
                if ($type === null) return '';
                $meta = self::honor($fields, $type, $revision !== null);
            }
            if ($revision !== null) {
                $meta = PageTemplates::cleanLegacyRevisionMeta($type, $meta);
                if (isset($converted[$type]) || ($type === 'person' && !array_filter($meta))) return '';
            }
            if (isset($converted[$type])) throw new \RuntimeException("Mais de um template legado do tipo $type.");
            $converted[$type] = ['template' => $type, 'meta' => $meta];
            return '';
        }, $source);
        if ($clean === null) throw new \RuntimeException('Não foi possível ler a marcação de templates.');
        $removedTemplate = $clean !== $source;
        if ($removedTemplate || $current !== []) {
            // Also repair records already converted by earlier runs.
            $clean = preg_replace('~\A(?:[ \t]*\R)+~u', '', $clean) ?? $clean;
        }
        if (!$removedTemplate) return [$clean, $current];

        if ($obsolete) {
            $honors = array_intersect_key($converted, array_flip(['pathfinder_honor', 'adventurer_honor']));
            if (count($honors) > 1 && $revision === null) throw new \RuntimeException('Aviso de obsolescência com dois clubes na mesma versão.');
            $type = array_key_first($honors) ?? 'pathfinder_honor';
            $converted[$type] ??= ['template' => $type, 'meta' => []];
            $converted[$type]['meta']['is_obsolete'] = true;
        }
        $combined = array_column(PageTemplates::validate($current, stored: true), null, 'template');
        foreach ($converted as $type => $item) {
            try {
                [$template] = PageTemplates::validate([$item]);
            } catch (HttpError $error) {
                $details = $type === 'person'
                    ? array_intersect_key($item['meta'], array_flip(['photo', 'birth_date', 'death_date']))
                        + ['positions_count' => count($item['meta']['positions'])]
                    : $item['meta'];
                throw new \RuntimeException("$type: {$error->getMessage()} Dados convertidos: "
                    . PageTemplates::json($details), 0, $error);
            }
            if (isset($combined[$type]) && $combined[$type] !== $template) {
                if ($revision !== null) continue;
                $differences = array_keys(array_filter($template['meta'], static fn (mixed $value, string $field): bool =>
                    $combined[$type]['meta'][$field] !== $value, ARRAY_FILTER_USE_BOTH));
                throw new \RuntimeException("O template $type já existe com dados diferentes nos campos: "
                    . implode(', ', $differences) . '.');
            }
            $combined[$type] = $template;
        }
        return [$clean, PageTemplates::validate(array_values($combined), stored: true)];
    }

    private static function fields(string $source, string $name, string $slug, ?int $revision): array
    {
        $fields = [];
        // Keep pipes inside labeled wiki links together.
        $parts = preg_split('~\[\[[^\]]*\]\](*SKIP)(*F)|\|~u', $source);
        foreach ($parts as $part) {
            if (trim($part) === '') continue;
            $pair = explode('=', $part, 2);
            if (count($pair) !== 2) {
                if ($revision !== null) continue;
                $part = trim($part);
                if (($name === 'especialidade' && $slug === 'Especialidade-de-Desenho-e-Pintura' && $revision === 2 && $part === 'Possui')
                    || ($name === 'biografia' && $slug === 'Harry-Fenner' && $revision === 11 && str_starts_with($part, 'O Registro Histórico'))) {
                    continue;
                }
                throw new \RuntimeException('Parâmetro legado sem sinal de igual: ' . PageTemplates::json($part) . '.');
            }
            $key = str_replace('_', ' ', Database::id(trim($pair[0])));
            $value = self::emptyPlaceholder($pair[1]);
            if ($name === 'especialidade') {
                if ($key === 'cod.') $key = 'cod';
                $value = preg_replace('~\s+\?+$~u', '', $value);
                if ($key === 'nivel') $value = preg_replace('~^([0-9]+)\h*-+$~D', '$1', $value);
                if ($key === 'origem') $value = preg_replace('~\s+~u', ' ', $value);
            }
            $fields[$key][] = $value;
        }
        return $fields;
    }

    private static function repairReportedFields(array $fields, string $name, string $slug, ?int $revision): array
    {
        if ($name === 'biografia') {
            if ($slug === 'Alonzo-Jones') {
                $fields['nascimento'] = array_map(static fn (string $value): string =>
                    $value === 'Alonzo Jones' ? '1850' : $value, $fields['nascimento'] ?? []);
            }
            if ($slug === 'Battle-Creek-College' && $revision === 18) unset($fields['fundacao']);
            if ($slug === 'Harry-Fenner' && $revision === 12) unset($fields['texto']);
            if ($slug === 'Luther-Warren') unset($fields['credito da imagem']);
            return $fields;
        }

        [$key, $invalid, $replacement] = match ([$slug, $revision]) {
            ['Especialidade-de-Fanfarra', 2] => ['area', null, 'AR'],
            ['Especialidade-de-Mamíferos', 11], ['Especialidade-de-Mamíferos', 12] => ['nivel', '100', ''],
            ['Especialidade-de-Mountain-Biking', null], ['Especialidade-de-Mountain-Biking', 1] => ['nivel', '5', ''],
            ['Estudos-da-Natureza-aventureiros', 5] => ['cod', 'EN019', ''],
            default => [null, null, null],
        };
        if ($key !== null && isset($fields[$key])) {
            $fields[$key] = array_map(static fn (string $value): string =>
                ($invalid === null ? str_starts_with(strtoupper($value), 'AR ') : $value === $invalid)
                    ? $replacement : $value, $fields[$key]);
        }
        return $fields;
    }

    private static function emptyPlaceholder(string $value): string
    {
        $value = trim($value);
        return $value === '?' ? '' : $value;
    }

    private static function scalar(array $fields, string $key, bool $historical = false): string
    {
        $values = array_values(array_unique($fields[$key] ?? []));
        if (count($values) > 1 && $historical) return '';
        if (count($values) > 1) throw new \RuntimeException("Valores conflitantes para $key.");
        return $values[0] ?? '';
    }

    private static function checkFields(array $fields, array $known): void
    {
        $unknown = array_diff(array_keys($fields), $known);
        if ($unknown !== []) throw new \RuntimeException('Parâmetros sem mapeamento: '
            . PageTemplates::json(array_intersect_key($fields, array_flip($unknown))));
    }

    private static function honor(array $fields, string $type, bool $historical): array
    {
        if (isset($fields['nivele'])) {
            $fields['nivel'] = array_merge($fields['nivel'] ?? [], $fields['nivele']);
            unset($fields['nivele']);
        }
        if (!$historical) self::checkFields($fields, ['clube', 'area', 'cod', 'icone', 'nivel', 'ano', 'origem', 'cores']);
        $area = strtoupper(self::scalar($fields, 'area', $historical));
        $colors = strtoupper(self::scalar($fields, 'cores', $historical));
        $master = $type === 'pathfinder_honor' && $area === 'ME';
        if (!$historical && $master && $colors === '') throw new \RuntimeException('Mestrado sem Cores para identificar a área.');
        if (!$historical && !$master && $colors !== '' && $colors !== $area) {
            throw new \RuntimeException('Paleta legada diferente da área.');
        }
        $meta = ['area_code' => $master ? $colors : $area, 'code' => self::scalar($fields, 'cod', $historical),
            'icon' => self::scalar($fields, 'icone', $historical)];
        if ($meta['code'] === '-') $meta['code'] = '';
        if ($type === 'adventurer_honor') {
            if ($historical) return $meta;
            foreach (['nivel', 'ano', 'origem'] as $key) {
                if (self::scalar($fields, $key, $historical) !== '') throw new \RuntimeException("Campo $key sem destino em Aventureiros.");
            }
            return $meta;
        }
        $origin = self::scalar($fields, 'origem', $historical);
        $meta['origin_institution'] = match ($origin) {
            '-', '' => '',
            default => self::ORIGINS[str_replace('_', ' ', Database::id($origin))] ?? $origin,
        };
        if (strcasecmp($origin, 'SDf') === 0) {
            if (!$historical) throw new \RuntimeException('Instituição de origem SDf requer revisão.');
            $meta['origin_institution'] = '';
        }
        $meta['level'] = self::scalar($fields, 'nivel', $historical);
        $meta['year'] = self::scalar($fields, 'ano', $historical);
        $meta['master'] = $master;
        foreach (['code', 'level', 'year'] as $key) {
            if ($meta[$key] === '-') $meta[$key] = '';
        }
        return $meta;
    }

    private static function person(array $fields, string $slug, ?int $revision): array
    {
        $historical = $revision !== null;
        if (!$historical) self::checkFields($fields, ['nome', 'foto', 'nascimento', 'morte', 'feitos', 'cargo', 'mandato', 'antecessor', 'sucessor']);
        $lists = [];
        foreach (['cargo', 'mandato', 'antecessor', 'sucessor'] as $key) {
            $lists[$key] = array_map(self::emptyPlaceholder(...), preg_split('~\[\[[^\]]*\]\](*SKIP)(*F)|,~u', implode(',', $fields[$key] ?? [])));
        }
        $positions = [];
        for ($i = 0; $i < max(array_map('count', $lists)); $i++) {
            $values = array_map(static fn (array $items): string => $items[$i] ?? '', $lists);
            if (!array_filter($values, static fn (string $value): bool => $value !== '')) continue;
            if ($values['cargo'] === '') {
                if ($historical) continue;
                throw new \RuntimeException('Mandato, antecessor ou sucessor sem cargo correspondente.');
            }
            try {
                $term = $values['mandato'];
                if ($slug === 'Luther-Warren' && $revision === 8 && $term === 'Primeirio mandato') $term = '';
                [$start, $end] = self::term($term, $historical);
            } catch (\RuntimeException $error) {
                throw new \RuntimeException('Mandato do cargo ' . ($i + 1) . ': ' . $error->getMessage(), 0, $error);
            }
            $positions[] = ['title' => $values['cargo'], 'start_date' => $start, 'end_date' => $end,
                'predecessor' => self::personLink($values['antecessor'], $historical),
                'successor' => self::personLink($values['sucessor'], $historical)];
        }
        return ['photo' => self::scalar($fields, 'foto', $historical), 'birth_date' => self::date(self::scalar($fields, 'nascimento', $historical), 'Nascimento', $historical),
            'death_date' => self::date(self::scalar($fields, 'morte', $historical), 'Morte', $historical), 'positions' => $positions];
    }

    private static function personLink(string $value, bool $historical): string
    {
        if (preg_match('~^\[\[([^\]|]+)\]\]$~u', $value, $match)) return trim($match[1]);
        if (str_contains($value, '|') || str_contains($value, '[[')) {
            if ($historical) return '';
            throw new \RuntimeException('Link biográfico com texto ou destino separado.');
        }
        return $value;
    }

    private static function term(string $value, bool $historical): array
    {
        if (strcasecmp($value, 'atual') === 0) return ['', ''];
        // The legacy ordinal labels a dated term but does not change its boundaries.
        $value = preg_replace('~\h+\(\d+[º°]\h+mandato\)$~iu', '', $value);
        $parts = preg_split('~\s+(?:a|até)\s+|\s*[–—]\s*|\s+-\s+|(?<=\d{4})-(?=\d{4}$|atual$)~iu', $value, 2);
        $end = trim($parts[1] ?? '');
        return [self::date(trim($parts[0]), historical: $historical),
            strcasecmp($end, 'atual') === 0 ? '' : self::date($end, historical: $historical)];
    }

    private static function date(string $value, string $field = 'Data', bool $historical = false): string
    {
        if (in_array($value, ['', '-', '?'], true)) return '';
        if (preg_match('~^\d{4}(?:-\d{2}(?:-\d{2})?)?$~D', $value)) return $value;
        if (preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~D', $value, $m)) {
            return sprintf('%s-%02d-%02d', $m[3], $m[2], $m[1]);
        }
        if (preg_match('~^(\d{1,2})/(\d{4})$~D', $value, $m)) return sprintf('%s-%02d', $m[2], $m[1]);
        $months = array_flip(['janeiro', 'fevereiro', 'marco', 'abril', 'maio', 'junho',
            'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro']);
        $valueWithoutOrdinal = preg_replace('~^1[º°](?=\h+de\b)~iu', '1', $value);
        $normalized = str_replace('_', ' ', Database::id($valueWithoutOrdinal));
        if (preg_match('~^(?:(\d{1,2}) de )?([a-z]+) de (\d{4})$~D', $normalized, $m) && isset($months[$m[2]])) {
            $date = sprintf('%s-%02d', $m[3], $months[$m[2]] + 1);
            return $m[1] === '' ? $date : $date . sprintf('-%02d', $m[1]);
        }
        if ($historical) return '';
        throw new \RuntimeException("$field sem conversão segura: " . PageTemplates::json($value) . ".");
    }
}

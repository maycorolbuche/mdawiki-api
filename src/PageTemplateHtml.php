<?php
declare(strict_types=1);

namespace MDAWiki;

final class PageTemplateHtml
{
    private const HEALTH_SCIENCE_COLORS = ['#391868', '#FFF', '#6C3F92'];

    private const PATHFINDER = [
        'HM' => ['#1E90FF', '#FFF', '#00BFFF'], 'CS' => self::HEALTH_SCIENCE_COLORS,
        'EN' => ['#DCDCDC', '#000', '#F8F8FF'], 'AR' => ['#003300', '#FFF', '#006600'],
        'AP' => ['#B80000', '#FFF', '#FF0000'], 'HD' => ['#D4652E', '#FFF', '#F17F1F'],
        'AM' => ['#101F5B', '#FFF', '#25408F'], 'AM-EB' => ['#468572', '#FFF', '#6EAF9C'],
        'AA' => ['#3C2415', '#FFF', '#754C29'], 'AD' => ['#0e0e36', '#FFF', '#565885'],
    ];
    private const ADVENTURER = [
        'AM' => ['#0050b2', '#FFF', '#2889FF', 'Artes Manuais'],
        'AC' => [...self::HEALTH_SCIENCE_COLORS, 'Atividades Comunitárias'],
        'AE' => ['#EDEDED', '#000', '#F8F8FF', 'Atividades Espirituais'],
        'AR' => ['#B80000', '#FFF', '#FF0000', 'Atividades Recreativas'],
        'EN' => ['#003300', '#FFF', '#006600', 'Estudos da Natureza'],
        'HD' => ['#FEA500', '#FFF', '#FFB324', 'Habilidades Domésticas'],
    ];

    public static function render(array $templates, string $slug, callable $image, callable $link): string
    {
        $html = '';
        foreach ($templates as ['template' => $type, 'meta' => $meta]) {
            $html .= $type === 'person' ? PageTemplates::renderPerson($meta, $slug, $image, $link)
                : self::honor($type, $meta, $image, $link);
        }
        return $html;
    }

    private static function honor(string $type, array $meta, callable $image, callable $link): string
    {
        $adventurer = $type === 'adventurer_honor';
        $club = $adventurer ? 'aventureiros' : 'desbravadores';
        $html = '';
        if ($meta['is_obsolete']) {
            $division = $link('Divisão-Sul-Americana', 'Divisão Sul-Americana');
            $html = '<table border="0" cellpadding="1" cellspacing="1" style="width: 100%;border:0">'
                . '<tr><td style="padding:5px;text-align:center;background:#A90101;color:#FFF;font-weight:bold;">Especialidade Descontinuada</td></tr>'
                . '<tr class="backg2"><td><i><b>Nota:</b> Esta especialidade não faz mais parte do manual de especialidades da '
                . $division . ', pois foi revisada como obsoleta, ou foi substituída, ou não está dentro da realidade dos '
                . $club . ' de nossa divisão.</i></td></tr></table>';
        }
        if ($meta['area_code'] === '') return $html;

        $master = !$adventurer && $meta['master'];
        $area = $master ? 'ME' : $meta['area_code'];
        $colors = ($adventurer ? self::ADVENTURER : self::PATHFINDER)[$meta['area_code']] ?? ['', '', '', ''];
        [$header, $foreground, $background] = $colors;
        $code = ctype_digit($meta['code']) ? str_pad($meta['code'], 3, '0', STR_PAD_LEFT) : $meta['code'];
        $values = [$adventurer ? $area . ' - ' . ($colors[3] ?? '') : $area, $code];
        $headings = ['Área', 'Código'];
        if (!$adventurer) {
            if (!$master) {
                $headings[] = 'Nível';
                $values[] = $meta['level'];
            }
            array_push($headings, 'Ano', 'Instituição de Origem');
            array_push($values, $meta['year'], $meta['origin_institution']);
        }
        if ($adventurer) {
            $headings[] = 'Instituição de Origem';
            $values[] = $meta['origin_institution'] ?? '';
        }
        $cells = static function (array $values): string {
            return implode('', array_map(static fn (string $value): string => '<td>'
                . htmlspecialchars($value === '' ? '-' : $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</td>', $values));
        };
        $class = $adventurer ? 'templ_especialidade_avt' : 'templ_especialidade_dbv';
        $side = 'padding-left:5px;padding-right:5px;';
        $html .= '<no_text><div style="overflow:auto"><table width="100%" class="' . $class
            . '"><tr style="background:' . $header . ';color:' . $foreground . ';font-weight:bold;">'
            . '<td rowspan="2" width="50" style="background:' . $background . ';' . $side . '">'
            . $image($adventurer ? 'Emblema A1' : 'Emblema D1', '95', true) . '</td>' . $cells($headings);
        if (($meta['icon'] ?? '') !== '') {
            $html .= '<td rowspan="2" width="50" style="' . $side . '">'
                . $image($meta['icon'], $master ? '115' : '100') . '</td>';
        }
        return $html . '</tr><tr style="background:' . $background . ';color:' . $foreground . ';">' . $cells($values)
            . '</tr></table></div><template class="mda-code">'
            . htmlspecialchars($area . '-' . ($code === '' ? '-' : $code), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</template></no_text>';
    }
}

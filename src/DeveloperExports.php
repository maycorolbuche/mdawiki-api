<?php
declare(strict_types=1);

namespace MDAWiki;

final class DeveloperExports
{
    public const PATHFINDERS_ROUTE = '/v1/developer-materials/especialidades';
    public const ADVENTURERS_ROUTE = '/v1/developer-materials/especialidades-aventureiros';

    public static function supports(string $path): bool
    {
        return in_array($path, [self::PATHFINDERS_ROUTE, self::ADVENTURERS_ROUTE], true);
    }

    public function __construct(private Database $db, private array $config) {}

    public function download(string $path, ?array $user, mixed $format): Response
    {
        if (!$user) {
            throw new HttpError(401, 'plus_login_required', 'Este download é exclusivo para assinantes Plus. Faça login para continuar.');
        }
        if (!(new Plus($this->db))->status((int) $user['ID'])['active']) {
            throw new HttpError(403, 'plus_required', 'Você precisa de uma assinatura Plus ativa para baixar este material.');
        }
        if (!in_array($format, ['json', 'xml'], true)) {
            throw new HttpError(422, 'invalid_format', 'Escolha o formato JSON ou XML.');
        }

        $adventurers = $path === self::ADVENTURERS_ROUTE;
        $template = $adventurers ? 'adventurer_honor' : 'pathfinder_honor';
        $filename = $adventurers ? 'mdawiki-especialidades-aventureiros' : 'mdawiki-especialidades';
        $repository = NormalizedPageRepository::forPublicRequests($this->db, $this->config);
        $data = [
            'extracted_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'type' => $adventurers ? 'Especialidades de Aventureiros' : 'Especialidades de Desbravadores',
            'pages' => $repository->exportHonors($template, $adventurers ? null : 'Especialidades'),
        ];
        $body = $format === 'json'
            ? json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            : self::xml($data);
        return new Response(200, [], [
            'Content-Type' => ($format === 'json' ? 'application/json' : 'application/xml') . '; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '.' . $format . '"',
            'Cache-Control' => 'private, no-store',
        ], $body);
    }

    private static function xml(array $data): string
    {
        $document = new \DOMDocument('1.0', 'UTF-8');
        $root = $document->appendChild($document->createElement('materiais'));
        $root->setAttribute('extracted_at', $data['extracted_at']);
        $root->setAttribute('type', $data['type']);
        foreach ($data['pages'] as $page) {
            $item = $root->appendChild($document->createElement('page'));
            self::appendFields($document, $item, $page);
        }
        return $document->saveXML();
    }

    private static function appendFields(\DOMDocument $document, \DOMElement $parent, array $fields): void
    {
        foreach ($fields as $field => $value) {
            $element = $parent->appendChild($document->createElement($field));
            if (is_array($value)) {
                self::appendFields($document, $element, $value);
                continue;
            }
            $value = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value);
            $element->appendChild($document->createTextNode($text ?? ''));
        }
    }
}

<?php
declare(strict_types=1);

namespace MDAWiki;

final class DeveloperExports
{
    public const ROUTE = '/v1/developer-materials/especialidades';

    public function __construct(private Database $db, private array $config) {}

    public function download(?array $user, mixed $format): Response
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

        $repository = NormalizedPageRepository::forPublicRequests($this->db, $this->config);
        $data = [
            'schema_version' => 1,
            'category' => 'Especialidades',
            'pages' => $repository->exportCategory('Especialidades'),
        ];
        $body = $format === 'json'
            ? json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            : self::xml($data);
        return new Response(200, [], [
            'Content-Type' => ($format === 'json' ? 'application/json' : 'application/xml') . '; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="mdawiki-especialidades.' . $format . '"',
            'Cache-Control' => 'private, no-store',
        ], $body);
    }

    private static function xml(array $data): string
    {
        $document = new \DOMDocument('1.0', 'UTF-8');
        $root = $document->appendChild($document->createElement('materiais'));
        $root->setAttribute('schema_version', (string) $data['schema_version']);
        $root->setAttribute('category', $data['category']);
        foreach ($data['pages'] as $page) {
            $item = $root->appendChild($document->createElement('page'));
            foreach ($page as $field => $value) {
                $element = $item->appendChild($document->createElement($field));
                $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $value);
                $element->appendChild($document->createTextNode($text ?? ''));
            }
        }
        return $document->saveXML();
    }
}

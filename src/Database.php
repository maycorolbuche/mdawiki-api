<?php
declare(strict_types=1);
namespace MDAWiki;
use PDO;
final class Database
{
    public function __construct(public readonly PDO $pdo)
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    public static function connect(array $config): self
    {
        foreach (['host', 'port', 'database'] as $key) {
            if (str_contains($config[$key], ';')) {
                throw new \InvalidArgumentException('Invalid database configuration.');
            }
        }
        return new self(new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config['host'], $config['port'], $config['database']),
            $config['username'],
            $config['password'],
            [PDO::ATTR_EMULATE_PREPARES => false],
        ));
    }

    public static function connectNormalized(array $config): self
    {
        $db = self::connect($config);
        $column = $db->one("SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pages' AND COLUMN_NAME = 'identifier'");
        if ($column === null) {
            throw new HttpError(503, 'database_schema_mismatch', 'Configure a API para usar o banco de dados normalizado.');
        }
        return $db;
    }

    public function run(string $sql, array $values = []): \PDOStatement {
        $q = $this->pdo->prepare($sql);
        foreach ($values as $key => $v) {
            $q->bindValue(is_int($key) ? $key + 1 : $key, $v, is_int($v) ? PDO::PARAM_INT : ($v === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
        }
        $q->execute(); return $q;
    }
    public function rows(string $sql, array $values = []): array {
        return $this->run($sql, $values)->fetchAll();
    }
    public function one(string $sql, array $values = []): ?array { return $this->rows($sql, $values)[0] ?? null; }
    public static function id(string $value): string {
        $value = strtr($value, ['á'=>'a','à'=>'a','ã'=>'a','â'=>'a','ä'=>'a','é'=>'e','ê'=>'e','è'=>'e','ë'=>'e','í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','õ'=>'o','ô'=>'o','ö'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n','Á'=>'A','À'=>'A','Ã'=>'A','Â'=>'A','É'=>'E','Ê'=>'E','Í'=>'I','Ó'=>'O','Õ'=>'O','Ô'=>'O','Ú'=>'U','Ç'=>'C']);
        return mb_strtolower(str_replace(["'", '"', ' '], ['', '', '_'], trim($value)), 'UTF-8');
    }
}

<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\Database;
use App\Core\Request;
use App\Core\Validator;

/** Consistent bounded pagination: page >= 1, 1 <= per_page <= max (100). */
final class Paginator
{
    public const MAX_PER_PAGE = 100;
    public const DEFAULT_PER_PAGE = 20;

    public static function params(Request $r): array
    {
        $v = Validator::validate(
            ['page' => $r->queryParam('page', 1), 'per_page' => $r->queryParam('per_page', self::DEFAULT_PER_PAGE)],
            ['page' => 'int|min:1|max:100000', 'per_page' => 'int|min:1|max:' . self::MAX_PER_PAGE],
            false
        );
        return [(int) ($v['page'] ?? 1), (int) ($v['per_page'] ?? self::DEFAULT_PER_PAGE)];
    }

    /**
     * @param string $baseSql SELECT ... FROM ... WHERE ... (without ORDER/LIMIT)
     * @param callable|null $map row mapper
     */
    public static function paginate(Database $db, string $selectSql, string $countSql, array $params, string $orderBy, int $page, int $perPage, ?callable $map = null): array
    {
        $total = (int) $db->value($countSql, $params);
        $offset = ($page - 1) * $perPage;
        $rows = $db->all($selectSql . ' ORDER BY ' . $orderBy . ' LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset, $params);
        return [
            'items' => $map ? array_map($map, $rows) : $rows,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => (int) ceil($total / max(1, $perPage)),
            ],
        ];
    }
}

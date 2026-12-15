<?php

namespace addon\six_distribution\service;

final class SalesScope
{
    public static function staffId(): int
    {
        $id = (int) get_admin_id();
        if ($id <= 1 || !Storage::enabled()) return 0;
        return Storage::table('staff')->where('id', $id)->value('id') ? $id : 0;
    }

    public static function allowed(int $clientId): bool
    {
        $staffId = self::staffId();
        if (!$staffId) return true;
        return $clientId > 0 && (bool) Storage::table('owner')->where('staff_id', $staffId)
            ->where('client_id', $clientId)->value('client_id');
    }

    public static function restrictQuery(array $event, string $alias): void
    {
        $staffId = self::staffId();
        if (!$staffId || ($event['app'] ?? '') !== 'admin') return;
        $query = $event['query'] ?? null;
        if (!$query || !in_array($alias, ['c', 'o', 'h'], true)) return;
        $owner = Storage::table('owner')->getTable();
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $owner)) throw new \RuntimeException('客户归属表名无效。');
        $query->whereRaw("{$alias}.client_id IN (SELECT client_id FROM `{$owner}` WHERE staff_id=?)", [$staffId]);
    }

    public static function restrictClientQuery(array $event): void
    {
        $staffId = self::staffId();
        if (!$staffId || ($event['app'] ?? '') !== 'admin') return;
        $query = $event['query'] ?? null;
        if (!$query) return;
        $owner = Storage::table('owner')->getTable();
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $owner)) throw new \RuntimeException('客户归属表名无效。');
        $query->whereRaw("c.id IN (SELECT client_id FROM `{$owner}` WHERE staff_id=?)", [$staffId]);
    }
}
